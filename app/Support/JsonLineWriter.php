<?php

declare(strict_types=1);

namespace WebsiteManager\Support;

use JsonException;

/** Écriture append-only de lignes JSON, avec verrou et permissions privées. */
final class JsonLineWriter
{
    public function __construct(private readonly string $directory)
    {
    }

    /** @param array<string, mixed> $record */
    public function append(string $filename, array $record): void
    {
        try {
            Paths::directory($this->directory);
            $path = $this->directory . DIRECTORY_SEPARATOR . $filename;
            if (is_link($path)) {
                return;
            }
            $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            $handle = @fopen($path, 'ab');
            if ($handle === false) {
                return;
            }
            try {
                @chmod($path, 0600);
                flock($handle, LOCK_EX);
                fwrite($handle, $line);
                fflush($handle);
                flock($handle, LOCK_UN);
            } finally {
                fclose($handle);
            }
        } catch (JsonException) {
            // Le journal ne doit jamais faire échouer une requête.
        }
    }
}
