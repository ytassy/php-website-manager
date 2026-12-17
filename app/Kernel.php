<?php

declare(strict_types=1);

namespace WebsiteManager;

use Throwable;
use WebsiteManager\Audit\AuditLogger;
use WebsiteManager\Auth\AccountRepository;
use WebsiteManager\Auth\AuthService;
use WebsiteManager\Auth\PasswordHasher;
use WebsiteManager\Auth\Telegram\TelegramApi;
use WebsiteManager\Auth\Telegram\TelegramChallengeStore;
use WebsiteManager\Auth\Telegram\TelegramMfaService;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Http\Request;
use WebsiteManager\Mail\MailService;
use WebsiteManager\Security\Csrf;
use WebsiteManager\Security\RateLimiter;
use WebsiteManager\Security\SessionManager;
use WebsiteManager\Support\ConfigChecker;
use WebsiteManager\Support\JsonLineWriter;
use WebsiteManager\Support\Logger;
use WebsiteManager\Support\Paths;

/** Démarrage commun aux points d'entrée web. */
final class Kernel
{
    public static function boot(string $root, Request $request): Context
    {
        $config = Configuration::fromFile($root . '/config/Configuration.php');
        date_default_timezone_set($config->timezone());

        Paths::ensure($config->dataDir(), $config->archiveDir());

        $logger = new Logger($config->dataDir() . '/logs', $config->logLevel(), $request->requestId);
        $dev = $config->isDev();
        error_reporting(E_ALL);
        ini_set('display_errors', $dev ? '1' : '0');
        ini_set('display_startup_errors', $dev ? '1' : '0');
        ini_set('log_errors', '1');
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($logger, $dev): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            $logger->warning('Erreur PHP interceptée.', [
                'severity' => $severity,
                'message' => $message,
                'file' => basename($file),
                'line' => $line,
            ]);
            // EN DEV : laisser PHP afficher le warning pour le développeur.
            // En production : ne jamais l'afficher au navigateur.
            return $dev ? false : true;
        });
        $audit = new AuditLogger($config->dataDir() . '/logs', $request->requestId, $request->ip, $request->userAgent);
        $hasher = new PasswordHasher();
        $accounts = new AccountRepository($config->usersFile(), $hasher, $config->maxUsers());
        $session = new SessionManager($config);
        $session->start();
        $csrf = new Csrf($session);
        $limiter = new RateLimiter($config->dataDir() . '/ratelimit');
        $mailer = new MailService($config);
        $telegramStore = new TelegramChallengeStore($config->dataDir());
        $telegramApi = new TelegramApi($config, $logger);
        $telegram = new TelegramMfaService(
            $config,
            $telegramApi,
            $telegramStore,
            $accounts,
            $audit,
            $logger,
        );
        $auth = new AuthService(
            $config,
            $accounts,
            $hasher,
            $session,
            $csrf,
            $limiter,
            $mailer,
            $telegram,
            $audit,
            $logger,
        );
        $checker = new ConfigChecker($config);

        return new Context(
            $root,
            $config,
            $request,
            $logger,
            $audit,
            $accounts,
            $hasher,
            $session,
            $csrf,
            $limiter,
            $mailer,
            $telegram,
            $auth,
            $checker,
        );
    }

    public static function fail(string $root, string $mode, Throwable $error): never
    {
        try {
            $writer = new JsonLineWriter($root . '/var/logs');
            $writer->append('bootstrap-' . gmdate('Y-m-d') . '.jsonl', [
                'ts' => gmdate('c'),
                'level' => 'error',
                'message' => 'Échec du démarrage.',
                'error' => get_class($error),
                'detail' => $error->getMessage(),
            ]);
        } catch (Throwable) {
            error_log('PHP Website Manager : échec du démarrage (' . get_class($error) . ').');
        }

        http_response_code(500);
        header('Cache-Control: no-store, private');
        if ($mode === 'api') {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"ok":false,"error":{"code":"INTERNAL","message":"Le service est indisponible."}}';
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fr"><meta charset="utf-8"><title>Service indisponible</title>'
            . '<body style="font-family:system-ui;margin:3rem"><h1>Service indisponible</h1>'
            . '<p>La configuration ou les dossiers de l\'application sont invalides. '
            . 'Consultez les journaux du serveur.</p></body></html>';
        exit;
    }
}
