<?php

declare(strict_types=1);

namespace WebsiteManager\Controller;

use Throwable;
use WebsiteManager\Audit\AuditLogger;
use WebsiteManager\Backup\BackupDownloadService;
use WebsiteManager\Http\HttpException;
use WebsiteManager\Http\Request;
use WebsiteManager\Http\Response;
use WebsiteManager\Security\RateLimiter;
use WebsiteManager\Support\Logger;

/**
 * API de téléchargement des sauvegardes locales, en lecture seule.
 *
 * Point d'entrée distinct de l'API de session : pas de cookie, pas de CSRF,
 * jeton dédié dans l'en-tête Authorization: Bearer ou X-API-Token.
 */
final class BackupDownloadController
{
    /** @var array{id:string, groups:list<string>}|null */
    private ?array $token = null;

    public function __construct(
        private readonly Request $request,
        private readonly Logger $logger,
        private readonly AuditLogger $audit,
        private readonly RateLimiter $limiter,
        private readonly BackupDownloadService $service,
    ) {
    }

    public function handle(): never
    {
        $requestId = $this->request->requestId;
        try {
            if (!$this->service->isEnabled()) {
                throw new HttpException(404, 'NOT_FOUND', 'Ressource introuvable.');
            }
            if ($this->request->method !== 'GET') {
                header('Allow: GET');
                throw new HttpException(405, 'METHOD_NOT_ALLOWED', 'Méthode HTTP non autorisée.');
            }
            $this->authenticate();

            $action = $this->request->queryParam('action');
            if ($action === null || $action === '') {
                $action = 'list';
            }
            if ($action === 'list') {
                $this->listArchives();
            }
            if ($action === 'download') {
                $this->download(false);
            }
            if ($action === 'sidecar') {
                $this->download(true);
            }
            throw new HttpException(400, 'UNKNOWN_ACTION', 'Action inconnue.');
        } catch (HttpException $error) {
            $headers = [];
            if ($error->status === 429 && isset($error->details['retry_after'])) {
                $headers['Retry-After'] = (string) $error->details['retry_after'];
            }
            Response::json([
                'ok' => false,
                'error' => [
                    'code' => $error->errorCode,
                    'message' => $error->getMessage(),
                    'details' => $error->details,
                ],
                'request_id' => $requestId,
            ], $error->status, $headers);
        } catch (Throwable $error) {
            $this->logger->error('Erreur de l’API de téléchargement des sauvegardes.', [
                'error' => get_class($error),
                'detail' => $error->getMessage(),
            ]);
            Response::json([
                'ok' => false,
                'error' => ['code' => 'INTERNAL', 'message' => 'Une erreur interne est survenue.'],
                'request_id' => $requestId,
            ], 500);
        }
    }

    private function authenticate(): void
    {
        $raw = $this->tokenFromRequest();
        $token = $raw === '' ? null : $this->service->authenticate($raw);
        if ($token === null) {
            $limit = $this->limiter->consume('backup-download-auth:' . $this->request->ip, 20, 300);
            if (!$limit->allowed) {
                throw new HttpException(429, 'RATE_LIMITED', 'Trop de tentatives. Réessayez plus tard.', [
                    'retry_after' => $limit->retryAfter,
                ]);
            }
            $this->audit->record('backups.download_api', 'failure', null, ['reason' => 'auth']);
            header('WWW-Authenticate: Bearer');
            throw new HttpException(401, 'AUTH_REQUIRED', 'Jeton d’API requis ou invalide.');
        }
        $this->token = $token;
    }

    private function tokenFromRequest(): string
    {
        $authorization = trim((string) $this->request->header('authorization'));
        if (preg_match('/\ABearer\s+(\S+)\z/i', $authorization, $matches) === 1) {
            return $matches[1];
        }
        return trim((string) $this->request->header('x-api-token'));
    }

    /** @return array{id:string, groups:list<string>} */
    private function token(): array
    {
        if ($this->token === null) {
            throw new HttpException(401, 'AUTH_REQUIRED', 'Jeton d’API requis ou invalide.');
        }
        return $this->token;
    }

    private function listArchives(): never
    {
        Response::json([
            'ok' => true,
            'data' => ['archives' => $this->service->listArchives($this->token())],
            'request_id' => $this->request->requestId,
        ]);
    }

    private function download(bool $sidecar): never
    {
        $name = $this->request->queryParam('archive') ?? '';
        if (!BackupDownloadService::isValidName($name)) {
            throw new HttpException(400, 'VALIDATION', 'Nom d’archive invalide.');
        }
        $archive = $this->service->findArchive($name, $this->token());
        if ($archive === null) {
            throw new HttpException(404, 'NOT_FOUND', 'Archive introuvable.');
        }
        if ($sidecar) {
            if (!$archive['has_sidecar']) {
                throw new HttpException(404, 'NOT_FOUND', 'Sidecar introuvable.');
            }
            $path = $archive['sidecar_path'];
            $downloadName = $name . '.meta.json';
            $contentType = 'application/json; charset=utf-8';
        } else {
            $path = $archive['path'];
            $downloadName = $name;
            $contentType = 'application/zip';
        }
        if (is_link($path) || !is_file($path)) {
            throw new HttpException(404, 'NOT_FOUND', 'Archive introuvable.');
        }
        $size = filesize($path);
        if ($size === false) {
            throw new HttpException(500, 'INTERNAL', 'Archive illisible.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new HttpException(500, 'INTERNAL', 'Archive illisible.');
        }

        $this->audit->record('backups.download_api', 'success', null, [
            'client' => $this->token()['id'],
            'archive' => $name,
            'kind' => $sidecar ? 'sidecar' : 'archive',
            'size' => $size,
        ]);

        header('Content-Type: ' . $contentType);
        header('Content-Length: ' . (string) $size);
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $downloadName) . '"');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        fpassthru($handle);
        fclose($handle);
        exit;
    }
}
