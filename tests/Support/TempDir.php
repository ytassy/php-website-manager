<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Support;

use RuntimeException;

final class TempDir
{
    private string $path;

    public function __construct(string $prefix = 'wm-test-')
    {
        $base = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $this->path = $base . $prefix . bin2hex(random_bytes(8));
        if (!mkdir($this->path, 0700, true) && !is_dir($this->path)) {
            throw new RuntimeException('Impossible de créer le dossier temporaire de test.');
        }
    }

    public function path(string $suffix = ''): string
    {
        return $suffix === '' ? $this->path : $this->path . DIRECTORY_SEPARATOR . ltrim($suffix, DIRECTORY_SEPARATOR);
    }

    public function remove(): void
    {
        $this->delete($this->path);
    }

    private function delete(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->delete($path . DIRECTORY_SEPARATOR . $entry);
        }
        @rmdir($path);
    }
}
