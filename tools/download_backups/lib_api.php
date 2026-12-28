<?php

declare(strict_types=1);

/** @param array{token:string, basic_auth:?string} $config
 *  @return list<string>
 */
function wm_api_headers(array $config): array
{
    $headers = ['Accept: application/json'];
    if ($config['basic_auth'] !== null) {
        // Authorization est alors réservé à HTTP Basic ; le jeton passe par
        // un en-tête dédié.
        $headers[] = 'X-API-Token: ' . $config['token'];
    } else {
        $headers[] = 'Authorization: Bearer ' . $config['token'];
    }
    return $headers;
}

/**
 * @param array{token:string, basic_auth:?string} $config
 * @param mixed $handle
 */
function wm_api_configure_curl($handle, array $config): void
{
    curl_setopt_array($handle, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_LOW_SPEED_LIMIT => 1024,
        CURLOPT_LOW_SPEED_TIME => 120,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => wm_api_headers($config),
        CURLOPT_USERAGENT => 'php-website-manager-download-backups/1.0',
    ]);
    if ($config['basic_auth'] !== null) {
        curl_setopt($handle, CURLOPT_USERPWD, $config['basic_auth']);
        curl_setopt($handle, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
    }
}

function wm_api_url(array $config, string $action, ?string $archive = null): string
{
    $url = rtrim($config['base_url'], '/') . '/backups.php?action=' . rawurlencode($action);
    if ($archive !== null) {
        $url .= '&archive=' . rawurlencode($archive);
    }
    return $url;
}

function wm_api_error_message(string $body): string
{
    $decoded = json_decode($body, true);
    if (is_array($decoded) && is_array($decoded['error'] ?? null) && is_string($decoded['error']['message'] ?? null)) {
        return mb_substr(str_replace(["\r", "\n"], ' ', $decoded['error']['message']), 0, 200);
    }
    return 'réponse non JSON ou illisible';
}

/** @return list<array{
 *     name:string, size:int, mtime:?string, group:?string,
 *     sha256:?string, encrypted:?bool, has_sidecar:bool
 * }> */
function wm_api_list(array $config): array
{
    $handle = curl_init(wm_api_url($config, 'list'));
    if ($handle === false) {
        throw new RuntimeException('Initialisation cURL impossible.');
    }
    wm_api_configure_curl($handle, $config);
    curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($handle, CURLOPT_TIMEOUT, 30);
    $body = curl_exec($handle);
    $error = curl_error($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if ($body === false) {
        throw new RuntimeException('Liste des sauvegardes impossible : ' . $error);
    }
    if ($status !== 200) {
        throw new RuntimeException('Liste refusée (HTTP ' . $status . ') : ' . wm_api_error_message((string) $body));
    }
    try {
        $decoded = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('Réponse JSON invalide de l’API.');
    }
    if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true
        || !is_array($decoded['data'] ?? null)
        || !is_array($decoded['data']['archives'] ?? null)
        || !array_is_list($decoded['data']['archives'])) {
        throw new RuntimeException('Réponse de liste inattendue.');
    }

    $archives = [];
    foreach ($decoded['data']['archives'] as $entry) {
        if (!is_array($entry) || !is_string($entry['name'] ?? null)
            || !is_int($entry['size'] ?? null)
            || wm_archive_parts($entry['name']) === null
            || basename($entry['name']) !== $entry['name']) {
            throw new RuntimeException('Entrée d’archive invalide dans la réponse de l’API.');
        }
        $group = $entry['group'] ?? null;
        $sha256 = $entry['sha256'] ?? null;
        if (($group !== null && !is_string($group))
            || ($sha256 !== null && !is_string($sha256))) {
            throw new RuntimeException('Métadonnées d’archive invalides dans la réponse de l’API.');
        }
        $archives[] = [
            'name' => $entry['name'],
            'size' => $entry['size'],
            'mtime' => is_string($entry['mtime'] ?? null) ? $entry['mtime'] : null,
            'group' => $group,
            'sha256' => $sha256,
            'encrypted' => isset($entry['encrypted']) ? (bool) $entry['encrypted'] : null,
            'has_sidecar' => (bool) ($entry['has_sidecar'] ?? false),
        ];
    }
    return $archives;
}

function wm_api_download(array $config, string $action, string $archive, string $target): void
{
    $handle = @fopen($target, 'xb');
    if ($handle === false) {
        throw new RuntimeException('Impossible de créer le fichier temporaire : ' . $target);
    }
    @chmod($target, 0600);
    $curl = curl_init(wm_api_url($config, $action, $archive));
    if ($curl === false) {
        fclose($handle);
        @unlink($target);
        throw new RuntimeException('Initialisation cURL impossible.');
    }
    wm_api_configure_curl($curl, $config);
    curl_setopt($curl, CURLOPT_FILE, $handle);
    curl_setopt($curl, CURLOPT_TIMEOUT, 0);
    $ok = curl_exec($curl);
    $error = curl_error($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    fclose($handle);

    if ($ok === false) {
        @unlink($target);
        throw new RuntimeException('Téléchargement impossible : ' . $error);
    }
    if ($status !== 200) {
        $body = is_file($target) ? (string) file_get_contents($target, false, null, 0, 4096) : '';
        @unlink($target);
        throw new RuntimeException('Téléchargement refusé (HTTP ' . $status . ') : ' . wm_api_error_message($body));
    }
}
