<?php

declare(strict_types=1);

namespace WebsiteManager\FileManager;

use WebsiteManager\Config\Configuration;
use WebsiteManager\Http\HttpException;
use WebsiteManager\Support\AtomicFile;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;

/** Listage, arborescence, lecture et ouverture de fichiers en lecture seule. */
final class FileManagerService
{
    private readonly RootCollection $roots;
    private readonly PathResolver $resolver;
    private readonly \finfo $finfo;

    public function __construct(private readonly Configuration $config)
    {
        $this->roots = RootCollection::fromConfiguration($config);
        $this->resolver = new PathResolver();
        $this->finfo = new \finfo(FILEINFO_MIME_TYPE);
    }

    /** @return list<array{id:string,label:string,read_only:bool}> */
    public function roots(): array
    {
        return array_map(static fn (Root $root): array => [
            'id' => $root->id,
            'label' => $root->label,
            'path' => $root->path,
            'read_only' => $root->readOnly,
        ], $this->roots->all());
    }

    /** @return array<string, mixed> */
    public function list(
        string $rootId,
        string $path,
        int $page = 1,
        ?int $size = null,
        string $sort = 'name',
        string $direction = 'asc',
        bool $showHidden = false,
        bool $all = false,
    ): array {
        $root = $this->root($rootId);
        $absolute = $this->resolver->resolve($root, $path);
        if (!is_dir($absolute)) {
            throw new HttpException(404, 'NOT_FOUND', 'Dossier introuvable.');
        }
        $relative = $this->resolver->relative($root, $absolute);
        $entries = $this->entries($root, $absolute, $relative, $showHidden, $sort, $direction);
        $total = count($entries);
        $pageSize = $all ? max(1, $total) : ($size ?? $this->roots->pageSize);
        $pageSize = $all ? max(1, $total) : max(10, min(1000, $pageSize));
        $page = $all ? 1 : max(1, $page);
        $maxPage = max(1, (int) ceil($total / $pageSize));
        $page = $all ? 1 : min($page, $maxPage);
        $offset = $all ? 0 : ($page - 1) * $pageSize;
        $slice = $all ? $entries : array_slice($entries, $offset, $pageSize);

        return [
            'root' => $root->id,
            'path' => $relative,
            'read_only' => $root->readOnly,
            'entries' => $slice,
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
            'has_more' => $page < $maxPage,
            'breadcrumbs' => $this->breadcrumbs($root, $relative),
            'show_hidden' => $showHidden,
        ];
    }

    /** @return array<string, mixed> */
    public function tree(string $rootId, string $path = '', bool $showHidden = false): array
    {
        $root = $this->root($rootId);
        $absolute = $this->resolver->resolve($root, $path);
        if (!is_dir($absolute)) {
            throw new HttpException(404, 'NOT_FOUND', 'Dossier introuvable.');
        }
        $relative = $this->resolver->relative($root, $absolute);
        $children = [];
        $names = @scandir($absolute);
        if ($names === false) {
            throw new HttpException(500, 'INTERNAL', 'Dossier illisible.');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || $this->excluded($name)) {
                continue;
            }
            if (!$showHidden && str_starts_with($name, '.')) {
                continue;
            }
            $childAbsolute = $absolute . DIRECTORY_SEPARATOR . $name;
            if ($root->isHidden($childAbsolute)) {
                continue;
            }
            $stat = @lstat($childAbsolute);
            if ($stat === false || ($stat['mode'] & 0170000) === 0120000 || !is_dir($childAbsolute)) {
                continue;
            }
            $childRelative = $relative === '' ? $name : $relative . '/' . $name;
            $children[] = [
                'name' => $name,
                'path' => $childRelative,
                'type' => 'dir',
                'has_children' => $this->hasVisibleDirectory($root, $childAbsolute, $showHidden),
            ];
        }
        usort($children, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return ['root' => $root->id, 'path' => $relative, 'entries' => $children];
    }

    /**
     * Propriétés d'un fichier ou d'un dossier. Pour un dossier, la taille et
     * les compteurs sont calculés récursivement sur son contenu accessible
     * (hors éléments exclus, masqués ou liens symboliques).
     *
     * @return array<string, mixed>
     */
    public function properties(string $rootId, string $path): array
    {
        $root = $this->root($rootId);
        $absolute = $this->resolver->resolve($root, $path);
        $stat = @lstat($absolute);
        if ($stat === false) {
            throw new HttpException(404, 'NOT_FOUND', 'Élément introuvable.');
        }
        $kind = $stat['mode'] & 0170000;
        $relative = $this->resolver->relative($root, $absolute);
        $mode = $stat['mode'] & 0777;
        $isDir = $kind === 0040000;
        $isFile = $kind === 0100000;
        if (!$isDir && !$isFile) {
            throw new HttpException(404, 'NOT_FOUND', 'Type d’élément non pris en charge.');
        }
        $properties = [
            'name' => $relative === '' ? $root->label : basename($absolute),
            'path' => $relative,
            'type' => $isDir ? 'dir' : 'file',
            'size' => $isDir ? null : (int) $stat['size'],
            'mtime' => gmdate('c', $stat['mtime']),
            'mode' => $mode,
            'mode_text' => $this->modeText($mode),
            'extension' => $isDir ? null : strtolower(pathinfo($absolute, PATHINFO_EXTENSION)),
            'mime' => $isDir ? null : ($this->finfo->file($absolute) ?: null),
            'read_only' => $root->readOnly,
        ];
        if ($isDir) {
            $totals = $this->directoryTotals($root, $absolute);
            $properties['files_count'] = $totals['files'];
            $properties['directories_count'] = $totals['directories'];
            $properties['total_bytes'] = $totals['bytes'];
        }
        return $properties;
    }

    /** @return array{files:int,directories:int,bytes:int} */
    private function directoryTotals(Root $root, string $directory): array
    {
        $files = 0;
        $directories = 0;
        $bytes = 0;
        $stack = [[$directory, 0]];
        while ($stack !== []) {
            [$current, $depth] = array_pop($stack);
            if ($depth > 64) {
                continue;
            }
            $names = @scandir($current);
            if ($names === false) {
                continue;
            }
            foreach ($names as $name) {
                if ($name === '.' || $name === '..' || $this->excluded($name)) {
                    continue;
                }
                $child = $current . DIRECTORY_SEPARATOR . $name;
                if ($root->isHidden($child)) {
                    continue;
                }
                $stat = @lstat($child);
                if ($stat === false) {
                    continue;
                }
                $kind = $stat['mode'] & 0170000;
                if ($kind === 0040000) {
                    ++$directories;
                    $stack[] = [$child, $depth + 1];
                } elseif ($kind === 0100000) {
                    ++$files;
                    $bytes += (int) $stat['size'];
                }
            }
        }
        return ['files' => $files, 'directories' => $directories, 'bytes' => $bytes];
    }

    /** @return array<string, mixed> */
    public function read(string $rootId, string $path, bool $forEdit = false): array
    {
        $root = $this->root($rootId);
        $absolute = $this->resolver->resolve($root, $path);
        if (!is_file($absolute)) {
            throw new HttpException(404, 'NOT_FOUND', 'Fichier introuvable.');
        }
        $stat = @lstat($absolute);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            throw new HttpException(403, 'FORBIDDEN', 'Fichier invalide.');
        }
        $maxBytes = $forEdit ? $this->roots->maxEditBytes : $this->roots->maxPreviewBytes;
        if ($stat['size'] > $maxBytes) {
            throw new HttpException(413, 'TOO_LARGE', $forEdit
                ? 'Fichier trop volumineux pour l’éditeur.'
                : 'Fichier trop volumineux pour l’aperçu.');
        }
        try {
            $contents = AtomicFile::read($absolute, $maxBytes);
        } catch (\RuntimeException) {
            throw new HttpException(500, 'INTERNAL', 'Lecture du fichier impossible.');
        }
        $binary = str_contains($contents, "\0") || !mb_check_encoding($contents, 'UTF-8');
        $eol = str_contains($contents, "\r\n") ? 'CRLF' : 'LF';

        return [
            'root' => $root->id,
            'path' => $this->resolver->relative($root, $absolute),
            'name' => basename($absolute),
            'size' => $stat['size'],
            'mtime' => gmdate('c', $stat['mtime']),
            'hash' => hash('sha256', $contents),
            'binary' => $binary,
            'content' => $binary ? null : $contents,
            'extension' => strtolower(pathinfo($absolute, PATHINFO_EXTENSION)),
            'language' => $this->language($absolute),
            'eol' => $eol,
            'editable' => !$binary && !$root->readOnly && is_writable($absolute),
            'truncated' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function write(string $rootId, string $path, string $content, string $baseHash, string $eol = 'LF'): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        if (!in_array($eol, ['LF', 'CRLF'], true)) {
            throw new HttpException(400, 'VALIDATION', 'Fin de ligne invalide.');
        }
        if (strlen($content) > $this->roots->maxEditBytes) {
            throw new HttpException(413, 'TOO_LARGE', 'Contenu trop volumineux.');
        }
        $absolute = $this->resolver->resolve($root, $path);
        if (!is_file($absolute)) {
            throw new HttpException(404, 'NOT_FOUND', 'Fichier introuvable.');
        }
        $stat = @lstat($absolute);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            throw new HttpException(403, 'FORBIDDEN', 'Fichier invalide.');
        }
        if (str_contains($content, "\0") || !mb_check_encoding($content, 'UTF-8')) {
            throw new HttpException(400, 'VALIDATION', 'Le contenu doit être un texte UTF-8 sans octet nul.');
        }
        try {
            $current = AtomicFile::read($absolute, $this->roots->maxEditBytes);
        } catch (\RuntimeException) {
            throw new HttpException(500, 'INTERNAL', 'Lecture du fichier impossible.');
        }
        if (!hash_equals(hash('sha256', $current), $baseHash)) {
            throw new HttpException(409, 'CONFLICT', 'Le fichier a été modifié entre-temps. Rechargez-le avant d’enregistrer.');
        }
        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        if ($eol === 'CRLF') {
            $normalized = str_replace("\n", "\r\n", $normalized);
        }
        if (strlen($normalized) > $this->roots->maxEditBytes) {
            throw new HttpException(413, 'TOO_LARGE', 'Contenu trop volumineux.');
        }
        $mode = ($stat['mode'] & 0777) ?: 0644;
        try {
            AtomicFile::write($absolute, $normalized, $mode);
        } catch (\RuntimeException) {
            throw new HttpException(500, 'INTERNAL', 'Enregistrement impossible.');
        }
        clearstatcache(true, $absolute);
        $after = @lstat($absolute);
        return [
            'path' => $this->resolver->relative($root, $absolute),
            'hash' => hash('sha256', $normalized),
            'size' => $after === false ? strlen($normalized) : (int) $after['size'],
            'mtime' => gmdate('c', $after === false ? time() : $after['mtime']),
            'eol' => $eol,
        ];
    }

    /**
     * Ouvre un fichier pour le téléchargement, après vérification de l'inode.
     *
     * @return array{handle:resource,name:string,size:int,mime:string,path:string}
     */
    public function open(string $rootId, string $path): array
    {
        $root = $this->root($rootId);
        $absolute = $this->resolver->resolve($root, $path);
        if (!is_file($absolute)) {
            throw new HttpException(404, 'NOT_FOUND', 'Fichier introuvable.');
        }
        $handle = @fopen($absolute, 'rb');
        if ($handle === false) {
            throw new HttpException(404, 'NOT_FOUND', 'Fichier inaccessible.');
        }
        clearstatcache(true, $absolute);
        $current = @lstat($absolute);
        $opened = fstat($handle);
        if ($current === false || $opened === false
            || ($current['mode'] & 0170000) !== 0100000
            || $current['ino'] !== $opened['ino']
            || $current['dev'] !== $opened['dev']) {
            fclose($handle);
            throw new HttpException(403, 'FORBIDDEN', 'Fichier invalide.');
        }
        return [
            'handle' => $handle,
            'name' => basename($absolute),
            'size' => (int) $opened['size'],
            'mime' => $this->finfo->file($absolute) ?: 'application/octet-stream',
            'path' => $this->resolver->relative($root, $absolute),
        ];
    }



    /**
     * @param list<string> $paths
     * @return array<string, mixed>
     */
    public function zip(string $rootId, array $paths, string $name, string $destination = '', ?string $password = null): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        PathResolver::assertName($name);
        if (!str_ends_with(strtolower($name), '.zip')) {
            $name .= '.zip';
        }
        $destinationPath = $this->resolver->resolve($root, $destination);
        if (!is_dir($destinationPath)) {
            throw new HttpException(404, 'NOT_FOUND', 'Dossier de destination introuvable.');
        }
        $target = $destinationPath . DIRECTORY_SEPARATOR . $name;
        $this->assertTarget($root, $target);
        $temporary = $destinationPath . DIRECTORY_SEPARATOR . '.wm-zip-' . bin2hex(random_bytes(8));
        $zip = new \ZipArchive();
        if ($zip->open($temporary, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new HttpException(500, 'INTERNAL', 'Création de l’archive impossible.');
        }
        $encrypted = $password !== null && $password !== '';
        if ($encrypted && (strlen($password) > 1024 || str_contains($password, "\0"))) {
            @$zip->close();
            @unlink($temporary);
            throw new HttpException(400, 'VALIDATION', 'Mot de passe invalide.');
        }
        $entries = 0;
        $bytes = 0;
        try {
            foreach ($paths as $path) {
                if ($path === '') {
                    throw new HttpException(400, 'VALIDATION', 'Chemin d’archive invalide.');
                }
                $source = $this->resolver->resolve($root, $path);
                if ($source === $root->path) {
                    throw new HttpException(403, 'FORBIDDEN', 'La racine ne peut pas être archivée.');
                }
                $this->addToZip($zip, $source, basename($source), $entries, $bytes, 0, $encrypted ? $password : null);
            }
            if ($entries === 0) {
                throw new HttpException(400, 'VALIDATION', 'Aucun élément à archiver.');
            }
            if (!$zip->close()) {
                throw new HttpException(500, 'INTERNAL', 'Finalisation de l’archive impossible.');
            }
        } catch (\Throwable $error) {
            @$zip->close();
            @unlink($temporary);
            throw $error;
        }
        @chmod($temporary, 0644);
        if (!@rename($temporary, $target)) {
            @unlink($temporary);
            throw new HttpException(500, 'INTERNAL', 'Publication de l’archive impossible.');
        }
        return $this->entry($root, $target);
    }

    /** @return array<string, mixed> */
    public function unzip(string $rootId, string $path, string $destination = '', string $mode = 'subfolder', ?string $password = null): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        if (!in_array($mode, ['subfolder', 'here'], true)) {
            throw new HttpException(400, 'VALIDATION', 'Mode d’extraction invalide.');
        }
        $archivePath = $this->resolver->resolve($root, $path);
        if (!is_file($archivePath)) {
            throw new HttpException(404, 'NOT_FOUND', 'Archive introuvable.');
        }
        $parent = $destination === ''
            ? dirname($archivePath)
            : $this->resolver->resolve($root, $destination);
        if (!is_dir($parent)) {
            throw new HttpException(404, 'NOT_FOUND', 'Dossier de destination introuvable.');
        }
        $base = $parent;
        $createdBase = false;
        if ($mode === 'subfolder') {
            $stem = pathinfo($archivePath, PATHINFO_FILENAME);
            $base = $parent . DIRECTORY_SEPARATOR . $stem;
            $this->assertTarget($root, $base);
            if (!@mkdir($base, 0755)) {
                throw new HttpException(500, 'INTERNAL', 'Création du dossier d’extraction impossible.');
            }
            $createdBase = true;
        }
        $zip = new \ZipArchive();
        if ($zip->open($archivePath) !== true) {
            if ($createdBase) @rmdir($base);
            throw new HttpException(400, 'VALIDATION', 'Archive ZIP invalide.');
        }
        if ($password !== null && $password !== '') {
            if (strlen($password) > 1024 || str_contains($password, "\0") || !$zip->setPassword($password)) {
                @$zip->close();
                if ($createdBase) @rmdir($base);
                throw new HttpException(400, 'VALIDATION', 'Mot de passe invalide.');
            }
        }
        try {
            $count = $zip->numFiles;
            if ($count > 10000) {
                throw new HttpException(413, 'TOO_LARGE', 'Archive trop volumineuse (nombre d’entrées).');
            }
            $total = 0;
            $targets = [];
            for ($i = 0; $i < $count; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new HttpException(400, 'VALIDATION', 'Entrée ZIP illisible.');
                }
                $name = $this->safeZipName((string) $stat['name']);
                if ($name === '') {
                    continue;
                }
                if ($stat['encryption_method'] !== 0) {
                    if ($password === null || $password === '') {
                        throw new HttpException(400, 'PASSWORD_REQUIRED', 'Cette archive est chiffrée : mot de passe requis.');
                    }
                    $probe = $zip->getStream((string) $stat['name']);
                    if ($probe === false) {
                        throw new HttpException(400, 'INVALID_PASSWORD', 'Mot de passe incorrect.');
                    }
                    fclose($probe);
                }
                $total += (int) $stat['size'];
                if ($total > 2 * 1024 * 1024 * 1024) {
                    throw new HttpException(413, 'TOO_LARGE', 'Archive décompressée trop volumineuse.');
                }
                $opsys = 0;
                $attributes = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === 3
                    && (($attributes >> 16) & 0170000) === 0120000) {
                    throw new HttpException(400, 'VALIDATION', 'Les liens symboliques ne sont pas extraits.');
                }
                $target = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);
                $this->resolver->assertInside($root, $target);
                if (file_exists($target) || is_link($target)) {
                    throw new HttpException(409, 'CONFLICT', 'Un élément de l’archive existe déjà : ' . $name);
                }
                $targets[] = ['name' => $name, 'zip_name' => (string) $stat['name'], 'target' => $target, 'dir' => str_ends_with((string) $stat['name'], '/')];
            }
            foreach ($targets as $item) {
                if ($item['dir']) {
                    $this->makeZipDirectory($item['target'], $root);
                    continue;
                }
                $this->extractZipEntry($zip, $item['zip_name'], $item['target'], $root, $password !== null && $password !== '');
            }
            $zip->close();
        } catch (\Throwable $error) {
            @$zip->close();
            if ($createdBase) {
                $this->removePath($base, 0);
            }
            throw $error;
        }
        return [
            'path' => $this->resolver->relative($root, $base),
            'entries' => count($targets),
            'mode' => $mode,
        ];
    }

    private function addToZip(\ZipArchive $zip, string $source, string $archiveName, int &$entries, int &$bytes, int $depth, ?string $password = null): void
    {
        if ($depth > 64) {
            throw new HttpException(500, 'INTERNAL', 'Arborescence trop profonde.');
        }
        if (is_link($source)) {
            return;
        }
        if (is_file($source)) {
            $size = (int) (filesize($source) ?: 0);
            if ($entries >= 10000 || $bytes + $size > 2 * 1024 * 1024 * 1024) {
                throw new HttpException(413, 'TOO_LARGE', 'Archive trop volumineuse.');
            }
            if (!@$zip->addFile($source, $archiveName)) {
                throw new HttpException(500, 'INTERNAL', 'Ajout à l’archive impossible.');
            }
            if (!$zip->setCompressionName($archiveName, \ZipArchive::CM_DEFLATE)) {
                throw new HttpException(500, 'INTERNAL', 'Compression de l’archive impossible.');
            }
            if ($password !== null && !$zip->setEncryptionName($archiveName, \ZipArchive::EM_AES_256, $password)) {
                throw new HttpException(500, 'INTERNAL', 'Chiffrement de l’archive impossible.');
            }
            ++$entries;
            $bytes += $size;
            return;
        }
        if (!is_dir($source)) {
            return;
        }
        $zip->addEmptyDir($archiveName);
        ++$entries;
        $names = @scandir($source);
        if ($names === false) {
            throw new HttpException(500, 'INTERNAL', 'Dossier illisible.');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || $this->excluded($name)) {
                continue;
            }
            $this->addToZip($zip, $source . DIRECTORY_SEPARATOR . $name, $archiveName . '/' . $name, $entries, $bytes, $depth + 1, $password);
        }
    }

    private function safeZipName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/')
            || preg_match('/\A[A-Za-z]:/', $name) === 1) {
            throw new HttpException(400, 'VALIDATION', 'Chemin d’archive interdit.');
        }
        $clean = [];
        foreach (explode('/', $name) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                throw new HttpException(400, 'VALIDATION', 'Chemin d’archive interdit.');
            }
            $clean[] = $part;
        }
        return implode('/', $clean);
    }

    private function makeZipDirectory(string $target, Root $root): void
    {
        $this->resolver->assertInside($root, $target);
        if (!@mkdir($target, 0755, true) && !is_dir($target)) {
            throw new HttpException(500, 'INTERNAL', 'Création du dossier d’extraction impossible.');
        }
        @chmod($target, 0755);
    }

    private function extractZipEntry(\ZipArchive $zip, string $name, string $target, Root $root, bool $encrypted = false): void
    {
        $this->resolver->assertInside($root, $target);
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new HttpException(500, 'INTERNAL', 'Création du dossier d’extraction impossible.');
        }
        $stream = $zip->getStream($name);
        if ($stream === false) {
            throw new HttpException($encrypted ? 400 : 500, $encrypted ? 'INVALID_PASSWORD' : 'INTERNAL', $encrypted
                ? 'Mot de passe requis ou incorrect.'
                : 'Lecture de l’entrée ZIP impossible.');
        }
        $temporary = $target . '.tmp.' . bin2hex(random_bytes(8));
        $out = @fopen($temporary, 'xb');
        if ($out === false) {
            fclose($stream);
            throw new HttpException(500, 'INTERNAL', 'Écriture de l’entrée ZIP impossible.');
        }
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false || ($chunk !== '' && fwrite($out, $chunk) === false)) {
                    throw new HttpException(500, 'INTERNAL', 'Écriture de l’entrée ZIP impossible.');
                }
            }
            fflush($out);
            if (function_exists('fsync')) @fsync($out);
        } finally {
            fclose($out);
            fclose($stream);
        }
        @chmod($temporary, 0644);
        if (is_link($target) || !@rename($temporary, $target)) {
            @unlink($temporary);
            throw new HttpException(500, 'INTERNAL', 'Publication de l’entrée ZIP impossible.');
        }
        @chmod($target, 0644);
    }

    /** @return array<string, mixed> */
    public function create(string $rootId, string $path, string $name, string $type): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        PathResolver::assertName($name);
        if (!in_array($type, ['file', 'dir'], true)) {
            throw new HttpException(400, 'VALIDATION', 'Type de création invalide.');
        }
        $parent = $this->resolver->resolve($root, $path);
        if (!is_dir($parent)) {
            throw new HttpException(404, 'NOT_FOUND', 'Dossier cible introuvable.');
        }
        $target = $parent . DIRECTORY_SEPARATOR . $name;
        $this->assertTarget($root, $target);
        if ($type === 'dir') {
            if (!@mkdir($target, 0755)) {
                throw new HttpException(500, 'INTERNAL', 'Création du dossier impossible.');
            }
            @chmod($target, 0755);
        } else {
            $handle = @fopen($target, 'xb');
            if ($handle === false) {
                throw new HttpException(500, 'INTERNAL', 'Création du fichier impossible.');
            }
            fclose($handle);
            @chmod($target, 0644);
        }
        return $this->entry($root, $target);
    }

    /** @return array<string, mixed> */
    public function rename(string $rootId, string $path, string $newName): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        PathResolver::assertName($newName);
        $source = $this->resolver->resolve($root, $path);
        if ($source === $root->path) {
            throw new HttpException(403, 'FORBIDDEN', 'La racine ne peut pas être renommée.');
        }
        $target = dirname($source) . DIRECTORY_SEPARATOR . $newName;
        $this->assertTarget($root, $target);
        if (!@rename($source, $target)) {
            throw new HttpException(500, 'INTERNAL', 'Renommage impossible.');
        }
        return $this->entry($root, $target);
    }

    /**
     * @param list<string> $paths
     * @return array{results:list<array<string,mixed>>,succeeded:int,skipped:int,failed:int}
     */
    public function copy(string $rootId, array $paths, string $destination, bool $overwrite = false, bool $ignoreExisting = false): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        $destinationPath = $this->resolver->resolve($root, $destination);
        if (!is_dir($destinationPath)) {
            throw new HttpException(404, 'NOT_FOUND', 'Dossier de destination introuvable.');
        }
        return $this->applyMany($paths, function (string $path) use ($root, $destinationPath, $overwrite, $ignoreExisting): bool {
            $source = $this->resolver->resolve($root, $path);
            if ($source === $root->path) {
                throw new HttpException(403, 'FORBIDDEN', 'La racine ne peut pas être copiée.');
            }
            if ($destinationPath === $source || str_starts_with($destinationPath . DIRECTORY_SEPARATOR, $source . DIRECTORY_SEPARATOR)) {
                throw new HttpException(400, 'VALIDATION', 'Impossible de copier un dossier dans lui-même.');
            }
            $target = $destinationPath . DIRECTORY_SEPARATOR . basename($source);
            if ($target === $source) return true;
            $this->assertTarget($root, $target, false);
            if (file_exists($target) || is_link($target)) {
                if ($ignoreExisting) return true;
                if (!$overwrite) throw new HttpException(409, 'CONFLICT', 'Un élément de ce nom existe déjà.');
                if (is_dir($source) !== is_dir($target)) {
                    throw new HttpException(409, 'CONFLICT', 'Types incompatibles : aucun élément ne sera supprimé.');
                }
                $this->copyPathMerge($source, $target, 0);
            } else {
                $this->copyPath($source, $target, 0);
            }
            return false;
        });
    }

    /**
     * @param list<string> $paths
     * @return array{results:list<array<string,mixed>>,succeeded:int,skipped:int,failed:int}
     */
    public function move(string $rootId, array $paths, string $destination, bool $overwrite = false, bool $ignoreExisting = false): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        $destinationPath = $this->resolver->resolve($root, $destination);
        if (!is_dir($destinationPath)) {
            throw new HttpException(404, 'NOT_FOUND', 'Dossier de destination introuvable.');
        }
        // Précontrôle global : si la cible est un dossier sélectionné (ou son
        // contenu), aucune partie de la sélection ne doit bouger.
        foreach ($paths as $path) {
            if ($path === '') {
                continue;
            }
            $source = $this->resolver->resolve($root, $path);
            if ($destinationPath === $source || str_starts_with($destinationPath . DIRECTORY_SEPARATOR, $source . DIRECTORY_SEPARATOR)) {
                throw new HttpException(400, 'VALIDATION', 'Impossible de déplacer un élément dans un dossier sélectionné ou dans son propre contenu.');
            }
        }
        return $this->applyMany($paths, function (string $path) use ($root, $destinationPath, $overwrite, $ignoreExisting): bool {
            $source = $this->resolver->resolve($root, $path);
            if ($source === $root->path) {
                throw new HttpException(403, 'FORBIDDEN', 'La racine ne peut pas être déplacée.');
            }
            $target = $destinationPath . DIRECTORY_SEPARATOR . basename($source);
            if ($target === $source) return true;
            $this->assertTarget($root, $target, false);
            if (file_exists($target) || is_link($target)) {
                if ($ignoreExisting) return true;
                if (!$overwrite) throw new HttpException(409, 'CONFLICT', 'Un élément de ce nom existe déjà.');
                if (is_dir($source) !== is_dir($target)) {
                    throw new HttpException(409, 'CONFLICT', 'Types incompatibles : aucun élément ne sera supprimé.');
                }
                $this->copyPathMerge($source, $target, 0);
                $this->removePath($source, 0);
                return false;
            }
            if (@rename($source, $target)) return false;
            $this->copyPath($source, $target, 0);
            $this->removePath($source, 0);
            return false;
        });
    }

    /**
     * @param list<string> $paths
     * @return array{results:list<array<string,mixed>>,succeeded:int,skipped:int,failed:int}
     */
    public function delete(string $rootId, array $paths): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        return $this->applyMany($paths, function (string $path) use ($root): bool {
            $source = $this->resolver->resolve($root, $path);
            if ($source === $root->path) {
                throw new HttpException(403, 'FORBIDDEN', 'La racine ne peut pas être supprimée.');
            }
            $this->removePath($source, 0);
            return false;
        });
    }

    /** @return array<string, mixed> */
    public function chmod(string $rootId, string $path, string $mode, bool $recursive = false): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        if (preg_match('/\A[0-7]{3,4}\z/', $mode) !== 1) {
            throw new HttpException(400, 'VALIDATION', 'Mode de permission invalide.');
        }
        $modeInt = octdec($mode);
        if ($modeInt > 0777) {
            throw new HttpException(400, 'VALIDATION', 'Les bits setuid/setgid ne sont pas autorisés.');
        }
        $target = $this->resolver->resolve($root, $path);
        if ($target === $root->path) {
            throw new HttpException(403, 'FORBIDDEN', 'La racine ne peut pas être modifiée.');
        }
        $this->applyMode($target, $modeInt, $recursive, 0);
        return ['path' => $this->resolver->relative($root, $target), 'mode' => $mode, 'mode_text' => $this->modeText($modeInt)];
    }

    /** @return array<string, mixed> */
    public function upload(string $rootId, string $path, string $name, string $temporary, int $size, bool $overwrite): array
    {
        $root = $this->root($rootId);
        $this->assertWritable($root);
        PathResolver::assertName($name);
        $parent = $this->resolver->resolve($root, $path);
        if (!is_dir($parent)) {
            throw new HttpException(404, 'NOT_FOUND', 'Dossier cible introuvable.');
        }
        $target = $parent . DIRECTORY_SEPARATOR . $name;
        $this->assertTarget($root, $target, !$overwrite);
        if (file_exists($target) && !$overwrite) {
            throw new HttpException(409, 'CONFLICT', 'Un fichier de ce nom existe déjà.');
        }
        if (is_dir($target)) {
            throw new HttpException(409, 'CONFLICT', 'Un dossier de ce nom existe déjà.');
        }
        $temporaryTarget = $parent . DIRECTORY_SEPARATOR . '.wm-upload-' . bin2hex(random_bytes(8));
        if (!@move_uploaded_file($temporary, $temporaryTarget)) {
            throw new HttpException(500, 'INTERNAL', 'Écriture du fichier téléversé impossible.');
        }
        @chmod($temporaryTarget, 0644);
        if (!@rename($temporaryTarget, $target)) {
            @unlink($temporaryTarget);
            throw new HttpException(500, 'INTERNAL', 'Publication du fichier téléversé impossible.');
        }
        return $this->entry($root, $target);
    }

    /** @return list<array<string, mixed>> */
    public function favorites(string $userId): array
    {
        $path = $this->favoritesPath($userId);
        if (!is_file($path)) {
            return [];
        }
        $data = JsonFile::read($path, 262144);
        $favorites = $data['favorites'] ?? [];
        return is_array($favorites) && array_is_list($favorites) ? array_values(array_filter($favorites, static fn ($item): bool => is_array($item))) : [];
    }

    /** @return array<string, mixed> */
    public function addFavorite(string $userId, string $kind, string $rootId, string $path, string $label): array
    {
        $root = $this->root($rootId);
        if (!in_array($kind, ['root', 'dir', 'file'], true)) {
            throw new HttpException(400, 'VALIDATION', 'Type de favori invalide.');
        }
        $relative = '';
        if ($kind !== 'root') {
            $absolute = $this->resolver->resolve($root, $path);
            if (($kind === 'dir' && !is_dir($absolute)) || ($kind === 'file' && !is_file($absolute))) {
                throw new HttpException(404, 'NOT_FOUND', 'Élément introuvable.');
            }
            $relative = $this->resolver->relative($root, $absolute);
        }
        $favorite = [
            'kind' => $kind,
            'root' => $root->id,
            'path' => $relative,
            'label' => trim($label) !== '' ? mb_substr(trim($label), 0, 120) : ($relative === '' ? $root->label : basename($relative)),
        ];
        $favorites = $this->favorites($userId);
        foreach ($favorites as $existing) {
            if (($existing['kind'] ?? '') === $kind && ($existing['root'] ?? '') === $root->id && ($existing['path'] ?? '') === $relative) {
                return $favorite;
            }
        }
        $favorites[] = $favorite;
        $this->writeFavorites($userId, $favorites);
        return $favorite;
    }

    public function removeFavorite(string $userId, string $rootId, string $path): void
    {
        $favorites = array_values(array_filter($this->favorites($userId), static function (array $item) use ($rootId, $path): bool {
            return !(($item['root'] ?? '') === $rootId && ($item['path'] ?? '') === $path);
        }));
        $this->writeFavorites($userId, $favorites);
    }

    private function favoritesPath(string $userId): string
    {
        if (preg_match('/\A[a-z0-9][a-z0-9._-]{0,39}\z/', $userId) !== 1) {
            throw new HttpException(403, 'FORBIDDEN', 'Utilisateur invalide.');
        }
        return $this->config->dataDir() . DIRECTORY_SEPARATOR . 'users' . DIRECTORY_SEPARATOR . $userId . DIRECTORY_SEPARATOR . 'favorites.json';
    }

    /** @param list<array<string, mixed>> $favorites */
    private function writeFavorites(string $userId, array $favorites): void
    {
        $path = $this->favoritesPath($userId);
        Paths::directory(dirname($path));
        JsonFile::write($path, ['schema' => 1, 'favorites' => $favorites], 0600);
    }

    /**
     * @param list<mixed> $paths
     * @return array{results:list<array<string,mixed>>,succeeded:int,skipped:int,failed:int}
     */
    private function applyMany(array $paths, callable $operation): array
    {
        $results = [];
        $succeeded = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($paths as $path) {
            if (!is_string($path) || strlen($path) > 4096) {
                $results[] = ['path' => '', 'ok' => false, 'error' => 'Chemin invalide.'];
                ++$failed;
                continue;
            }
            try {
                $wasSkipped = $operation($path) === true;
                $results[] = ['path' => $path, 'ok' => true, 'skipped' => $wasSkipped];
                if ($wasSkipped) ++$skipped; else ++$succeeded;
            } catch (HttpException $error) {
                $results[] = ['path' => $path, 'ok' => false, 'error' => $error->getMessage()];
                ++$failed;
            } catch (\Throwable) {
                $results[] = ['path' => $path, 'ok' => false, 'error' => 'Opération impossible.'];
                ++$failed;
            }
        }
        return ['results' => $results, 'succeeded' => $succeeded, 'skipped' => $skipped, 'failed' => $failed];
    }

    private function copyPathMerge(string $source, string $target, int $depth): void
    {
        if ($depth > 64) throw new HttpException(500, 'INTERNAL', 'Arborescence trop profonde.');
        if (is_link($source)) throw new HttpException(403, 'FORBIDDEN', 'Les liens symboliques ne sont pas copiés.');
        if (is_file($source)) {
            if (is_dir($target) || is_link($target)) {
                throw new HttpException(409, 'CONFLICT', 'Un dossier ou lien existe déjà à la place du fichier.');
            }
            if (!@copy($source, $target)) throw new HttpException(500, 'INTERNAL', 'Copie de fichier impossible.');
            @chmod($target, fileperms($source) & 0777);
            return;
        }
        if (!is_dir($source)) throw new HttpException(400, 'VALIDATION', 'Élément non copiable.');
        if (file_exists($target) && !is_dir($target)) {
            throw new HttpException(409, 'CONFLICT', 'Un fichier existe déjà à la place du dossier.');
        }
        if (is_link($target)) throw new HttpException(403, 'FORBIDDEN', 'La cible est un lien symbolique.');
        if (!is_dir($target) && !@mkdir($target, 0755) && !is_dir($target)) {
            throw new HttpException(500, 'INTERNAL', 'Création du dossier impossible.');
        }
        $names = @scandir($source);
        if ($names === false) throw new HttpException(500, 'INTERNAL', 'Dossier illisible.');
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') continue;
            $this->copyPathMerge($source . DIRECTORY_SEPARATOR . $name, $target . DIRECTORY_SEPARATOR . $name, $depth + 1);
        }
    }

    private function copyPath(string $source, string $target, int $depth): void
    {
        if ($depth > 64) {
            throw new HttpException(500, 'INTERNAL', 'Arborescence trop profonde.');
        }
        if (is_link($source)) {
            throw new HttpException(403, 'FORBIDDEN', 'Les liens symboliques ne sont pas copiés.');
        }
        if (is_file($source)) {
            if (!@copy($source, $target)) {
                throw new HttpException(500, 'INTERNAL', 'Copie de fichier impossible.');
            }
            @chmod($target, fileperms($source) & 0777);
            return;
        }
        if (!is_dir($source)) {
            throw new HttpException(400, 'VALIDATION', 'Élément non copiable.');
        }
        if (!@mkdir($target, 0755) && !is_dir($target)) {
            throw new HttpException(500, 'INTERNAL', 'Création du dossier impossible.');
        }
        $names = @scandir($source);
        if ($names === false) {
            throw new HttpException(500, 'INTERNAL', 'Dossier illisible.');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $this->copyPath($source . DIRECTORY_SEPARATOR . $name, $target . DIRECTORY_SEPARATOR . $name, $depth + 1);
        }
    }

    private function removePath(string $path, int $depth): void
    {
        if ($depth > 64) {
            throw new HttpException(500, 'INTERNAL', 'Arborescence trop profonde.');
        }
        if (is_link($path)) {
            if (!@unlink($path)) {
                throw new HttpException(500, 'INTERNAL', 'Suppression du lien impossible.');
            }
            return;
        }
        if (is_file($path)) {
            if (!@unlink($path)) {
                throw new HttpException(500, 'INTERNAL', 'Suppression du fichier impossible.');
            }
            return;
        }
        if (!is_dir($path)) {
            throw new HttpException(400, 'VALIDATION', 'Élément non supprimable.');
        }
        $names = @scandir($path);
        if ($names === false) {
            throw new HttpException(500, 'INTERNAL', 'Dossier illisible.');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $this->removePath($path . DIRECTORY_SEPARATOR . $name, $depth + 1);
        }
        if (!@rmdir($path)) {
            throw new HttpException(500, 'INTERNAL', 'Suppression du dossier impossible.');
        }
    }

    private function applyMode(string $path, int $mode, bool $recursive, int $depth): void
    {
        if ($depth > 64) {
            throw new HttpException(500, 'INTERNAL', 'Arborescence trop profonde.');
        }
        if (is_link($path)) {
            throw new HttpException(403, 'FORBIDDEN', 'Les liens symboliques ne sont pas modifiés.');
        }
        if (!@chmod($path, $mode)) {
            throw new HttpException(500, 'INTERNAL', 'Modification des permissions impossible.');
        }
        if (!$recursive || !is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $this->applyMode($path . DIRECTORY_SEPARATOR . $name, $mode, true, $depth + 1);
        }
    }

    private function language(string $absolute): string
    {
        $name = strtolower(basename($absolute));
        if ($name === '.htaccess') {
            return 'Apache';
        }
        $extension = strtolower(pathinfo($absolute, PATHINFO_EXTENSION));
        return match ($extension) {
            'php', 'phtml', 'php3', 'php4', 'php5' => 'PHP',
            'css' => 'CSS',
            'scss', 'sass' => 'SCSS',
            'js', 'mjs', 'cjs' => 'JavaScript',
            'json' => 'JSON',
            'jsonl', 'ndjson' => 'JSONL',
            'html', 'htm' => 'HTML',
            'md', 'markdown' => 'Markdown',
            'sql' => 'SQL',
            'xml', 'svg' => 'XML',
            'yml', 'yaml' => 'YAML',
            'ini', 'conf', 'cnf' => 'Configuration',
            'sh', 'bash' => 'Shell',
            'twig' => 'Twig',
            default => 'Texte',
        };
    }

    private function assertWritable(Root $root): void
    {
        if ($root->readOnly) {
            throw new HttpException(403, 'FORBIDDEN', 'Cette racine est en lecture seule.');
        }
    }

    private function assertTarget(Root $root, string $target, bool $mustNotExist = true): void
    {
        $this->resolver->assertInside($root, $target);
        $stat = @lstat($target);
        if ($stat !== false) {
            if (($stat['mode'] & 0170000) === 0120000) {
                throw new HttpException(403, 'FORBIDDEN', 'La cible est un lien symbolique.');
            }
            if ($mustNotExist) {
                throw new HttpException(409, 'CONFLICT', 'Un élément de ce nom existe déjà.');
            }
        }
    }

    /** @return array<string, mixed> */
    private function entry(Root $root, string $absolute): array
    {
        $stat = @lstat($absolute);
        if ($stat === false) {
            throw new HttpException(500, 'INTERNAL', 'Élément créé illisible.');
        }
        $isDir = ($stat['mode'] & 0170000) === 0040000;
        return [
            'name' => basename($absolute),
            'path' => $this->resolver->relative($root, $absolute),
            'type' => $isDir ? 'dir' : 'file',
            'size' => $isDir ? null : (int) $stat['size'],
            'mtime' => gmdate('c', $stat['mtime']),
            'mode' => $stat['mode'] & 0777,
            'mode_text' => $this->modeText($stat['mode'] & 0777),
            'extension' => $isDir ? null : strtolower(pathinfo($absolute, PATHINFO_EXTENSION)),
            'read_only' => $root->readOnly,
        ];
    }

    private function root(string $rootId): Root
    {
        try {
            return $this->roots->get($rootId);
        } catch (FileManagerConfigurationException) {
            throw new HttpException(404, 'NOT_FOUND', 'Racine introuvable.');
        }
    }

    /** @return list<array<string, mixed>> */
    private function entries(Root $root, string $absolute, string $relative, bool $showHidden, string $sort, string $direction): array
    {
        $names = @scandir($absolute);
        if ($names === false) {
            throw new HttpException(500, 'INTERNAL', 'Dossier illisible.');
        }
        $entries = [];
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || $this->excluded($name)) {
                continue;
            }
            if (!$showHidden && str_starts_with($name, '.')) {
                continue;
            }
            $path = $absolute . DIRECTORY_SEPARATOR . $name;
            if ($root->isHidden($path)) {
                continue;
            }
            $stat = @lstat($path);
            if ($stat === false) {
                continue;
            }
            $kind = $stat['mode'] & 0170000;
            if ($kind === 0120000) {
                continue;
            }
            $isDir = $kind === 0040000;
            $isFile = $kind === 0100000;
            if (!$isDir && !$isFile) {
                continue;
            }
            $entryPath = $relative === '' ? $name : $relative . '/' . $name;
            $entries[] = [
                'name' => $name,
                'path' => $entryPath,
                'type' => $isDir ? 'dir' : 'file',
                'size' => $isDir ? null : (int) $stat['size'],
                'mtime' => gmdate('c', $stat['mtime']),
                'mode' => $stat['mode'] & 0777,
                'mode_text' => $this->modeText($stat['mode'] & 0777),
                'extension' => $isFile ? strtolower(pathinfo($name, PATHINFO_EXTENSION)) : null,
                'read_only' => $root->readOnly,
            ];
        }

        $direction = $direction === 'desc' ? -1 : 1;
        usort($entries, function (array $a, array $b) use ($sort, $direction): int {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'dir' ? -1 : 1;
            }
            $result = match ($sort) {
                'size' => ((int) ($a['size'] ?? 0)) <=> ((int) ($b['size'] ?? 0)),
                'mtime' => strcmp((string) $a['mtime'], (string) $b['mtime']),
                default => strnatcasecmp($a['name'], $b['name']),
            };
            return $result * $direction;
        });
        return $entries;
    }

    private function excluded(string $name): bool
    {
        return in_array($name, $this->roots->excludedNames(), true);
    }

    private function hasVisibleDirectory(Root $root, string $directory, bool $showHidden): bool
    {
        $names = @scandir($directory);
        if ($names === false) {
            return false;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || $this->excluded($name)
                || (!$showHidden && str_starts_with($name, '.'))) {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $name;
            if ($root->isHidden($path)) {
                continue;
            }
            $stat = @lstat($path);
            if ($stat !== false && ($stat['mode'] & 0170000) === 0040000) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array{name:string,path:string}> */
    private function breadcrumbs(Root $root, string $relative): array
    {
        $breadcrumbs = [['name' => $root->label, 'path' => '']];
        if ($relative === '') {
            return $breadcrumbs;
        }
        $path = '';
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '') {
                continue;
            }
            $path = $path === '' ? $segment : $path . '/' . $segment;
            $breadcrumbs[] = ['name' => $segment, 'path' => $path];
        }
        return $breadcrumbs;
    }

    private function modeText(int $mode): string
    {
        $text = '';
        $bits = [0400 => 'r', 0200 => 'w', 0100 => 'x', 040 => 'r', 020 => 'w', 010 => 'x', 04 => 'r', 02 => 'w', 01 => 'x'];
        foreach ($bits as $bit => $char) {
            $text .= ($mode & $bit) !== 0 ? $char : '-';
        }
        return $text;
    }
}
