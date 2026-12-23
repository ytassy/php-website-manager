<?php

declare(strict_types=1);

namespace WebsiteManager\Support;

use JsonException;
use RuntimeException;

/** Lecture/écriture JSON privée et validée. */
final class JsonFile
{
    /** @return array<string, mixed> */
    public static function read(string $path, int $maxBytes = 1048576): array
    {
        $contents = AtomicFile::read($path, $maxBytes);
        try {
            $data = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Fichier JSON invalide.');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Fichier JSON invalide.');
        }
        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function write(string $path, array $data, int $mode = 0600, bool $sync = true): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        AtomicFile::write($path, $json, $mode, $sync);
    }
}
