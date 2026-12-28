<?php

declare(strict_types=1);

/**
 * Fonctions communes au client de téléchargement des sauvegardes.
 * PHP 8.3+ requis.
 */

/** @return array{
 *     base_url:string, token:string, destination:string, groups:list<string>,
 *     keep:int, min_age_days:int, basic_auth:?string,
 *     notifications: array{
 *         telegram: array{enabled:bool, bot_token:string, chat_id:string, error_bot_token:string, error_chat_id:string, timeout:int},
 *         discord: array{enabled:bool, webhook_url:string, error_webhook_url:string, username:string, timeout:int},
 *         slack: array{enabled:bool, webhook_url:string, error_webhook_url:string, timeout:int}
 *     }
 * } */
function wm_conf_load(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException(
            'Configuration introuvable : ' . $path . '. Copiez conf.example.php vers conf.php.',
        );
    }
    /** @var mixed $raw */
    $raw = require $path;
    if (!is_array($raw) || array_is_list($raw)) {
        throw new RuntimeException('conf.php doit retourner un tableau associatif.');
    }

    $baseUrl = $raw['base_url'] ?? null;
    if (!is_string($baseUrl) || trim($baseUrl) === '') {
        throw new RuntimeException('base_url est obligatoire.');
    }
    $baseUrl = rtrim(trim($baseUrl), '/');
    $parts = parse_url($baseUrl);
    if ($parts === false || !isset($parts['scheme'], $parts['host'])
        || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
        || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) {
        throw new RuntimeException('base_url doit être une URL http(s) sans identifiants ni paramètres.');
    }

    $token = $raw['token'] ?? '';
    if (!is_string($token) || trim($token) === '' || str_contains(strtolower($token), 'remplacer')) {
        throw new RuntimeException('token est obligatoire et ne doit pas être la valeur d’exemple.');
    }
    $token = trim($token);
    if (preg_match('/\A[\x21-\x7E]{16,512}\z/', $token) !== 1) {
        throw new RuntimeException('Le jeton contient des caractères invalides ou est trop court.');
    }

    $destination = $raw['destination'] ?? (__DIR__ . '/backups');
    if (!is_string($destination) || trim($destination) === '') {
        throw new RuntimeException('destination est obligatoire.');
    }
    $destination = trim($destination);
    if (wm_is_relative_path($destination)) {
        $destination = dirname($path) . DIRECTORY_SEPARATOR . $destination;
    }
    $destination = rtrim($destination, DIRECTORY_SEPARATOR);
    if ($destination === '') {
        throw new RuntimeException('destination est invalide.');
    }

    $groups = $raw['groups'] ?? ['*'];
    if (!is_array($groups) || !array_is_list($groups) || $groups === []) {
        throw new RuntimeException('groups doit être une liste non vide.');
    }
    $normalizedGroups = [];
    foreach ($groups as $group) {
        if (!is_string($group)
            || ($group !== '*' && preg_match('/\A[a-z0-9][a-z0-9_-]{0,39}\z/', $group) !== 1)) {
            throw new RuntimeException('Groupe invalide dans groups.');
        }
        if (!in_array($group, $normalizedGroups, true)) {
            $normalizedGroups[] = $group;
        }
    }
    if (in_array('*', $normalizedGroups, true) && count($normalizedGroups) !== 1) {
        throw new RuntimeException('groups ne doit pas mélanger * avec des groupes précis.');
    }

    $keep = $raw['keep'] ?? 0;
    if (!is_int($keep) || $keep < 0) {
        throw new RuntimeException('keep doit être un entier supérieur ou égal à 0.');
    }
    $minAgeDays = $raw['min_age_days'] ?? 7;
    if (!is_int($minAgeDays) || $minAgeDays < 0) {
        throw new RuntimeException('min_age_days doit être un entier supérieur ou égal à 0.');
    }

    $basicAuth = $raw['basic_auth'] ?? null;
    if ($basicAuth !== null && (!is_string($basicAuth) || !str_contains($basicAuth, ':'))) {
        throw new RuntimeException('basic_auth doit valoir null ou "utilisateur:mot_de_passe".');
    }
    $notifications = wm_conf_notifications($raw['notifications'] ?? null);

    return [
        'base_url' => $baseUrl,
        'token' => $token,
        'destination' => $destination,
        'groups' => $normalizedGroups,
        'keep' => $keep,
        'min_age_days' => $minAgeDays,
        'basic_auth' => $basicAuth,
        'notifications' => $notifications,
    ];
}

/**
 * @return array{
 *     telegram: array{enabled:bool, bot_token:string, chat_id:string, error_bot_token:string, error_chat_id:string, timeout:int},
 *     discord: array{enabled:bool, webhook_url:string, error_webhook_url:string, username:string, timeout:int},
 *     slack: array{enabled:bool, webhook_url:string, error_webhook_url:string, timeout:int}
 * }
 */
function wm_conf_notifications(mixed $raw): array
{
    $notifications = [
        'telegram' => [
            'enabled' => false,
            'bot_token' => '',
            'chat_id' => '',
            'error_bot_token' => '',
            'error_chat_id' => '',
            'timeout' => 5,
        ],
        'discord' => [
            'enabled' => false,
            'webhook_url' => '',
            'error_webhook_url' => '',
            'username' => 'PHP Website Manager',
            'timeout' => 5,
        ],
        'slack' => [
            'enabled' => false,
            'webhook_url' => '',
            'error_webhook_url' => '',
            'timeout' => 5,
        ],
    ];
    if ($raw === null) {
        return $notifications;
    }
    if (!is_array($raw) || array_is_list($raw)) {
        throw new RuntimeException('notifications doit être un tableau associatif.');
    }
    foreach (['telegram', 'discord', 'slack'] as $name) {
        if (!array_key_exists($name, $raw)) {
            continue;
        }
        $channel = $raw[$name];
        if (!is_array($channel) || array_is_list($channel)) {
            throw new RuntimeException('notifications.' . $name . ' doit être un tableau associatif.');
        }
        $enabled = $channel['enabled'] ?? false;
        if (!is_bool($enabled)) {
            throw new RuntimeException('notifications.' . $name . '.enabled doit être un booléen.');
        }
        $timeout = $channel['timeout'] ?? 5;
        if (!is_int($timeout) || $timeout < 1 || $timeout > 15) {
            throw new RuntimeException('notifications.' . $name . '.timeout doit être un entier entre 1 et 15.');
        }
        $text = static function (string $key, string $default = '') use ($channel, $name): string {
            $value = $channel[$key] ?? $default;
            if ($value === null) {
                return $default;
            }
            if (!is_string($value)) {
                throw new RuntimeException('notifications.' . $name . '.' . $key . ' doit être une chaîne.');
            }
            return trim($value);
        };
        if ($name === 'telegram') {
            $botToken = $text('bot_token');
            $chatId = $text('chat_id');
            if ($enabled && ($botToken === '' || $chatId === '')) {
                throw new RuntimeException('notifications.telegram.enabled exige bot_token et chat_id.');
            }
            $notifications['telegram'] = [
                'enabled' => $enabled,
                'bot_token' => $botToken,
                'chat_id' => $chatId,
                'error_bot_token' => $text('error_bot_token'),
                'error_chat_id' => $text('error_chat_id'),
                'timeout' => $timeout,
            ];
        } elseif ($name === 'discord') {
            $webhook = $text('webhook_url');
            $errorWebhook = $text('error_webhook_url');
            if ($enabled && $webhook === '') {
                throw new RuntimeException('notifications.discord.enabled exige webhook_url.');
            }
            if ($webhook !== '' && !str_starts_with($webhook, 'https://')) {
                throw new RuntimeException('notifications.discord.webhook_url doit être une URL https.');
            }
            if ($errorWebhook !== '' && !str_starts_with($errorWebhook, 'https://')) {
                throw new RuntimeException('notifications.discord.error_webhook_url doit être une URL https.');
            }
            $username = $text('username', 'PHP Website Manager');
            $notifications['discord'] = [
                'enabled' => $enabled,
                'webhook_url' => $webhook,
                'error_webhook_url' => $errorWebhook,
                'username' => $username === '' ? 'PHP Website Manager' : $username,
                'timeout' => $timeout,
            ];
        } else {
            $webhook = $text('webhook_url');
            $errorWebhook = $text('error_webhook_url');
            if ($enabled && $webhook === '') {
                throw new RuntimeException('notifications.slack.enabled exige webhook_url.');
            }
            if ($webhook !== '' && !str_starts_with($webhook, 'https://')) {
                throw new RuntimeException('notifications.slack.webhook_url doit être une URL https.');
            }
            if ($errorWebhook !== '' && !str_starts_with($errorWebhook, 'https://')) {
                throw new RuntimeException('notifications.slack.error_webhook_url doit être une URL https.');
            }
            $notifications['slack'] = [
                'enabled' => $enabled,
                'webhook_url' => $webhook,
                'error_webhook_url' => $errorWebhook,
                'timeout' => $timeout,
            ];
        }
    }
    return $notifications;
}

function wm_is_relative_path(string $path): bool
{
    return preg_match('#^(?:[A-Za-z]:[\\\\/]|/|\\\\\\\\)#', $path) !== 1;
}

/** @param list<string> $groups */
function wm_groups_allowed(array $groups, ?string $group): bool
{
    if (in_array('*', $groups, true)) {
        return true;
    }
    return $group !== null && in_array($group, $groups, true);
}

/** @return array{group:string, date:string, time:string}|null */
function wm_archive_parts(string $name): ?array
{
    if (preg_match(
        '/\A(?<group>[a-z0-9][a-z0-9_-]{0,39})_(?<date>\d{4}-\d{2}-\d{2})__(?<time>\d{2}-\d{2}-\d{2})(?:-[0-9a-f]{4})?\.zip\z/',
        $name,
        $matches,
    ) !== 1) {
        return null;
    }
    return [
        'group' => $matches['group'],
        'date' => $matches['date'],
        'time' => $matches['time'],
    ];
}

function wm_format_bytes(int $bytes): string
{
    $units = ['o', 'Ko', 'Mo', 'Go', 'To'];
    $value = (float) $bytes;
    $index = 0;
    while ($value >= 1024 && $index < count($units) - 1) {
        $value /= 1024;
        ++$index;
    }
    return number_format($value, $index === 0 ? 0 : 1, ',', ' ') . ' ' . $units[$index];
}

function wm_log(string $message): void
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n";
}
