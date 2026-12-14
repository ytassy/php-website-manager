<?php

declare(strict_types=1);

namespace WebsiteManager\FileManager;

use WebsiteManager\Http\HttpException;

/** Résolution confinée d'un chemin relatif dans une racine. */
final class PathResolver
{
    public function resolve(Root $root, string $relative, bool $mustExist = true): string
    {
        if (strlen($relative) > 4096 || str_contains($relative, "\0") || str_contains($relative, '\\')) {
            throw new HttpException(400, 'VALIDATION', 'Chemin invalide.');
        }
        if ($relative !== '' && $relative[0] === '/') {
            throw new HttpException(400, 'VALIDATION', 'Le chemin doit être relatif.');
        }

        $candidate = $root->path;
        foreach (explode('/', $relative) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..' || preg_match('/[\x00-\x1f\x7f]/', $part) === 1) {
                throw new HttpException(400, 'VALIDATION', 'Chemin invalide.');
            }
            $candidate .= DIRECTORY_SEPARATOR . $part;
            $stat = @lstat($candidate);
            if ($stat === false) {
                if ($mustExist) {
                    throw new HttpException(404, 'NOT_FOUND', 'Élément introuvable.');
                }
                continue;
            }
            if (($stat['mode'] & 0170000) === 0120000) {
                throw new HttpException(403, 'FORBIDDEN', 'Les liens symboliques ne sont pas accessibles.');
            }
        }

        $real = realpath($candidate);
        if ($real === false) {
            throw new HttpException(404, 'NOT_FOUND', 'Élément introuvable.');
        }
        $this->assertInside($root, $real);
        if ($root->isHidden($real)) {
            throw new HttpException(403, 'FORBIDDEN', 'Élément masqué.');
        }
        return $real;
    }

    public static function assertName(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255
            || str_contains($name, '/') || str_contains($name, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new HttpException(400, 'VALIDATION', 'Nom de fichier invalide.');
        }
    }

    public function assertInside(Root $root, string $absolute): void
    {
        $rootPath = rtrim($root->path, DIRECTORY_SEPARATOR);
        if ($absolute !== $rootPath && !str_starts_with($absolute, $rootPath . DIRECTORY_SEPARATOR)) {
            throw new HttpException(403, 'FORBIDDEN', 'Chemin hors de la racine autorisée.');
        }
    }

    public function relative(Root $root, string $absolute): string
    {
        $this->assertInside($root, $absolute);
        if ($absolute === $root->path) {
            return '';
        }
        return ltrim(substr($absolute, strlen($root->path)), DIRECTORY_SEPARATOR);
    }
}
