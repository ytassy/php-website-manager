<?php

declare(strict_types=1);

namespace WebsiteManager\Support;

use WebsiteManager\Backup\ArchivePackage;
use WebsiteManager\Config\Configuration;
use WebsiteManager\FileManager\FileManagerConfigurationException;
use WebsiteManager\FileManager\FileManagerService;

/** Diagnostic non secret de la configuration et des capacités. */
final class ConfigChecker
{
    /** @var list<array{level:string,label:string,detail:string}> */
    private array $results = [];

    public function __construct(private readonly Configuration $config)
    {
    }

    /** @return list<array{level:string,label:string,detail:string}> */
    public function run(): array
    {
        $this->results = [];
        $this->checkPhp();
        $this->checkExtensions();
        $this->checkPaths();
        $this->checkPermissions();
        $this->checkMail();
        $this->checkTelegramMfa();
        $this->checkFileManager();
        $this->checkArchiveEncryption();
        return $this->results;
    }

    /** @return array<string, mixed> */
    public function summary(): array
    {
        $results = $this->run();
        $errors = array_values(array_filter($results, static fn (array $r): bool => $r['level'] === 'error'));
        return [
            'ok' => $errors === [],
            'checks' => $results,
            'php' => PHP_VERSION,
            'dev' => $this->config->isDev(),
            'base_path' => $this->config->basePath(),
            'timezone' => $this->config->timezone(),
            'data_dir_writable' => is_writable($this->config->dataDir()),
            'disk_free' => @disk_free_space($this->config->dataDir()) ?: null,
        ];
    }

    private function checkPhp(): void
    {
        $this->add(version_compare(PHP_VERSION, '8.3.0', '>=') ? 'ok' : 'error', 'PHP', PHP_VERSION . ' (8.3 minimum)');
    }

    private function checkExtensions(): void
    {
        foreach (['json', 'mbstring', 'openssl', 'session', 'filter', 'curl', 'fileinfo'] as $extension) {
            $this->add(extension_loaded($extension) ? 'ok' : 'error', 'Extension ' . $extension,
                extension_loaded($extension) ? 'chargée' : 'absente');
        }
        $this->add(class_exists(\PDO::class) ? 'ok' : 'error', 'PDO', class_exists(\PDO::class) ? 'disponible' : 'absent');
    }

    private function checkPaths(): void
    {
        foreach (['data_dir' => $this->config->dataDir(), 'users_file' => dirname($this->config->usersFile())] as $label => $path) {
            $ok = is_dir($path) && is_writable($path);
            $this->add($ok ? 'ok' : 'error', 'Chemin ' . $label, $ok ? 'inscriptible' : 'non inscriptible');
        }
    }

    private function checkPermissions(): void
    {
        $files = [
            'Configuration.php' => $this->config->root() . '/config/Configuration.php',
            'users.json' => $this->config->usersFile(),
        ];
        foreach ($files as $label => $path) {
            if (!is_file($path)) {
                $this->add($label === 'users.json' ? 'warning' : 'error', 'Permissions ' . $label,
                    $label === 'users.json' ? 'fichier absent (créer un compte)' : 'fichier absent');
                continue;
            }
            $perms = @fileperms($path);
            $mode = $perms === false ? null : ($perms & 0777);
            $ok = $mode !== null && ($mode & 0077) === 0;
            $this->add($ok ? 'ok' : 'warning', 'Permissions ' . $label,
                $mode === null ? 'inconnues' : sprintf('%04o', $mode) . ($ok ? '' : ' — attendu 0600'));
        }
    }

    private function checkMail(): void
    {
        $mail = $this->config->mail();
        $this->add('ok', 'E-mail', $mail['transport'] === 'smtp' ? 'SMTP configuré' : 'mail() configuré');
    }

    private function checkTelegramMfa(): void
    {
        $telegram = $this->config->twoFactorTelegram();
        if (!$telegram['enabled']) {
            $this->add('ok', '2FA Telegram', 'désactivée');
            return;
        }
        if ($this->config->telegramBotToken() === '') {
            $this->add('error', '2FA Telegram', 'activée sans bot_token');
            return;
        }
        $this->add(
            'ok',
            '2FA Telegram',
            'configurée (delivery=' . $telegram['delivery'] . ')',
        );
    }

    private function checkFileManager(): void
    {
        $section = $this->config->all()['file_manager'] ?? [];
        if (is_array($section) && ($section['allow_sensitive_roots'] ?? false) === true) {
            $this->add('warning', 'Racines sensibles', 'file_manager.allow_sensitive_roots=true : le gestionnaire peut atteindre le code et les secrets du projet.');
        }
        try {
            $roots = (new FileManagerService($this->config))->roots();
        } catch (FileManagerConfigurationException $error) {
            $this->add('error', 'Gestionnaire de fichiers', $error->getMessage());
            return;
        }
        if ($roots === []) {
            $this->add('warning', 'Gestionnaire de fichiers', 'aucune racine configurée');
            return;
        }
        $this->add('ok', 'Gestionnaire de fichiers', count($roots) . ' racine(s) accessible(s)');
    }

    private function checkArchiveEncryption(): void
    {
        if (!ArchivePackage::available()) {
            $this->add('warning', 'Chiffrement ZIP AES-256', 'extension zip, zlib ou OpenSSL AES-256 absente (sauvegardes chiffrées indisponibles)');
            return;
        }
        $inner = tempnam(sys_get_temp_dir(), 'wm-zip-inner-');
        $outer = tempnam(sys_get_temp_dir(), 'wm-zip-outer-');
        if ($inner === false || $outer === false) {
            if (is_string($inner)) @unlink($inner);
            if (is_string($outer)) @unlink($outer);
            $this->add('warning', 'Chiffrement ZIP AES-256', 'test impossible');
            return;
        }
        @unlink($inner);
        @unlink($outer);
        try {
            $zip = new \ZipArchive();
            if ($zip->open($inner, \ZipArchive::CREATE) !== true) {
                throw new \RuntimeException('open');
            }
            $zip->addFromString('probe.txt', 'ok');
            $zip->addFromString('manifest.json', '{"format":"wm-backup"}');
            $zip->close();
            ArchivePackage::wrap($inner, $outer, 'mot-de-passe-de-test');
            ArchivePackage::verify($outer, 'mot-de-passe-de-test');
            $manifest = ArchivePackage::readManifest($outer, 'mot-de-passe-de-test');
            if ($manifest['manifest'] !== '{"format":"wm-backup"}') {
                throw new \RuntimeException('manifest');
            }
            $this->add('ok', 'Chiffrement ZIP AES-256', 'chiffrement global disponible');
        } catch (\Throwable) {
            $this->add('warning', 'Chiffrement ZIP AES-256', 'test de chiffrement en échec');
        } finally {
            @unlink($inner);
            @unlink($outer);
        }
    }

    private function add(string $level, string $label, string $detail): void
    {
        $this->results[] = ['level' => $level, 'label' => $label, 'detail' => $detail];
    }
}
