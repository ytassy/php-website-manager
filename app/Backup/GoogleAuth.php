<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use Google\Client;
use WebsiteManager\Support\AtomicFile;

/** Authentification Google via compte de service ou OAuth utilisateur. */
final class GoogleAuth
{
    /**
     * @param array<string, mixed> $auth
     * @param list<string> $scopes
     */
    public static function client(array $auth, array $scopes): Client
    {
        $type = (string) ($auth['type'] ?? 'service_account');
        $client = new Client();
        $client->setApplicationName('PHP Website Manager');
        $client->setScopes($scopes);
        $client->setAccessType('offline');
        if ($type === 'service_account') {
            if (is_array($auth['credentials'] ?? null)) {
                $client->setAuthConfig($auth['credentials']);
            } elseif (is_string($auth['file'] ?? null) && is_file($auth['file'])) {
                $client->setAuthConfig($auth['file']);
            } elseif (is_string($auth['client_email'] ?? null) && is_string($auth['private_key'] ?? null)) {
                $client->setAuthConfig($auth);
            } else {
                throw new BackupException('Credentials Google service account manquants.');
            }
            return $client;
        }
        if ($type === 'oauth') {
            $clientFile = $auth['client_file'] ?? null;
            $tokenFile = $auth['token_file'] ?? null;
            if (!is_string($clientFile) || !is_file($clientFile) || !is_string($tokenFile) || !is_file($tokenFile)) {
                throw new BackupException('Fichiers OAuth Google manquants.');
            }
            $client->setAuthConfig(self::readPhpOrJson($clientFile));
            $token = self::readPhpOrJson($tokenFile);
            $client->setAccessToken($token);
            if ($client->isAccessTokenExpired()) {
                $refresh = $client->getRefreshToken();
                if (!is_string($refresh) || $refresh === '') {
                    throw new BackupException('Refresh token Google absent.');
                }
                $newToken = $client->fetchAccessTokenWithRefreshToken($refresh);
                self::writeToken($tokenFile, $newToken);
                $client->setAccessToken($newToken);
            }
            return $client;
        }
        throw new BackupException('Type d’authentification Google inconnu.');
    }

    /** @return array<string, mixed> */
    private static function readPhpOrJson(string $path): array
    {
        if (str_ends_with($path, '.php')) {
            $data = require $path;
        } else {
            $data = json_decode((string) file_get_contents($path), true);
        }
        if (!is_array($data)) throw new BackupException('Fichier de credentials Google invalide.');
        return $data;
    }

    /** @param array<string, mixed> $token */
    private static function writeToken(string $path, array $token): void
    {
        if (str_ends_with($path, '.php')) {
            AtomicFile::write($path, "<?php\n\nreturn " . var_export($token, true) . ";\n", 0600);
            return;
        }
        $json = json_encode($token, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        AtomicFile::write($path, $json, 0600);
    }
}
