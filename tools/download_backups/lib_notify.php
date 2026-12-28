<?php

declare(strict_types=1);

/** @param array<string, mixed> $config */
function wm_notify_is_configured(array $config): bool
{
    $notifications = is_array($config['notifications'] ?? null) ? $config['notifications'] : [];
    foreach (['telegram', 'discord', 'slack'] as $name) {
        $channel = is_array($notifications[$name] ?? null) ? $notifications[$name] : [];
        if (wm_notify_channel_ready($name, $channel)) {
            return true;
        }
    }
    return false;
}

/** @param array<string, mixed> $channel */
function wm_notify_channel_ready(string $name, array $channel): bool
{
    if (!(bool) ($channel['enabled'] ?? false)) {
        return false;
    }
    return match ($name) {
        'telegram' => is_string($channel['bot_token'] ?? null) && $channel['bot_token'] !== ''
            && is_string($channel['chat_id'] ?? null) && $channel['chat_id'] !== '',
        'discord', 'slack' => is_string($channel['webhook_url'] ?? null)
            && str_starts_with($channel['webhook_url'], 'https://'),
        default => false,
    };
}

/**
 * @param array<string, mixed> $channel
 * @return array{token:string, chat_id:string}
 */
function wm_notify_telegram_target(array $channel, bool $failure): array
{
    $token = is_string($channel['bot_token'] ?? null) ? $channel['bot_token'] : '';
    $chatId = is_string($channel['chat_id'] ?? null) ? $channel['chat_id'] : '';
    if ($failure) {
        $errorToken = $channel['error_bot_token'] ?? null;
        if (is_string($errorToken) && $errorToken !== '') {
            $token = $errorToken;
        }
        $errorChat = $channel['error_chat_id'] ?? null;
        if (is_string($errorChat) && $errorChat !== '') {
            $chatId = $errorChat;
        }
    }
    return ['token' => $token, 'chat_id' => $chatId];
}

/**
 * @param array<string, mixed> $config
 * @return list<array{channel:string, ok:bool, error:?string}>
 */
function wm_notify_send(array $config, bool $failure, string $message): array
{
    $notifications = is_array($config['notifications'] ?? null) ? $config['notifications'] : [];
    $results = [];
    foreach (['telegram', 'discord', 'slack'] as $name) {
        $channel = is_array($notifications[$name] ?? null) ? $notifications[$name] : [];
        if (!wm_notify_channel_ready($name, $channel)) {
            continue;
        }
        $timeout = max(1, min(15, (int) ($channel['timeout'] ?? 5)));
        if ($name === 'telegram') {
            $target = wm_notify_telegram_target($channel, $failure);
            $url = 'https://api.telegram.org/bot' . $target['token'] . '/sendMessage';
            $payload = [
                'chat_id' => $target['chat_id'],
                'text' => mb_substr($message, 0, 4096),
                'disable_web_page_preview' => true,
            ];
            [$ok, $error] = wm_notify_post_json($url, $payload, $timeout);
        } else {
            $url = $failure && is_string($channel['error_webhook_url'] ?? null)
                && $channel['error_webhook_url'] !== ''
                ? $channel['error_webhook_url']
                : ($channel['webhook_url'] ?? '');
            if (!is_string($url) || !str_starts_with($url, 'https://')) {
                [$ok, $error] = [false, 'URL de webhook invalide.'];
            } else {
                $payload = $name === 'discord'
                    ? [
                        'content' => mb_substr($message, 0, 2000),
                        'username' => (string) ($channel['username'] ?? 'PHP Website Manager'),
                    ]
                    : ['text' => mb_substr($message, 0, 4000)];
                [$ok, $error] = wm_notify_post_json($url, $payload, $timeout);
            }
        }
        $results[] = ['channel' => $name, 'ok' => $ok, 'error' => $error];
    }
    return $results;
}

/**
 * @param array<string, mixed> $payload
 * @return array{0:bool, 1:?string}
 */
function wm_notify_post_json(string $url, array $payload, int $timeout): array
{
    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($encoded === false) {
        return [false, 'Message invalide.'];
    }
    $handle = curl_init($url);
    if ($handle === false) {
        return [false, 'Initialisation HTTP impossible.'];
    }
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => $timeout,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: PHP-Website-Manager'],
        CURLOPT_POSTFIELDS => $encoded,
    ]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    if ($body === false) {
        return [false, 'Échec réseau.'];
    }
    if ($status < 200 || $status >= 300) {
        return [false, 'HTTP ' . $status . '.'];
    }
    $decoded = json_decode((string) $body, true);
    if (is_array($decoded) && ($decoded['ok'] ?? true) === false) {
        return [false, 'Message refusé par le service.'];
    }
    return [true, null];
}

/** @param array<string, mixed> $config */
function wm_notify_dispatch(array $config, bool $failure, string $message): void
{
    try {
        $results = wm_notify_send($config, $failure, $message);
    } catch (Throwable $error) {
        fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Notification : ' . $error->getMessage() . "\n");
        return;
    }
    foreach ($results as $result) {
        if (!$result['ok']) {
            fwrite(
                STDERR,
                '[' . date('Y-m-d H:i:s') . '] Notification ' . $result['channel'] . ' : '
                . ($result['error'] ?? 'échec') . "\n",
            );
        }
    }
}

/**
 * @param array{downloaded:int, sidecars:int, up_to_date:int, skipped:int, removed:int} $summary
 */
function wm_notify_success_message(string $destination, array $summary): string
{
    return implode("\n", [
        'Téléchargement des sauvegardes terminé — ' . $destination,
        'Archives téléchargées : ' . (int) ($summary['downloaded'] ?? 0),
        'Métadonnées téléchargées : ' . (int) ($summary['sidecars'] ?? 0),
        'Archives à jour : ' . (int) ($summary['up_to_date'] ?? 0),
        'Archives ignorées (rétention locale) : ' . (int) ($summary['skipped'] ?? 0),
        'Archives supprimées localement : ' . (int) ($summary['removed'] ?? 0),
    ]);
}

function wm_notify_failure_message(string $destination, string $error): string
{
    $error = trim(str_replace(["\r", "\n"], ' ', $error));
    if ($error === '') {
        $error = 'Erreur inconnue.';
    }
    return 'Téléchargement des sauvegardes en échec — ' . $destination . "\n"
        . 'Erreur : ' . mb_substr($error, 0, 500);
}
