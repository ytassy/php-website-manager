<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/**
 * Parcours reprenable d'un dossier source.
 *
 * Le curseur ne contient que la pile des dossiers ouverts et l'offset courant
 * dans chacun : il reste minuscule et peut être enregistré entre deux étapes.
 * Les listes de noms ne sont gardées qu'en mémoire, le temps d'une étape.
 *
 * Le même parcours sert à l'analyse (estimation des volumes), à la collecte
 * (ajout au ZIP) et à la vérification stricte (relecture du disque).
 */
final class BackupDirectoryWalker
{
    private const MAX_DEPTH = 64;
    private const MAX_SIZE_WARNINGS = 20;

    /** @var list<array{abs:string,rel:string,depth:int,offset:int}> */
    private array $stack;

    /** @var array<string, list<string>> */
    private array $namesByDirectory = [];

    private int $skippedSymlinks = 0;
    private int $skippedUnreadable = 0;

    /** @var list<string> */
    private array $tooLarge = [];

    /**
     * @param list<string> $exclude
     * @param list<string> $include
     * @param array<string, mixed>|null $cursor
     */
    private function __construct(
        string $root,
        private readonly array $exclude,
        private readonly array $include,
        private readonly ?int $maxFileBytes,
        ?array $cursor,
    ) {
        $stack = null;

        if (is_array($cursor) && is_array($cursor['stack'] ?? null)) {
            $stack = [];
            foreach ($cursor['stack'] as $entry) {
                if (!is_array($entry) || !isset($entry['abs'])) {
                    continue;
                }
                $stack[] = [
                    'abs' => (string) $entry['abs'],
                    'rel' => (string) ($entry['rel'] ?? ''),
                    'depth' => (int) ($entry['depth'] ?? 0),
                    'offset' => (int) ($entry['offset'] ?? 0),
                ];
            }
        }

        $this->stack = $stack ?? [[
            'abs' => $root,
            'rel' => '',
            'depth' => 0,
            'offset' => 0,
        ]];
    }

    /**
     * Ouvre un dossier source configuré, en validant son chemin.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed>|null $cursor
     */
    public static function open(string $path, array $source, ?array $cursor = null): self
    {
        if ($path === '' || $path[0] !== DIRECTORY_SEPARATOR || str_contains($path, "\0") || is_link($path)) {
            throw new BackupException('Chemin source invalide.');
        }

        $real = realpath($path);
        if ($real === false || !is_dir($real) || !is_readable($real)) {
            throw new BackupException('Dossier source introuvable ou illisible.');
        }

        $exclude = is_array($source['exclude'] ?? null) ? $source['exclude'] : [];
        $include = is_array($source['include'] ?? null) ? $source['include'] : [];
        $maxFile = $source['max_file_bytes'] ?? null;

        return new self(
            $real,
            array_values(array_filter($exclude, 'is_string')),
            array_values(array_filter($include, 'is_string')),
            is_int($maxFile) ? $maxFile : null,
            $cursor,
        );
    }

    /** @return array{stack:list<array{abs:string,rel:string,depth:int,offset:int}>} */
    public function cursor(): array
    {
        return ['stack' => $this->stack];
    }

    /**
     * Retourne le prochain élément à traiter, ou null en fin de parcours.
     *
     * Un événement `pause` est renvoyé sans consommer d'entrée lorsque le
     * rappel demande une interruption (échéance d'étape atteinte).
     *
     * @param callable():bool|null $shouldPause
     * @return array<string, mixed>|null
     */
    public function next(?callable $shouldPause = null): ?array
    {
        while ($this->stack !== []) {
            if ($shouldPause !== null && $shouldPause()) {
                return ['type' => 'pause'];
            }

            $index = count($this->stack) - 1;
            $entry = &$this->stack[$index];
            $absolute = (string) $entry['abs'];
            $names = $this->names($absolute);

            if ($names === null) {
                ++$this->skippedUnreadable;
                unset($entry);
                array_pop($this->stack);
                continue;
            }

            $offset = (int) $entry['offset'];
            if ($offset >= count($names)) {
                unset($entry);
                array_pop($this->stack);
                continue;
            }

            $name = (string) $names[$offset];
            $entry['offset'] = $offset + 1;
            $relativeBase = (string) $entry['rel'];
            $depth = (int) $entry['depth'];
            unset($entry);

            if ($name === '.' || $name === '..') {
                continue;
            }

            $relative = $relativeBase === '' ? $name : $relativeBase . '/' . $name;
            if ($this->matches($relative, $this->exclude)) {
                continue;
            }

            $child = $absolute . DIRECTORY_SEPARATOR . $name;
            $stat = @lstat($child);
            if ($stat === false) {
                ++$this->skippedUnreadable;
                continue;
            }

            $kind = ((int) $stat['mode']) & 0170000;
            if ($kind === 0120000) {
                ++$this->skippedSymlinks;
                continue;
            }

            if ($kind === 0040000) {
                if ($depth + 1 > self::MAX_DEPTH) {
                    throw new BackupException('Arborescence trop profonde.');
                }
                $this->stack[] = [
                    'abs' => $child,
                    'rel' => $relative,
                    'depth' => $depth + 1,
                    'offset' => 0,
                ];
                return [
                    'type' => 'dir',
                    'absolute' => $child,
                    'relative' => $relative,
                    'permissions' => ((int) $stat['mode']) & 0777,
                ];
            }

            if ($this->include !== [] && !$this->matches($relative, $this->include)) {
                continue;
            }

            if ($kind !== 0100000 || !is_readable($child)) {
                ++$this->skippedUnreadable;
                continue;
            }

            $size = (int) $stat['size'];
            if ($this->maxFileBytes !== null && $size > $this->maxFileBytes) {
                ++$this->skippedUnreadable;
                if (count($this->tooLarge) < self::MAX_SIZE_WARNINGS) {
                    $this->tooLarge[] = $relative;
                }
                continue;
            }

            return [
                'type' => 'file',
                'absolute' => $child,
                'relative' => $relative,
                'size' => $size,
                'mtime' => (int) $stat['mtime'],
            ];
        }

        return null;
    }

    /**
     * Compteurs d'éléments ignorés depuis le dernier appel (remis à zéro).
     *
     * @return array{symlinks:int,unreadable:int,too_large:list<string>}
     */
    public function pullSkipped(): array
    {
        $skipped = [
            'symlinks' => $this->skippedSymlinks,
            'unreadable' => $this->skippedUnreadable,
            'too_large' => $this->tooLarge,
        ];
        $this->skippedSymlinks = 0;
        $this->skippedUnreadable = 0;
        $this->tooLarge = [];

        return $skipped;
    }

    /** @return list<string>|null */
    private function names(string $directory): ?array
    {
        if (!array_key_exists($directory, $this->namesByDirectory)) {
            $names = @scandir($directory);
            if ($names === false) {
                return null;
            }
            $this->namesByDirectory[$directory] = $names;
        }

        return $this->namesByDirectory[$directory];
    }

    /** @param list<string> $patterns */
    private function matches(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === '') {
                continue;
            }
            $pattern = str_replace('**', '*', $pattern);
            if (fnmatch($pattern, $path, FNM_PATHNAME) || fnmatch($pattern, basename($path), FNM_PATHNAME)) {
                return true;
            }
        }

        return false;
    }
}
