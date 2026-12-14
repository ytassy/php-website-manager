<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/** Notifications Telegram, Discord et Slack, sans impact sur le statut de sauvegarde. */
final class NotificationService
{
    public function __construct(private readonly BackupConfiguration $config)
    {
    }

    /** @param array<string, mixed> $group
     *  @param array<string, mixed> $job
     *  @return list<array{channel:string,ok:bool,error:?string}>
     */
    public function sendForJob(array $group, array $job, string $event): array
    {
        $flags = $this->config->notificationsForGroup((string) ($job['group'] ?? ''));
        $channels = $this->config->notificationChannels();
        $message = $this->message($group, $job, $event);
        $results = [];
        foreach (['telegram', 'discord', 'slack'] as $name) {
            if (!($flags[$name] ?? false)) continue;
            $channel = $channels[$name] ?? [];
            if (!$this->channelReady($name, $channel)) continue;
            $results[] = $this->send($name, $channel, $message, $event === 'failed');
        }
        return $results;
    }

    /** @return array{ok:bool,error:?string} */
    public function test(string $name, bool $failure = false): array
    {
        $channels = $this->config->notificationChannels();
        $channel = $channels[$name] ?? null;
        if (!is_array($channel) || !$this->channelReady($name, $channel)) {
            return ['ok' => false, 'error' => 'Canal non configuré.'];
        }
        $text = $failure
            ? "Test de notification d'échec — PHP Website Manager\nSi vous recevez ce message, le canal d'erreur fonctionne."
            : "Test de notification — PHP Website Manager\nSi vous recevez ce message, le canal fonctionne.";
        $result = $this->send($name, $channel, $text, $failure);
        return ['ok' => $result['ok'], 'error' => $result['error']];
    }

    /** @return array<string, array<string, mixed>> */
    public function channelsForUi(): array
    {
        $channels = $this->config->notificationChannels();
        $result = [];
        foreach (['telegram', 'discord', 'slack'] as $name) {
            $channel = $channels[$name] ?? [];
            $result[$name] = [
                'configured' => $this->channelReady($name, $channel),
                'enabled' => (bool) ($channel['enabled'] ?? false),
            ];
        }
        return $result;
    }

    /** @param array<string, mixed> $channel */
    private function channelReady(string $name, array $channel): bool
    {
        if (!(bool) ($channel['enabled'] ?? false)) return false;
        return match ($name) {
            'telegram' => is_string($channel['bot_token'] ?? null) && $channel['bot_token'] !== '' && is_string($channel['chat_id'] ?? null) && $channel['chat_id'] !== '',
            'discord' => is_string($channel['webhook_url'] ?? null) && str_starts_with($channel['webhook_url'], 'https://'),
            'slack' => is_string($channel['webhook_url'] ?? null) && str_starts_with($channel['webhook_url'], 'https://'),
            default => false,
        };
    }

    /**
     * Cible Telegram d'un envoi. Pour un échec, le bot et le chat dédiés aux
     * erreurs sont utilisés s'ils sont configurés, sinon repli sur le bot et le
     * chat standard.
     *
     * @internal
     * @param array<string, mixed> $channel
     * @return array{token:string,chat_id:string}
     */
    public static function telegramTarget(array $channel, bool $failure): array
    {
        $token = (string) ($channel['bot_token'] ?? '');
        $chatId = (string) ($channel['chat_id'] ?? '');
        if ($failure) {
            $errorToken = $channel['error_bot_token'] ?? null;
            if (is_string($errorToken) && $errorToken !== '') $token = $errorToken;
            $errorChat = $channel['error_chat_id'] ?? null;
            if (is_string($errorChat) && $errorChat !== '') $chatId = $errorChat;
        }
        return ['token' => $token, 'chat_id' => $chatId];
    }

    /** @param array<string, mixed> $channel
     *  @return array{channel:string,ok:bool,error:?string}
     */
    private function send(string $name, array $channel, string $text, bool $failure): array
    {
        $timeout = max(1, min(15, (int) ($channel['timeout'] ?? 5)));
        if ($name === 'telegram') {
            $target = self::telegramTarget($channel, $failure);
            $url = 'https://api.telegram.org/bot' . $target['token'] . '/sendMessage';
            $payload = ['chat_id' => $target['chat_id'], 'text' => mb_substr($text, 0, 4096), 'disable_web_page_preview' => true];
            [$ok, $error] = $this->postJson($url, $payload, $timeout);
            return ['channel' => $name, 'ok' => $ok, 'error' => $error];
        }
        $url = $failure && is_string($channel['error_webhook_url'] ?? null) && $channel['error_webhook_url'] !== ''
            ? $channel['error_webhook_url'] : ($channel['webhook_url'] ?? '');
        if (!is_string($url) || !str_starts_with($url, 'https://')) {
            return ['channel' => $name, 'ok' => false, 'error' => 'URL de webhook invalide.'];
        }
        $limit = $name === 'discord' ? 2000 : 4000;
        $payload = $name === 'discord'
            ? ['content' => mb_substr($text, 0, $limit), 'username' => (string) ($channel['username'] ?? 'PHP Website Manager')]
            : ['text' => mb_substr($text, 0, $limit)];
        [$ok, $error] = $this->postJson($url, $payload, $timeout);
        return ['channel' => $name, 'ok' => $ok, 'error' => $error];
    }

    /** @param array<string, mixed> $payload
     *  @return array{0:bool,1:?string}
     */
    private function postJson(string $url, array $payload, int $timeout): array
    {
        $curl = curl_init($url);
        if ($curl === false) return [false, 'Initialisation HTTP impossible.'];
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => $timeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: PHP-Website-Manager'],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
            $body = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($body === false) return [false, 'Échec réseau.'];
            if ($status < 200 || $status >= 300) return [false, 'HTTP ' . $status . '.'];
            return [true, null];
        } finally {
            curl_close($curl);
        }
    }

    /** @param array<string, mixed> $group
     *  @param array<string, mixed> $job
     */
    private function message(array $group, array $job, string $event): string
    {
        $label = (string) ($group['label'] ?? $job['group'] ?? 'Groupe');
        $lines = [];
        if ($event === 'failed') {
            $lines[] = 'Sauvegarde en échec — ' . $label;
            $lines[] = 'Tâche : ' . substr((string) ($job['id'] ?? ''), 0, 8);
            $lines[] = 'Étape : ' . (string) ($job['phase'] ?? 'inconnue');
            $lines[] = 'Erreur : ' . mb_substr((string) ($job['error'] ?? 'inconnue'), 0, 500);
            $lines[] = 'Archive locale : non publiée';
        } else {
            $archive = is_array($job['archive'] ?? null) ? $job['archive'] : [];
            $lines[] = ($event === 'partial' ? 'Sauvegarde partielle' : 'Sauvegarde terminée') . ' — ' . $label;
            $lines[] = 'Archive : ' . (string) ($archive['archive'] ?? '—') . ' (' . self::size((int) ($archive['size'] ?? 0)) . ')';
            $lines[] = 'Fichiers : ' . (int) ($archive['files'] ?? 0);
            if (is_array($job['s3'] ?? null)) {
                $s3 = $job['s3'];
                $lines[] = 'S3 : ' . (($s3['ok'] ?? false) ? 'envoyé (' . (string) ($s3['disk'] ?? '') . ')' : 'échec');
            }
            if (!empty($job['warnings']) && is_array($job['warnings'])) {
                $lines[] = 'Avertissements : ' . count($job['warnings']);
            }
        }
        return implode("\n", $lines);
    }

    private static function size(int $bytes): string
    {
        if ($bytes < 1024) return $bytes . ' o';
        if ($bytes < 1048576) return round($bytes / 1024, 1) . ' Ko';
        if ($bytes < 1073741824) return round($bytes / 1048576, 1) . ' Mo';
        return round($bytes / 1073741824, 1) . ' Go';
    }
}
