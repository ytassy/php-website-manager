<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/**
 * Modes Unix des dossiers portés par les attributs externes du ZIP.
 *
 * Les archives antérieures à ce mécanisme ne stockent pas ces modes : le
 * manifeste porte le drapeau `directory_modes` pour ne pas confondre un vrai
 * dossier 0777 avec la valeur par défaut de `ZipArchive::addEmptyDir()`.
 * Les bits setuid/setgid/sticky ne sont jamais restaurés (masque 0777).
 */
final class DirectoryModes
{
    /** Type Unix « dossier » dans les attributs externes. */
    private const DIRECTORY_TYPE = 040000;

    /** Bit MS-DOS « dossier », attendu en plus du mode Unix. */
    private const MSDOS_DIRECTORY = 0x10;

    /** Enregistre le mode d'une entrée de dossier déjà présente dans le ZIP. */
    public static function store(\ZipArchive $zip, string $entry, int $mode): void
    {
        $attributes = ((self::DIRECTORY_TYPE | ($mode & 0777)) << 16) | self::MSDOS_DIRECTORY;
        if (!$zip->setExternalAttributesName($entry, \ZipArchive::OPSYS_UNIX, $attributes)) {
            throw new BackupException('Mode du dossier non enregistré : ' . $entry . '.');
        }
    }

    /**
     * Lit les modes des dossiers d'une source.
     *
     * @return array<string, int> chemin relatif sans « / » final => mode
     */
    public static function collect(\ZipArchive $zip, string $prefix): array
    {
        $modes = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!is_string($name) || !str_starts_with($name, $prefix) || !str_ends_with($name, '/')) continue;
            $relative = substr($name, strlen($prefix));
            if ($relative === '') continue;
            $relative = str_replace('\\', '/', $relative);
            if (str_contains($relative, "\0") || str_starts_with($relative, '/') || str_contains('/' . $relative . '/', '/../')) {
                throw new BackupException('Chemin de dossier interdit dans l’archive.');
            }
            $relative = rtrim($relative, '/');
            if ($relative === '') continue;
            $opsys = 0;
            $attributes = 0;
            if (!$zip->getExternalAttributesIndex($i, $opsys, $attributes) || $opsys !== \ZipArchive::OPSYS_UNIX) continue;
            $mode = ($attributes >> 16) & 0777;
            // 0000 est traité comme « mode inconnu » pour ne pas rendre un
            // dossier restauré inaccessible.
            if ($mode === 0) continue;
            $modes[$relative] = $mode;
        }
        return $modes;
    }

    /**
     * Applique les modes, du dossier le plus profond au plus haut.
     *
     * @param array<string, int> $modes
     */
    public static function apply(string $base, array $modes): void
    {
        uksort($modes, static fn (string $a, string $b): int => substr_count($b, '/') <=> substr_count($a, '/'));
        foreach ($modes as $relative => $mode) {
            $target = $base;
            $parts = explode('/', $relative);
            foreach ($parts as $part) {
                if ($part === '' || $part === '.' || $part === '..') {
                    throw new BackupException('Chemin de dossier invalide.');
                }
                $target .= DIRECTORY_SEPARATOR . $part;
                if (is_link($target)) throw new BackupException('Dossier cible symbolique refusé.');
                if (!is_dir($target)) throw new BackupException('Dossier cible absent : ' . $relative . '.');
            }
            if (!@chmod($target, $mode & 0777)) {
                throw new BackupException('Permissions du dossier non appliquées : ' . $relative . '.');
            }
        }
    }
}
