<?php

declare(strict_types=1);

namespace WebsiteManager\Support;

use RuntimeException;

/** Écriture atomique de fichiers privés sur le même système de fichiers. */
final class AtomicFile
{
    public static function write(string $path, string $contents, int $mode = 0600, bool $sync = true): void
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new RuntimeException('Chemin de fichier invalide.');
        }
        $directory = dirname($path);
        if (is_link($directory)) {
            throw new RuntimeException('Le répertoire cible est un lien symbolique.');
        }
        if (!is_dir($directory)) {
            Paths::directory($directory);
        }

        $temporary = $path . '.tmp.' . bin2hex(random_bytes(8));
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Impossible de créer le fichier temporaire.');
        }

        try {
            if (!@chmod($temporary, $mode)) {
                throw new RuntimeException('Impossible de protéger le fichier temporaire.');
            }
            $position = 0;
            $length = strlen($contents);
            while ($position < $length) {
                $written = fwrite($handle, substr($contents, $position));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Écriture de fichier incomplète.');
                }
                $position += $written;
            }
            if (!fflush($handle) || ($sync && function_exists('fsync') && !fsync($handle))) {
                throw new RuntimeException('Écriture de fichier incomplète.');
            }
        } finally {
            fclose($handle);
        }

        if (is_link($path)) {
            @unlink($temporary);
            throw new RuntimeException('Le fichier cible est un lien symbolique.');
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Impossible de publier le fichier.');
        }
        @chmod($path, $mode);
    }

    public static function read(string $path, int $maxBytes = 1048576): string
    {
        if (is_link($path) || !is_file($path)) {
            throw new RuntimeException('Fichier introuvable.');
        }
        $stat = @lstat($path);
        if ($stat === false || $stat['size'] > $maxBytes) {
            throw new RuntimeException('Fichier trop volumineux ou illisible.');
        }
        $contents = @file_get_contents($path, false, null, 0, $maxBytes + 1);
        if (!is_string($contents) || strlen($contents) > $maxBytes) {
            throw new RuntimeException('Fichier illisible.');
        }
        return $contents;
    }
}
