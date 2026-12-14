<?php

declare(strict_types=1);

namespace WebsiteManager\FileManager;

use RuntimeException;
use WebsiteManager\Config\Configuration;

final class FileManagerConfigurationException extends RuntimeException
{
}

/** Racines éditables et limites du gestionnaire de fichiers. */
final class RootCollection
{
    /** @var array<string, Root> */
    private array $roots = [];

    /** @var list<string> */
    private array $excludedNames;

    /**
     * @param list<Root> $roots
     * @param list<string> $excludedNames
     */
    private function __construct(
        array $roots,
        array $excludedNames,
        public readonly int $pageSize,
        public readonly int $maxPreviewBytes,
        public readonly int $maxEditBytes,
    ) {
        foreach ($roots as $root) {
            $this->roots[$root->id] = $root;
        }
        $this->excludedNames = $excludedNames;
    }

    public static function fromConfiguration(Configuration $config): self
    {
        $section = $config->all()['file_manager'] ?? [];
        if (!is_array($section)) {
            throw new FileManagerConfigurationException('file_manager doit être un tableau.');
        }
        $rawRoots = $section['roots'] ?? [];
        if (!is_array($rawRoots) || !array_is_list($rawRoots)) {
            throw new FileManagerConfigurationException('file_manager.roots doit être une liste.');
        }

        $pageSize = self::integer($section['list_page_size'] ?? 1000, 10, 1000, 'list_page_size');
        $maxPreview = self::integer($section['max_preview_bytes'] ?? 1048576, 1024, 10485760, 'max_preview_bytes');
        $maxEdit = self::integer($section['max_edit_bytes'] ?? 2097152, 1024, 10485760, 'max_edit_bytes');

        $excluded = $section['excluded_names'] ?? ['.git', '.svn', '.hg', 'node_modules'];
        if (!is_array($excluded) || !array_is_list($excluded)) {
            throw new FileManagerConfigurationException('file_manager.excluded_names doit être une liste.');
        }
        $excludedNames = [];
        foreach ($excluded as $name) {
            if (!is_string($name) || $name === '' || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")) {
                throw new FileManagerConfigurationException('file_manager.excluded_names contient un nom invalide.');
            }
            $excludedNames[] = $name;
        }

        $allowSensitive = $section['allow_sensitive_roots'] ?? false;
        if (!is_bool($allowSensitive)) {
            throw new FileManagerConfigurationException('file_manager.allow_sensitive_roots doit être un booléen.');
        }
        $roots = [];
        $projectRoot = rtrim($config->root(), DIRECTORY_SEPARATOR);
        $sensitive = [
            $projectRoot . '/app',
            $projectRoot . '/bin',
            $projectRoot . '/config',
            $projectRoot . '/public',
            $projectRoot . '/resources',
            $projectRoot . '/var',
            $projectRoot . '/vendor',
            $projectRoot . '/.git',
        ];

        foreach ($rawRoots as $index => $raw) {
            if (!is_array($raw) || array_is_list($raw)) {
                throw new FileManagerConfigurationException('Une racine doit être un objet à l\'index ' . $index . '.');
            }
            $id = $raw['id'] ?? null;
            $label = $raw['label'] ?? null;
            $path = $raw['path'] ?? null;
            $readOnly = $raw['read_only'] ?? false;
            if (!is_string($id) || preg_match('/\A[a-z0-9][a-z0-9_-]{0,39}\z/', $id) !== 1) {
                throw new FileManagerConfigurationException('Identifiant de racine invalide.');
            }
            if (!is_string($label) || trim($label) === '' || mb_strlen($label) > 80) {
                throw new FileManagerConfigurationException('Libellé de racine invalide pour ' . $id . '.');
            }
            if (!is_string($path) || $path === '' || $path[0] !== DIRECTORY_SEPARATOR || str_contains($path, "\0")) {
                throw new FileManagerConfigurationException('Chemin absolu requis pour la racine ' . $id . '.');
            }
            if (!is_bool($readOnly)) {
                throw new FileManagerConfigurationException('read_only doit être un booléen pour ' . $id . '.');
            }
            if (is_link($path)) {
                throw new FileManagerConfigurationException('Le chemin de la racine est un lien symbolique : ' . $id . '.');
            }
            $real = realpath($path);
            if ($real === false || !is_dir($real) || !is_readable($real)) {
                throw new FileManagerConfigurationException('La racine est introuvable ou illisible : ' . $id . '.');
            }
            if (rtrim($real, DIRECTORY_SEPARATOR) !== rtrim($path, DIRECTORY_SEPARATOR)) {
                throw new FileManagerConfigurationException('Le chemin de la racine contient un lien ou n\'est pas canonique : ' . $id . '.');
            }
            $real = rtrim($real, DIRECTORY_SEPARATOR);

            $hiddenForRoot = [];
            if (!$allowSensitive) {
                if ($real === $projectRoot) {
                    throw new FileManagerConfigurationException('Une racine ne peut pas être exactement le projet (file_manager.allow_sensitive_roots=true pour l’autoriser explicitement) : ' . $id . '.');
                }
                if (str_starts_with($real . DIRECTORY_SEPARATOR, $projectRoot . DIRECTORY_SEPARATOR)) {
                    throw new FileManagerConfigurationException('Une racine ne peut pas pointer vers le code ou les secrets du projet (file_manager.allow_sensitive_roots=true pour l’autoriser explicitement) : ' . $id . '.');
                }
                if (str_starts_with($projectRoot . DIRECTORY_SEPARATOR, $real . DIRECTORY_SEPARATOR)) {
                    // Racine parente : le projet reste visible dans l’arborescence
                    // des dossiers mais son sous-arbre est masqué et inaccessible.
                    $hiddenForRoot[] = $projectRoot;
                }
                foreach ($sensitive as $forbidden) {
                    if ($real === $forbidden || str_starts_with($real . DIRECTORY_SEPARATOR, $forbidden . DIRECTORY_SEPARATOR)) {
                        throw new FileManagerConfigurationException('Une racine ne peut pas pointer vers le code ou les secrets du projet (file_manager.allow_sensitive_roots=true pour l’autoriser explicitement) : ' . $id . '.');
                    }
                }
            }
            foreach ($roots as $existing) {
                if ($real === $existing->path
                    || str_starts_with($real . DIRECTORY_SEPARATOR, $existing->path . DIRECTORY_SEPARATOR)
                    || str_starts_with($existing->path . DIRECTORY_SEPARATOR, $real . DIRECTORY_SEPARATOR)) {
                    throw new FileManagerConfigurationException('Les racines ne doivent pas se chevaucher : ' . $id . ' et ' . $existing->id . '.');
                }
            }

            $roots[] = new Root($id, trim($label), $real, $readOnly, $hiddenForRoot);
        }

        return new self($roots, $excludedNames, $pageSize, $maxPreview, $maxEdit);
    }

    /** @return list<Root> */
    public function all(): array
    {
        return array_values($this->roots);
    }

    public function get(string $id): Root
    {
        if (!isset($this->roots[$id])) {
            throw new FileManagerConfigurationException('Racine inconnue.');
        }
        return $this->roots[$id];
    }

    /** @return list<string> */
    public function excludedNames(): array
    {
        return $this->excludedNames;
    }

    private static function integer(mixed $value, int $min, int $max, string $name): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new FileManagerConfigurationException('file_manager.' . $name . ' est invalide.');
        }
        return $value;
    }
}
