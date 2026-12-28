<?php

declare(strict_types=1);

function wm_store_ensure_directory(string $directory): void
{
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Impossible de créer le dossier de destination : ' . $directory);
    }
    if (!is_writable($directory)) {
        throw new RuntimeException('Le dossier de destination n’est pas inscriptible : ' . $directory);
    }
}

/** @return array<string, mixed>|null */
function wm_store_read_sidecar(string $path): ?array
{
    if (is_link($path) || !is_file($path)) {
        return null;
    }
    $contents = @file_get_contents($path);
    if (!is_string($contents)) {
        return null;
    }
    try {
        $meta = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }
    return is_array($meta) && !array_is_list($meta) ? $meta : null;
}

/** @param array<string, mixed> $meta */
function wm_store_sidecar_valid(array $meta): bool
{
    return ($meta['format'] ?? null) === 'wm-backup-meta'
        && is_string($meta['archive'] ?? null)
        && is_string($meta['group'] ?? null)
        && is_string($meta['sha256'] ?? null)
        && preg_match('/\A[a-f0-9]{64}\z/i', $meta['sha256']) === 1;
}

/** @param array{name:string, group:?string, sha256:?string, has_sidecar:bool} $archive */
function wm_store_sidecar_matches(array $archive, string $destination): bool
{
    if (!$archive['has_sidecar']) {
        return true;
    }
    $meta = wm_store_read_sidecar($destination . DIRECTORY_SEPARATOR . $archive['name'] . '.meta.json');
    if ($meta === null || !wm_store_sidecar_valid($meta)) {
        return false;
    }
    if ($meta['archive'] !== $archive['name']) {
        return false;
    }
    if ($archive['group'] !== null && $meta['group'] !== $archive['group']) {
        return false;
    }
    return $archive['sha256'] === null
        || hash_equals(strtolower($archive['sha256']), strtolower((string) $meta['sha256']));
}

/** @param array{name:string, size:int, group:?string, sha256:?string, has_sidecar:bool} $archive */
function wm_store_archive_matches(array $archive, string $destination): bool
{
    $path = $destination . DIRECTORY_SEPARATOR . $archive['name'];
    if (is_link($path) || !is_file($path)) {
        return false;
    }
    if ((int) filesize($path) !== $archive['size']) {
        return false;
    }
    return wm_store_sidecar_matches($archive, $destination);
}

function wm_store_temp_path(string $target): string
{
    return $target . '.part.' . getmypid() . '.' . bin2hex(random_bytes(4));
}

/**
 * Supprime les fichiers temporaires laissés par une exécution interrompue.
 *
 * @return list<string> Noms des fichiers supprimés.
 */
function wm_store_cleanup_temporary(string $directory): array
{
    if (!is_dir($directory)) {
        return [];
    }
    $removed = [];
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*.part.*') ?: [] as $path) {
        if (is_link($path) || !is_file($path)) {
            continue;
        }
        $name = basename($path);
        if (preg_match(
            '/\A[a-z0-9_-]+_\d{4}-\d{2}-\d{2}__\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4})?\.zip(?:\.meta\.json)?\.part\.\d+\.[0-9a-f]{8}\z/',
            $name,
        ) !== 1) {
            continue;
        }
        if (@unlink($path)) {
            $removed[] = $name;
        }
    }
    return $removed;
}

/** @param array{name:string, group:?string, sha256:?string} $archive */
function wm_store_check_sidecar_file(string $path, array $archive): void
{
    $meta = wm_store_read_sidecar($path);
    if ($meta === null || !wm_store_sidecar_valid($meta)) {
        throw new RuntimeException('Sidecar invalide reçu pour ' . $archive['name'] . '.');
    }
    if ($meta['archive'] !== $archive['name']) {
        throw new RuntimeException('Sidecar reçu pour une autre archive.');
    }
    if ($archive['group'] !== null && $meta['group'] !== $archive['group']) {
        throw new RuntimeException('Groupe du sidecar inattendu pour ' . $archive['name'] . '.');
    }
    if ($archive['sha256'] !== null
        && !hash_equals(strtolower($archive['sha256']), strtolower((string) $meta['sha256']))) {
        throw new RuntimeException('Empreinte du sidecar différente pour ' . $archive['name'] . '.');
    }
}

/**
 * @param array{name:string, size:int, group:?string, sha256:?string, has_sidecar:bool} $archive
 * @param array{destination:string} $config
 */
function wm_store_sync_sidecar(array $archive, array $config, bool $dryRun): bool
{
    if (!$archive['has_sidecar']) {
        return false;
    }
    if (wm_store_sidecar_matches($archive, $config['destination'])) {
        return false;
    }
    if ($dryRun) {
        return true;
    }
    $target = $config['destination'] . DIRECTORY_SEPARATOR . $archive['name'] . '.meta.json';
    $temp = wm_store_temp_path($target);
    try {
        wm_api_download($config, 'sidecar', $archive['name'], $temp);
        wm_store_check_sidecar_file($temp, $archive);
        if (!@rename($temp, $target)) {
            throw new RuntimeException('Impossible d’enregistrer le sidecar ' . $archive['name'] . '.');
        }
    } finally {
        if (is_file($temp)) {
            @unlink($temp);
        }
    }
    return true;
}

/**
 * @param array{name:string, size:int, group:?string, sha256:?string, has_sidecar:bool} $archive
 * @param array{destination:string} $config
 */
function wm_store_sync_archive(array $archive, array $config, bool $dryRun): bool
{
    if (wm_store_archive_matches($archive, $config['destination'])) {
        return false;
    }
    if ($dryRun) {
        return true;
    }
    $target = $config['destination'] . DIRECTORY_SEPARATOR . $archive['name'];
    $temp = wm_store_temp_path($target);
    try {
        wm_api_download($config, 'download', $archive['name'], $temp);
        $size = filesize($temp);
        if ($size === false || $size !== $archive['size']) {
            throw new RuntimeException('Taille reçue incorrecte pour ' . $archive['name'] . '.');
        }
        if ($archive['sha256'] !== null) {
            $hash = hash_file('sha256', $temp);
            if ($hash === false || !hash_equals(strtolower($archive['sha256']), $hash)) {
                throw new RuntimeException('Empreinte SHA-256 incorrecte pour ' . $archive['name'] . '.');
            }
        }
        if (!@rename($temp, $target)) {
            throw new RuntimeException('Impossible d’enregistrer ' . $archive['name'] . '.');
        }
    } finally {
        if (is_file($temp)) {
            @unlink($temp);
        }
    }
    return true;
}

/**
 * @param array{name:string, size:int, group:?string, sha256:?string, has_sidecar:bool} $archive
 * @param array{destination:string} $config
 * @return array{archive:bool, sidecar:bool}
 */
function wm_store_sync_one(array $archive, array $config, bool $dryRun): array
{
    return [
        'sidecar' => wm_store_sync_sidecar($archive, $config, $dryRun),
        'archive' => wm_store_sync_archive($archive, $config, $dryRun),
    ];
}

/** @return array<string, list<string>> Noms d'archives locales par groupe. */
function wm_store_local_names(string $directory): array
{
    if (!is_dir($directory)) {
        return [];
    }
    $groups = [];
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*.zip') ?: [] as $path) {
        if (is_link($path) || !is_file($path)) {
            continue;
        }
        $name = basename($path);
        $parts = wm_archive_parts($name);
        if ($parts === null) {
            continue;
        }
        $groups[$parts['group']][] = $name;
    }
    return $groups;
}

/**
 * Supprime les archives les plus anciennes par groupe, sans jamais toucher
 * aux archives plus jeunes que min_age_days.
 *
 * @param array{
 *     destination:string, groups:list<string>, min_age_days:int
 * } $config
 * @param array<string, array<string, true>> $retained Archives à conserver,
 *     par groupe (clé = nom d'archive).
 * @return list<string> Noms supprimés (ou qui seraient supprimés en simulation).
 */
function wm_store_prune(array $config, bool $dryRun, array $retained): array
{
    $directory = $config['destination'];
    $removed = [];
    $now = time();
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*.zip') ?: [] as $path) {
        if (is_link($path) || !is_file($path)) {
            continue;
        }
        $name = basename($path);
        $parts = wm_archive_parts($name);
        if ($parts === null || !wm_groups_allowed($config['groups'], $parts['group'])) {
            continue;
        }
        if (isset($retained[$parts['group']][$name])) {
            continue;
        }
        $meta = wm_store_read_sidecar($path . '.meta.json');
        if ($meta === null || !wm_store_sidecar_valid($meta)) {
            continue;
        }
        if ($meta['archive'] !== $name || $meta['group'] !== $parts['group']) {
            continue;
        }
        $created = isset($meta['created_at']) && is_string($meta['created_at'])
            ? strtotime($meta['created_at']) : false;
        if ($created === false) {
            continue;
        }
        if ($config['min_age_days'] > 0 && $now - $created < $config['min_age_days'] * 86400) {
            continue;
        }
        if (!$dryRun) {
            if (!@unlink($path)) {
                throw new RuntimeException('Suppression impossible : ' . $name);
            }
            $sidecar = $path . '.meta.json';
            if (is_file($sidecar) && !is_link($sidecar) && !@unlink($sidecar)) {
                throw new RuntimeException('Suppression impossible du sidecar de ' . $name);
            }
        }
        $removed[] = $name;
    }
    return $removed;
}
