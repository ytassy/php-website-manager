<?php

declare(strict_types=1);

namespace WebsiteManager\Support;

use RuntimeException;

/** Création et vérification des répertoires d'état privés. */
final class Paths
{
    /** @var list<string> */
    private const DATA_DIRECTORIES = [
        'sessions', 'logs', 'locks', 'cache', 'tmp', 'jobs', 'restores', 'users', 'ratelimit', 'updates', 'mfa',
    ];

    public static function ensure(string $dataDir, string $archiveDir): void
    {
        self::directory($dataDir);
        foreach (self::DATA_DIRECTORIES as $name) {
            self::directory($dataDir . DIRECTORY_SEPARATOR . $name);
        }
        self::directory($archiveDir);
    }

    public static function directory(string $path): void
    {
        if (str_contains($path, "\0") || $path === '') {
            throw new RuntimeException('Chemin de données invalide.');
        }
        if (is_link($path)) {
            throw new RuntimeException('Un répertoire d\'état ne doit pas être un lien symbolique.');
        }
        if (!is_dir($path)) {
            if (!@mkdir($path, 0700, true) && !is_dir($path)) {
                throw new RuntimeException('Impossible de créer le répertoire de données.');
            }
        }
        if (!is_writable($path)) {
            throw new RuntimeException('Le répertoire de données n\'est pas accessible en écriture.');
        }
        @chmod($path, 0700);
    }
}
