<?php

declare(strict_types=1);

namespace WebsiteManager\Controller;

use Throwable;
use WebsiteManager\Auth\Account;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Backup\BackupRunner;
use WebsiteManager\Backup\NotificationService;
use WebsiteManager\Backup\RestoreService;
use WebsiteManager\Backup\S3Storage;
use WebsiteManager\Auth\AccountException;
use WebsiteManager\Context;
use WebsiteManager\FileManager\FileManagerConfigurationException;
use WebsiteManager\FileManager\FileManagerService;
use WebsiteManager\Http\HttpException;
use WebsiteManager\Http\Request;
use WebsiteManager\Http\Response;
use WebsiteManager\Support\PasswordGenerator;
use WebsiteManager\Support\SystemLogs;
use WebsiteManager\Updates\UpdateService;

/** Contrôleur JSON unique de l'API. */
final class ApiController
{
    /** @var list<string> */
    private const PUBLIC_ACTIONS = [
        'session.get', 'session', 'auth.login', 'auth.verify', 'auth.resend', 'auth.status', 'auth.logout',
    ];

    public function __construct(private readonly Context $context)
    {
    }

    public function handle(): never
    {
        $request = $this->context->request;
        $requestId = $request->requestId;

        try {
            if ($request->method === 'GET') {
                $action = $request->action();
                $this->assertOrigin($request);
                if (in_array($action, ['session', 'session.get'], true)) {
                    Response::json($this->success($this->sessionData(), $requestId));
                }
                if ($action === 'files.download') {
                    $this->downloadFile();
                }
                if ($action === 'backups.archive.download') {
                    $this->downloadArchive();
                }
                throw new HttpException(405, 'METHOD_NOT_ALLOWED', 'Méthode HTTP non autorisée.');
            }

            if (!$request->isPost()) {
                throw new HttpException(405, 'METHOD_NOT_ALLOWED', 'Méthode HTTP non autorisée.');
            }

            $contentType = strtolower($request->header('content-type') ?? '');
            if (str_starts_with($contentType, 'multipart/form-data')) {
                $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
                $this->assertOrigin($request);
                $this->assertCsrf($request, $_POST);
                $this->requireAccountForAction($action);
                if ($action !== 'files.upload') {
                    throw new HttpException(400, 'UNKNOWN_ACTION', 'Action multipart inconnue.');
                }
                Response::json($this->success($this->uploadFile(), $requestId));
            }

            $body = $request->jsonBody();
            $action = $request->action($body);
            $this->assertOrigin($request);
            $this->assertCsrf($request, $body);

            if (in_array($action, self::PUBLIC_ACTIONS, true) === false) {
                $this->requireAccountForAction($action);
            }

            $data = $this->dispatch($action, $body);
            Response::json($this->success($data, $requestId));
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
        } catch (AccountException $error) {
            Response::json([
                'ok' => false,
                'error' => ['code' => 'VALIDATION', 'message' => $error->getMessage()],
                'request_id' => $requestId,
            ], 400);
        } catch (BackupException $error) {
            Response::json([
                'ok' => false,
                'error' => ['code' => 'BACKUP_ERROR', 'message' => $error->getMessage()],
                'request_id' => $requestId,
            ], 400);
        } catch (Throwable $error) {
            $this->context->logger->error('Erreur API non gérée.', [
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

    /** @param array<string, mixed> $body
     *  @return array<string, mixed>
     */
    private function dispatch(string $action, array $body): array
    {
        return match ($action) {
            'session.get', 'session' => $this->sessionData(),
            'auth.login' => $this->context->auth->login(
                $this->requiredString($body, 'username', 254),
                $this->requiredString($body, 'password', 1024),
                $this->context->request->ip,
            ),
            'auth.verify' => $this->context->auth->verifyTwoFactor(
                $this->requiredString($body, 'code', 12),
                $this->context->request->ip,
            ),
            'auth.resend' => $this->context->auth->resendTwoFactor($this->context->request->ip),
            'auth.status' => $this->context->auth->twoFactorStatus(),
            'auth.logout' => $this->logout(),
            'account.profile' => $this->context->auth->updateProfile(
                $this->requiredString($body, 'display_name', 80),
                $this->requiredString($body, 'email', 254),
            ),
            'account.password' => $this->context->auth->changePassword(
                $this->requiredString($body, 'current_password', 1024),
                $this->requiredString($body, 'new_password', 1024),
            ),
            'account.two_factor' => $this->context->auth->setTwoFactor(
                $this->requiredBool($body, 'enabled'),
                $this->requiredString($body, 'password', 1024),
            ),
            'account.mfa' => $this->context->auth->mfaStatus(),
            'account.mfa.update' => $this->context->auth->setMfaSettings(
                $this->requiredBool($body, 'enabled'),
                $this->requiredString($body, 'method', 32),
                $this->requiredString($body, 'password', 1024),
            ),
            'account.telegram.link.start' => $this->context->auth->startTelegramLink(
                $this->requiredString($body, 'password', 1024),
            ),
            'account.telegram.link.status' => $this->context->auth->telegramLinkStatus(),
            'account.telegram.unlink' => $this->context->auth->unlinkTelegram(
                $this->requiredString($body, 'password', 1024),
            ),
            'account.telegram.test' => $this->context->auth->sendTelegramTest(
                $this->requiredString($body, 'password', 1024),
            ),
            'settings.info' => $this->settingsInfo(),
            'system.logs' => ['logs' => SystemLogs::tail(
                $this->context->config->dataDir(),
                $this->optionalString($body, 'type', 'app', 8),
                $this->optionalInt($body, 'limit') ?? 100,
            )],
            'system.logs.prune' => $this->pruneLogs($this->optionalInt($body, 'days') ?? 90),
            'settings.users' => $this->usersList(),
            'settings.user.create' => $this->userCreate($body),
            'settings.user.update' => $this->userUpdate($body),
            'settings.user.reset' => $this->userReset($body),
            'updates.check' => $this->updates()->status($this->optionalBool($body, 'force', false)),
            'updates.prepare' => $this->prepareUpdate($body),
            'updates.cleanup' => $this->cleanupUpdate($body),
            'backups.groups' => ['groups' => $this->backups()->groupsForUi()],
            'backups.services' => [
                's3' => $this->backups()->s3DisksForUi(),
                'notifications' => (new NotificationService($this->backups()))->channelsForUi(),
            ],
            'backups.s3.test' => $this->testS3($this->requiredString($body, 'disk', 40)),
            'backups.s3.archives' => $this->s3Archives(
                $this->requiredString($body, 'disk', 40),
                $this->optionalString($body, 'prefix', '', 512),
            ),
            'backups.notifications.test' => $this->testNotification(
                $this->requiredString($body, 'channel', 12),
                $this->optionalString($body, 'event', 'success', 8),
            ),
            'backups.start' => $this->startBackup($body),
            'backups.cancel' => $this->cancelBackup($body),
            'backups.job' => $this->backupsRunner()->job($this->requiredString($body, 'id', 36)),
            'backups.jobs' => ['jobs' => $this->backupsRunner()->jobs(30)],
            'backups.jobs.purge' => $this->purgeBackupJobs(),
            'backups.archives' => ['archives' => $this->backupsRunner()->archives()],
            'restore.inspect' => $this->restore()->inspect($this->requiredString($body, 'archive', 255)),
            'restore.start' => $this->startRestore($body),
            'restore.step' => $this->restore()->step($this->requiredString($body, 'id', 36)),
            'restore.get' => $this->restore()->get($this->requiredString($body, 'id', 36)),
            'restore.list' => ['sessions' => $this->restore()->list(30)],
            'restore.cancel' => $this->cancelRestore($body),
            'files.roots' => ['roots' => $this->files()->roots()],
            'files.tree' => $this->files()->tree(
                $this->requiredString($body, 'root', 40),
                $this->optionalString($body, 'path', '', 4096),
                $this->optionalBool($body, 'show_hidden', false),
            ),
            'files.list' => $this->files()->list(
                $this->requiredString($body, 'root', 40),
                $this->optionalString($body, 'path', '', 4096),
                $this->optionalInt($body, 'page') ?? 1,
                $this->optionalInt($body, 'size'),
                $this->optionalString($body, 'sort', 'name', 20),
                $this->optionalString($body, 'direction', 'asc', 8),
                $this->optionalBool($body, 'show_hidden', false),
                $this->optionalBool($body, 'all', false),
            ),
            'files.properties' => $this->files()->properties(
                $this->requiredString($body, 'root', 40),
                $this->requiredString($body, 'path', 4096),
            ),
            'files.read' => $this->files()->read(
                $this->requiredString($body, 'root', 40),
                $this->requiredString($body, 'path', 4096),
                $this->optionalBool($body, 'for_edit', false),
            ),
            'files.write' => $this->files()->write(
                $this->requiredString($body, 'root', 40),
                $this->requiredString($body, 'path', 4096),
                $this->requiredString($body, 'content', 10485760),
                $this->requiredString($body, 'base_hash', 64),
                $this->optionalString($body, 'eol', 'LF', 4),
            ),
            'files.zip' => $this->files()->zip(
                $this->requiredString($body, 'root', 40),
                $this->requiredPaths($body),
                $this->requiredString($body, 'name', 255),
                $this->optionalString($body, 'destination', '', 4096),
                $this->optionalString($body, 'password', '', 1024),
            ),
            'files.unzip' => $this->files()->unzip(
                $this->requiredString($body, 'root', 40),
                $this->requiredString($body, 'path', 4096),
                $this->optionalString($body, 'destination', '', 4096),
                $this->optionalString($body, 'mode', 'subfolder', 12),
                $this->optionalString($body, 'password', '', 1024),
            ),
            'files.create' => $this->files()->create(
                $this->requiredString($body, 'root', 40),
                $this->optionalString($body, 'path', '', 4096),
                $this->requiredString($body, 'name', 255),
                $this->requiredString($body, 'type', 8),
            ),
            'files.rename' => $this->files()->rename(
                $this->requiredString($body, 'root', 40),
                $this->requiredString($body, 'path', 4096),
                $this->requiredString($body, 'new_name', 255),
            ),
            'files.copy' => $this->files()->copy(
                $this->requiredString($body, 'root', 40),
                $this->requiredPaths($body),
                $this->optionalString($body, 'destination', '', 4096),
                $this->optionalBool($body, 'overwrite', false),
                $this->optionalBool($body, 'ignore_existing', false),
            ),
            'files.move' => $this->files()->move(
                $this->requiredString($body, 'root', 40),
                $this->requiredPaths($body),
                $this->optionalString($body, 'destination', '', 4096),
                $this->optionalBool($body, 'overwrite', false),
                $this->optionalBool($body, 'ignore_existing', false),
            ),
            'files.delete' => $this->files()->delete(
                $this->requiredString($body, 'root', 40),
                $this->requiredPaths($body),
            ),
            'files.chmod' => $this->files()->chmod(
                $this->requiredString($body, 'root', 40),
                $this->requiredString($body, 'path', 4096),
                $this->requiredString($body, 'mode', 4),
                $this->optionalBool($body, 'recursive', false),
            ),
            'files.favorites' => ['favorites' => $this->files()->favorites($this->context->auth->requireAccount()->id)],
            'files.favorite.add' => $this->files()->addFavorite(
                $this->context->auth->requireAccount()->id,
                $this->requiredString($body, 'kind', 8),
                $this->requiredString($body, 'root', 40),
                $this->optionalString($body, 'path', '', 4096),
                $this->optionalString($body, 'label', '', 120),
            ),
            'files.favorite.remove' => $this->removeFavorite($body),
            default => throw new HttpException(400, 'UNKNOWN_ACTION', 'Action inconnue.'),
        };
    }

    /** @return array<string, mixed> */
    private function sessionData(): array
    {
        $account = $this->context->auth->currentAccount();
        $pending = $this->context->session->pendingTwoFactor();
        return [
            'authenticated' => $account !== null,
            'user' => $account?->sanitized(),
            'csrf' => $this->context->csrf->token(),
            'two_factor_required' => $pending !== null,
            'two_factor_method' => $pending['method'] ?? null,
            'two_factor_hint' => $pending['hint'] ?? null,
            'two_factor_number' => $pending['number'] ?? null,
            'email_hint' => $pending['hint'] ?? null,
            'must_change_password' => $account === null ? false : $account->mustChangePassword,
            'app' => [
                'name' => $this->context->config->appName(),
                'version' => $this->context->config->version(),
                'base_path' => $this->context->config->basePath(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function logout(): array
    {
        $this->context->auth->logout();
        return ['authenticated' => false, 'message' => 'Vous êtes déconnecté.'];
    }

    /** @param array<string, mixed> $body
     *  @return array<string, mixed>
     */
    private function startBackup(array $body): array
    {
        $group = $this->requiredString($body, 'group', 40);
        $job = $this->backupsRunner()->start($group, 'ui');
        $this->context->audit->record('backups.start', 'success', $this->context->auth->requireAccount()->id, ['group' => $group, 'job' => $job['id'] ?? null]);
        return $job;
    }

    /** @param array<string, mixed> $body
     *  @return array<string, mixed>
     */
    private function cancelBackup(array $body): array
    {
        $id = $this->requiredString($body, 'id', 36);
        $job = $this->backupsRunner()->cancel($id);
        $this->context->audit->record('backups.cancel', 'success', $this->context->auth->requireAccount()->id, ['id' => $id, 'status' => $job['status'] ?? null]);
        return $job;
    }

    /** @return array{purged: int, logs: int, temps: int} */
    private function purgeBackupJobs(): array
    {
        $result = $this->backupsRunner()->purgeJobs();
        $this->context->audit->record('backups.jobs.purge', 'success', $this->context->auth->requireAccount()->id, $result);
        return $result;
    }

    /** @param array<string, mixed> $body
     *  @return array<string, mixed>
     */
    private function startRestore(array $body): array
    {
        $session = $this->restore()->start($body, $this->context->auth->requireAccount()->id);
        $this->context->audit->record('restore.start', 'success', $this->context->auth->requireAccount()->id, ['group' => $session['group'] ?? null, 'archive' => $session['archive']['name'] ?? null]);
        return $session;
    }

    /** @param array<string, mixed> $body
     *  @return array<string, mixed>
     */
    private function cancelRestore(array $body): array
    {
        $session = $this->restore()->cancel($this->requiredString($body, 'id', 36));
        $this->context->audit->record('restore.cancel', 'success', $this->context->auth->requireAccount()->id, ['id' => $session['id'] ?? null]);
        return $session;
    }

    /** @return array<string, mixed> */
    private function pruneLogs(int $days): array
    {
        $deleted = SystemLogs::prune($this->context->config->dataDir(), $days);
        $this->context->audit->record('system.logs.prune', 'success', $this->context->auth->requireAccount()->id, ['days' => $days, 'deleted' => $deleted]);
        return ['deleted' => $deleted, 'days' => $days];
    }

    private function updates(): UpdateService
    {
        return new UpdateService($this->context->config, $this->context->logger);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function prepareUpdate(array $body): array
    {
        $result = $this->updates()->prepare($this->optionalBool($body, 'force', false));
        $this->context->audit->record('updates.prepare', 'success', $this->context->auth->requireAccount()->id, [
            'id' => $result['id'] ?? null,
            'version' => $result['version'] ?? null,
        ]);

        return $result;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function cleanupUpdate(array $body): array
    {
        $id = $this->requiredString($body, 'id', 32);
        $result = $this->updates()->cleanup($id, $this->optionalBool($body, 'force', false));
        $this->context->audit->record('updates.cleanup', 'success', $this->context->auth->requireAccount()->id, ['id' => $id]);

        return $result;
    }

    /** @return array<string, mixed> */
    private function settingsInfo(): array
    {
        $this->context->accounts->all();
        return $this->context->checker->summary() + [
            'users' => count($this->context->accounts->all()),
            'mail_transport' => $this->context->config->mail()['transport'],
        ];
    }

    /** @return array<string, mixed> */
    private function usersList(): array
    {
        $users = array_map(static fn (Account $account): array => $account->sanitized(), $this->context->accounts->all());
        return ['users' => $users, 'active' => $this->context->accounts->countActive()];
    }

    /** @param array<string, mixed> $body
     *  @return array<string, mixed>
     */
    private function userCreate(array $body): array
    {
        $this->requireAdmin();
        $password = PasswordGenerator::generate(20);
        $account = $this->context->accounts->create(
            $this->requiredString($body, 'id', 40),
            $this->requiredString($body, 'email', 254),
            $this->requiredString($body, 'display_name', 80),
            $password,
            $this->optionalBool($body, 'two_factor', false),
        );
        $this->context->audit->record('settings.user.create', 'success', $account->id);
        return ['user' => $account->sanitized(), 'temporary_password' => $password];
    }

    /** @param array<string, mixed> $body
     *  @return array<string, mixed>
     */
    private function userUpdate(array $body): array
    {
        $this->requireAdmin();
        $id = $this->requiredString($body, 'id', 40);
        if ($id === $this->context->session->currentUserId()
            && array_key_exists('active', $body) && $body['active'] === false) {
            throw HttpException::conflict('Vous ne pouvez pas désactiver votre propre compte.');
        }
        $changes = [];
        foreach (['email', 'display_name'] as $key) {
            if (array_key_exists($key, $body)) {
                $changes[$key] = $this->requiredString($body, $key, $key === 'email' ? 254 : 80);
            }
        }
        foreach (['two_factor', 'active'] as $key) {
            if (array_key_exists($key, $body)) {
                $changes[$key] = $this->requiredBool($body, $key);
            }
        }
        $account = $this->context->accounts->update($id, $changes);
        $current = $this->context->session->currentUserId();
        if ($current === $id) {
            if (!$account->active) {
                $this->context->session->logout();
            } else {
                $this->context->session->updateAuthVersion($account->authVersion);
            }
        }
        $this->context->audit->record('settings.user.update', 'success', $id);
        return ['user' => $account->sanitized()];
    }

    /** @param array<string, mixed> $body
     *  @return array<string, mixed>
     */
    private function userReset(array $body): array
    {
        $this->requireAdmin();
        $id = $this->requiredString($body, 'id', 40);
        $password = PasswordGenerator::generate(20);
        $account = $this->context->accounts->setPassword($id, $password, true);
        if ($this->context->session->currentUserId() === $id) {
            $this->context->session->updateAuthVersion($account->authVersion);
        }
        $this->context->audit->record('settings.user.reset', 'success', $id);
        return ['user' => $account->sanitized(), 'temporary_password' => $password];
    }

    private function requireAccountForAction(string $action): \WebsiteManager\Auth\Account
    {
        if (in_array($action, self::PUBLIC_ACTIONS, true)) {
            throw new HttpException(401, 'AUTH_REQUIRED', 'Authentification requise.');
        }
        if ($this->context->session->isTwoFactorPending()) {
            throw new HttpException(403, 'TWO_FACTOR_REQUIRED', 'La double authentification est requise.');
        }
        $account = $this->context->auth->requireAccount();
        if ($account->mustChangePassword
            && !in_array($action, [
                'account.password',
                'account.profile',
                'account.two_factor',
                'account.mfa',
                'account.mfa.update',
                'account.telegram.link.start',
                'account.telegram.link.status',
                'account.telegram.unlink',
                'account.telegram.test',
            ], true)) {
            throw new HttpException(403, 'PASSWORD_CHANGE_REQUIRED', 'Changez votre mot de passe temporaire avant de continuer.');
        }
        return $account;
    }

    /** @return array<string, mixed> */
    private function uploadFile(): array
    {
        $root = isset($_POST['root']) && is_string($_POST['root']) ? $_POST['root'] : '';
        $path = isset($_POST['path']) && is_string($_POST['path']) ? $_POST['path'] : '';
        $overwrite = isset($_POST['overwrite']) && $_POST['overwrite'] === '1';
        if ($root === '' || strlen($root) > 40 || strlen($path) > 4096) {
            throw new HttpException(400, 'VALIDATION', 'Paramètres d’upload invalides.');
        }
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || !isset($file['error'], $file['tmp_name'], $file['name'], $file['size'])) {
            throw new HttpException(400, 'VALIDATION', 'Aucun fichier reçu.');
        }
        $error = (int) $file['error'];
        if ($error !== UPLOAD_ERR_OK) {
            if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new HttpException(413, 'TOO_LARGE', 'Le fichier dépasse la limite de l’hébergement.');
            }
            throw new HttpException(400, 'VALIDATION', 'Le téléversement a échoué.');
        }
        $temporary = $file['tmp_name'];
        $name = $file['name'];
        $size = $file['size'];
        if (!is_string($temporary) || !is_string($name) || !is_int($size) || !is_uploaded_file($temporary)) {
            throw new HttpException(400, 'VALIDATION', 'Fichier téléversé invalide.');
        }
        $entry = $this->files()->upload($root, $path, basename($name), $temporary, $size, $overwrite);
        return ['entry' => $entry];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function removeFavorite(array $body): array
    {
        $this->files()->removeFavorite(
            $this->context->auth->requireAccount()->id,
            $this->requiredString($body, 'root', 40),
            $this->optionalString($body, 'path', '', 4096),
        );
        return ['removed' => true];
    }

    /** @param array<string, mixed> $body
     *  @return list<string>
     */
    private function requiredPaths(array $body): array
    {
        $paths = $body['paths'] ?? null;
        if (!is_array($paths) || !array_is_list($paths) || $paths === [] || count($paths) > 500) {
            throw new HttpException(400, 'VALIDATION', 'Sélection de fichiers invalide.');
        }
        $clean = [];
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '' || strlen($path) > 4096) {
                throw new HttpException(400, 'VALIDATION', 'Chemin de sélection invalide.');
            }
            $clean[] = $path;
        }
        return $clean;
    }

    private function requireAdmin(): void
    {
        $this->context->auth->requireAccount();
    }

    private function backups(): BackupConfiguration
    {
        return new BackupConfiguration($this->context->config);
    }

    private function restore(): RestoreService
    {
        return new RestoreService($this->context->config, $this->backups());
    }

    private function backupsRunner(): BackupRunner
    {
        return new BackupRunner($this->context->config, $this->backups());
    }

    /** @return array<string, mixed> */
    private function testS3(string $disk): array
    {
        try {
            (new S3Storage($this->backups()->s3Disk($disk)))->test();
            return ['disk' => $disk, 'ok' => true, 'message' => 'Connexion S3 OK.'];
        } catch (\Throwable) {
            return ['disk' => $disk, 'ok' => false, 'message' => 'Connexion S3 impossible.'];
        }
    }

    /** @return array<string, mixed> */
    private function s3Archives(string $disk, string $prefix): array
    {
        try {
            return ['archives' => (new S3Storage($this->backups()->s3Disk($disk)))->listArchives($prefix)];
        } catch (\Throwable) {
            throw new HttpException(400, 'S3_ERROR', 'Liste S3 impossible.');
        }
    }

    /** @return array<string, mixed> */
    private function testNotification(string $channel, string $event = 'success'): array
    {
        if (!in_array($channel, ['telegram', 'discord', 'slack'], true)) {
            throw new HttpException(400, 'VALIDATION', 'Canal inconnu.');
        }
        if (!in_array($event, ['success', 'failure'], true)) {
            throw new HttpException(400, 'VALIDATION', 'Événement inconnu.');
        }
        return (new NotificationService($this->backups()))->test($channel, $event === 'failure');
    }

    private function downloadArchive(): never
    {
        $this->requireAccountForAction('backups.archive.download');
        $name = $this->context->request->queryParam('archive') ?? '';
        if (preg_match('/\A[a-z0-9_-]+_\d{4}-\d{2}-\d{2}__\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4})?\.zip\z/', $name) !== 1) {
            throw new HttpException(400, 'VALIDATION', 'Nom d’archive invalide.');
        }
        $path = $this->context->config->archiveDir() . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path) || is_link($path)) {
            throw new HttpException(404, 'NOT_FOUND', 'Archive introuvable.');
        }
        $size = filesize($path);
        header('Content-Type: application/zip');
        header('Content-Length: ' . (string) $size);
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('X-Content-Type-Options: nosniff');
        $handle = fopen($path, 'rb');
        if ($handle === false) throw new HttpException(500, 'INTERNAL', 'Archive illisible.');
        fpassthru($handle);
        fclose($handle);
        exit;
    }

    private function files(): FileManagerService
    {
        try {
            return new FileManagerService($this->context->config);
        } catch (FileManagerConfigurationException $error) {
            $this->context->logger->error('Configuration du gestionnaire de fichiers invalide.', [
                'error' => $error->getMessage(),
            ]);
            throw new HttpException(503, 'UNAVAILABLE', 'Le gestionnaire de fichiers est indisponible.');
        }
    }

    private function downloadFile(): never
    {
        $account = $this->context->auth->requireAccount();
        if ($account->mustChangePassword) {
            throw new HttpException(403, 'PASSWORD_CHANGE_REQUIRED', 'Changez votre mot de passe temporaire avant de continuer.');
        }
        $rootId = $this->context->request->queryParam('root');
        $path = $this->context->request->queryParam('path') ?? '';
        if (!is_string($rootId) || $rootId === '' || strlen($rootId) > 40 || strlen($path) > 4096) {
            throw new HttpException(400, 'VALIDATION', 'Paramètres de téléchargement invalides.');
        }
        $file = $this->files()->open($rootId, $path);
        $inline = $this->context->request->queryParam('inline') === '1';
        $name = $file['name'];
        $asciiName = preg_replace('/[^\x20-\x7e]/', '_', $name) ?: 'fichier';
        $disposition = $inline ? 'inline' : 'attachment';
        header('Content-Type: ' . $file['mime']);
        header('Content-Length: ' . $file['size']);
        header('Content-Disposition: ' . $disposition . '; filename="' . addcslashes($asciiName, '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox");
        fpassthru($file['handle']);
        fclose($file['handle']);
        exit;
    }

    /** @param array<string, mixed> $body */
    private function assertCsrf(Request $request, array $body): void
    {
        $token = $request->header('x-csrf-token');
        if ($token === null && isset($body['csrf']) && is_string($body['csrf'])) {
            $token = $body['csrf'];
        }
        if (!$this->context->csrf->validate($token)) {
            throw new HttpException(403, 'CSRF_INVALID', 'Jeton CSRF invalide.');
        }
    }

    private function assertOrigin(Request $request): void
    {
        $site = $request->fetchSite();
        if ($site !== null && !in_array($site, ['same-origin', 'none'], true)) {
            throw new HttpException(403, 'FORBIDDEN', 'Origine de la requête refusée.');
        }
        $origin = $request->origin();
        if ($origin === null) {
            return;
        }
        $expected = parse_url($this->context->config->appUrl());
        if ($expected === false || !isset($expected['scheme'], $expected['host'])) {
            throw new HttpException(403, 'FORBIDDEN', 'Origine de la requête refusée.');
        }
        $expectedPort = $expected['port'] ?? ($expected['scheme'] === 'https' ? 443 : 80);
        $actual = parse_url($origin);
        if ($actual === false || !isset($actual['scheme'], $actual['host'])) {
            throw new HttpException(403, 'FORBIDDEN', 'Origine de la requête refusée.');
        }
        $actualHost = strtolower((string) $actual['host']);
        $hostAllowed = $actualHost === strtolower((string) $expected['host'])
            || in_array($actualHost, array_map('strtolower', $this->context->config->trustedHosts()), true);
        if (!$hostAllowed
            || strtolower((string) $actual['scheme']) !== strtolower((string) $expected['scheme'])
            || (int) ($actual['port'] ?? ($actual['scheme'] === 'https' ? 443 : 80)) !== (int) $expectedPort) {
            throw new HttpException(403, 'FORBIDDEN', 'Origine de la requête refusée.');
        }
    }

    /** @param array<string, mixed> $body */
    private function requiredString(array $body, string $key, int $max): string
    {
        $value = $body[$key] ?? null;
        if (!is_string($value) || $value === '' || strlen($value) > $max || str_contains($value, "\0")) {
            throw new HttpException(400, 'VALIDATION', 'Paramètre invalide : ' . $key);
        }
        return $value;
    }

    /** @param array<string, mixed> $body */
    private function requiredBool(array $body, string $key): bool
    {
        if (!array_key_exists($key, $body) || !is_bool($body[$key])) {
            throw new HttpException(400, 'VALIDATION', 'Paramètre invalide : ' . $key);
        }
        return $body[$key];
    }

    /** @param array<string, mixed> $body */
    private function optionalBool(array $body, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $body)) {
            return $default;
        }
        if (!is_bool($body[$key])) {
            throw new HttpException(400, 'VALIDATION', 'Paramètre invalide : ' . $key);
        }
        return $body[$key];
    }

    /** @param array<string, mixed> $body */
    private function optionalString(array $body, string $key, string $default, int $max): string
    {
        if (!array_key_exists($key, $body) || $body[$key] === null) {
            return $default;
        }
        if (!is_string($body[$key]) || strlen($body[$key]) > $max) {
            throw new HttpException(400, 'VALIDATION', 'Paramètre invalide : ' . $key);
        }
        return $body[$key];
    }

    /** @param array<string, mixed> $body */
    private function optionalInt(array $body, string $key): ?int
    {
        if (!array_key_exists($key, $body)) {
            return null;
        }
        if (!is_int($body[$key])) {
            throw new HttpException(400, 'VALIDATION', 'Paramètre invalide : ' . $key);
        }
        return $body[$key];
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed>
     */
    private function success(array $data, string $requestId): array
    {
        return ['ok' => true, 'data' => $data, 'request_id' => $requestId];
    }
}
