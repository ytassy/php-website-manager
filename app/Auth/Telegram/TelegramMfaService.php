<?php

declare(strict_types=1);

namespace WebsiteManager\Auth\Telegram;

use RuntimeException;
use Throwable;
use WebsiteManager\Audit\AuditLogger;
use WebsiteManager\Auth\Account;
use WebsiteManager\Auth\AccountException;
use WebsiteManager\Auth\AccountRepository;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Logger;
use WebsiteManager\Support\Paths;

/**
 * Double authentification Telegram : envoi d'un code, validation par numéro,
 * appairage du chat et traitement des mises à jour (webhook ou interrogation).
 */
final class TelegramMfaService
{
    public function __construct(
        private readonly Configuration $config,
        private readonly TelegramTransport $api,
        private readonly TelegramChallengeStore $store,
        private readonly AccountRepository $accounts,
        private readonly AuditLogger $audit,
        private readonly Logger $logger,
    ) {
    }

    public function available(): bool
    {
        return $this->config->telegramMfaEnabled() && $this->config->telegramBotToken() !== '';
    }

    public function readyFor(Account $account): bool
    {
        return $this->available() && $account->telegramChatId !== null;
    }

    public function botUsername(): ?string
    {
        $configured = $this->config->telegramBotUsername();
        if ($configured !== '') {
            return $configured;
        }
        $cachePath = $this->config->dataDir() . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'telegram-bot.json';
        $tokenHash = hash('sha256', $this->config->telegramBotToken());
        $cached = $this->readCache($cachePath);
        if (is_array($cached)
            && ($cached['token_hash'] ?? '') === $tokenHash
            && (int) ($cached['expires_at'] ?? 0) > time()
            && is_string($cached['username'] ?? null)) {
            return $cached['username'];
        }
        $response = $this->api->call('getMe', []);
        $result = is_array($response['result']) ? $response['result'] : null;
        $username = is_string($result['username'] ?? null) ? $result['username'] : null;
        if ($username === null) {
            return null;
        }
        try {
            Paths::directory(dirname($cachePath));
            JsonFile::write($cachePath, [
                'schema' => 1,
                'token_hash' => $tokenHash,
                'username' => $username,
                'expires_at' => time() + 86400,
            ], 0600);
        } catch (Throwable) {
            // Le cache est une optimisation : son échec ne bloque pas l'appairage.
        }
        return $username;
    }

    /** @return array{code:string,url:?string,expires_at:int,expires_in:int} */
    public function createLink(Account $account): array
    {
        if (!$this->available()) {
            throw new RuntimeException('La double authentification Telegram n\'est pas configurée.');
        }
        if ($account->telegramChatId !== null) {
            throw new RuntimeException('Un chat Telegram est déjà associé. Dissociez-le d\'abord.');
        }
        $ttl = $this->config->telegramLinkTtlMinutes() * 60;
        $link = $this->store->createLink($account->id, $account->authVersion, $ttl);
        $username = $this->botUsername();
        $url = $username === null
            ? null
            : 'https://t.me/' . rawurlencode($username) . '?start=' . rawurlencode($link['code']);

        return [
            'code' => $link['code'],
            'url' => $url,
            'expires_at' => $link['expires_at'],
            'expires_in' => max(0, $link['expires_at'] - time()),
        ];
    }

    public function sendCode(Account $account, string $code, int $expiresAt, string $ip): void
    {
        $chatId = $this->chatId($account);
        $minutes = max(1, (int) ceil(($expiresAt - time()) / 60));
        $text = $this->config->appName() . " — code de connexion\n\n"
            . 'Votre code : ' . $code . "\n"
            . 'Il expire dans ' . $minutes . " minute(s).\n\n"
            . 'Date : ' . date('d/m/Y H:i') . "\n"
            . 'Adresse IP : ' . $ip . "\n\n"
            . "Si vous n'êtes pas à l'origine de cette demande, ignorez ce message.";
        $response = $this->api->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ], $this->config->telegramTimeout());
        if (!$response['ok']) {
            throw new RuntimeException('Envoi du code Telegram impossible.');
        }
    }

    /**
     * Envoie un défi de correspondance de numéro. Le numéro correct n'est
     * jamais affiché dans Telegram : l'utilisateur doit le lire sur l'écran de
     * connexion puis appuyer sur le bouton correspondant.
     *
     * @return array{id:string,number:string,expires_at:int,expires_in:int,message_id:?int}
     */
    public function startNumberChallenge(Account $account, string $sessionHash, string $ip): array
    {
        $chatId = $this->chatId($account);
        $ttl = $this->config->twoFactorTtlMinutes() * 60;
        $number = (string) random_int(10, 99);
        $choices = [$number];
        while (count($choices) < 5) {
            $candidate = (string) random_int(10, 99);
            if (!in_array($candidate, $choices, true)) {
                $choices[] = $candidate;
            }
        }
        shuffle($choices);
        $record = $this->store->createChallenge(
            $account->id,
            $chatId,
            $sessionHash,
            $ip,
            $ttl,
            $account->authVersion,
            hash_hmac('sha256', $number, $this->config->appKey()),
            $choices,
        );
        $id = (string) $record['id'];
        $minutes = max(1, (int) ceil($ttl / 60));
        $text = $this->config->appName() . " — validation de connexion\n\n"
            . 'Compte : ' . $account->displayName . ' (' . $account->id . ")\n"
            . 'Date : ' . date('d/m/Y H:i') . "\n"
            . 'Adresse IP : ' . $ip . "\n\n"
            . "Saisissez le numéro affiché sur l'écran de connexion de l'application.\n"
            . "⚠️ Ne validez que si vous êtes à l'origine de cette connexion.\n"
            . 'Cette demande expire dans ' . $minutes . ' minute(s).';
        $keyboard = [];
        foreach (array_chunk($choices, 3) as $rowChoices) {
            $row = [];
            foreach ($rowChoices as $choice) {
                $row[] = ['text' => $choice, 'callback_data' => 'n:' . $id . ':' . $choice];
            }
            $keyboard[] = $row;
        }
        $keyboard[] = [['text' => '❌ Ce n\'est pas moi', 'callback_data' => 'r:' . $id]];
        $response = $this->api->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
            'reply_markup' => ['inline_keyboard' => $keyboard],
        ], $this->config->telegramTimeout());
        if (!$response['ok']) {
            $this->store->mark($id, 'superseded');
            throw new RuntimeException('Envoi de la demande de validation Telegram impossible.');
        }
        $messageId = is_array($response['result']) && is_int($response['result']['message_id'] ?? null)
            ? $response['result']['message_id'] : null;
        $this->store->updateChallenge($id, [
            'message_id' => $messageId,
            'message_text' => $text,
        ]);

        return [
            'id' => $id,
            'number' => $number,
            'expires_at' => (int) $record['expires_at'],
            'expires_in' => max(0, (int) $record['expires_at'] - time()),
            'message_id' => $messageId,
        ];
    }

    public function cancelNumber(?string $challengeId, string $reason = 'superseded'): void
    {
        if ($challengeId === null) {
            return;
        }
        try {
            $record = $this->store->mark($challengeId, $reason);
        } catch (Throwable) {
            return;
        }
        $this->finalizeMessage($record, match ($reason) {
            'expired' => '⌛ Demande expirée.',
            'refused' => '❌ Connexion refusée.',
            default => '⌛ Demande remplacée par une nouvelle.',
        });
    }

    /** @return array<string, mixed>|null */
    public function status(?string $challengeId, string $sessionHash, string $userId): ?array
    {
        if ($challengeId === null) {
            return null;
        }
        $record = $this->store->challenge($challengeId);
        if ($record === null
            || !hash_equals((string) ($record['session_hash'] ?? ''), $sessionHash)
            || !hash_equals((string) ($record['user_id'] ?? ''), $userId)) {
            return null;
        }
        return $record;
    }

    public function consume(string $challengeId, string $sessionHash, string $userId): bool
    {
        return $this->store->consume($challengeId, $sessionHash, $userId);
    }

    /** Révoque les liens d'appairage en cours d'un compte. */
    public function revokeLinks(string $userId): void
    {
        $this->store->revokeLinks($userId);
    }

    public function sendTest(Account $account): void
    {
        $chatId = $this->chatId($account);
        $response = $this->api->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $this->config->appName() . " — test Telegram\n\n"
                . 'Si vous recevez ce message, la double authentification Telegram est opérationnelle pour le compte '
                . $account->id . '.',
            'disable_web_page_preview' => true,
        ], $this->config->telegramTimeout());
        if (!$response['ok']) {
            throw new RuntimeException('Envoi du message Telegram impossible.');
        }
    }

    /**
     * Récupère et traite les mises à jour Telegram. Sans webhook enregistré,
     * c'est ce chemin qui fait fonctionner les boutons et l'appairage.
     */
    public function pollUpdates(): void
    {
        if (!$this->available()) {
            return;
        }
        $delivery = $this->config->telegramDelivery();
        if ($delivery === 'webhook') {
            return;
        }
        if ($delivery === 'auto' && $this->store->isWebhookActive()) {
            return;
        }
        $lock = $this->store->tryPollLock();
        if ($lock === null) {
            return;
        }
        try {
            if (!$this->store->beginPoll()) {
                return;
            }
            $response = $this->api->call('getUpdates', [
                'offset' => $this->store->offset(),
                'timeout' => 0,
                'allowed_updates' => ['callback_query', 'message'],
            ], max(2, $this->config->telegramTimeout()));
            if (!$response['ok']) {
                if ($response['error_code'] === 409) {
                    // Un webhook est actif : inutile d'interroger Telegram à
                    // chaque relève pendant l'heure qui suit.
                    $this->store->markWebhookActive();
                }
                return;
            }
            $updates = is_array($response['result']) ? $response['result'] : [];
            $offset = $this->store->offset();
            foreach ($updates as $update) {
                if (!is_array($update)) {
                    continue;
                }
                try {
                    $this->handleUpdate($update);
                } catch (Throwable $error) {
                    $this->logger->error('Mise à jour Telegram ignorée.', ['error' => get_class($error)]);
                }
                $offset = max($offset, (int) ($update['update_id'] ?? 0) + 1);
            }
            if ($offset !== $this->store->offset()) {
                $this->store->setOffset($offset);
            }
        } finally {
            $this->store->releasePollLock($lock);
        }
    }

    /** @param array<string, mixed> $update */
    public function handleUpdate(array $update): void
    {
        if (is_array($update['callback_query'] ?? null)) {
            $this->handleCallback($update['callback_query']);
            return;
        }
        if (is_array($update['message'] ?? null)) {
            $this->handleMessage($update['message']);
        }
    }

    /** Signale qu'un webhook vient d'être reçu (désactive le repli polling). */
    public function noteWebhookActive(): void
    {
        $this->store->markWebhookActive();
    }

    public function webhookUrl(): string
    {
        return $this->config->telegramWebhookUrl();
    }

    public function webhookSecret(): string
    {
        return $this->config->telegramWebhookSecret();
    }

    /** @return array{ok:bool,result:mixed,error_code:int,description:string} */
    public function setWebhook(): array
    {
        $this->assertAvailable();
        if (!str_starts_with($this->config->appUrl(), 'https://')) {
            throw new RuntimeException('Un webhook Telegram exige une URL HTTPS.');
        }
        $response = $this->api->call('setWebhook', [
            'url' => $this->webhookUrl(),
            'secret_token' => $this->webhookSecret(),
            'allowed_updates' => ['callback_query', 'message'],
        ], $this->config->telegramTimeout());
        if ($response['ok']) {
            $this->store->markWebhookActive();
        }
        return $response;
    }

    /** @return array{ok:bool,result:mixed,error_code:int,description:string} */
    public function deleteWebhook(): array
    {
        $this->assertAvailable();
        $response = $this->api->call('deleteWebhook', ['drop_pending_updates' => false], $this->config->telegramTimeout());
        if ($response['ok']) {
            $this->store->clearWebhookActive();
        }
        return $response;
    }

    /** @return array{ok:bool,result:mixed,error_code:int,description:string} */
    public function webhookInfo(): array
    {
        $this->assertAvailable();
        return $this->api->call('getWebhookInfo', [], $this->config->telegramTimeout());
    }

    /** @return array{action:string,id:string,number?:string}|null */
    public static function parseCallbackData(string $data): ?array
    {
        if (preg_match('/\An:([a-f0-9]{32}):([0-9]{2})\z/', $data, $matches) === 1) {
            return ['action' => 'number', 'id' => $matches[1], 'number' => $matches[2]];
        }
        if (preg_match('/\Ar:([a-f0-9]{32})\z/', $data, $matches) === 1) {
            return ['action' => 'refuse', 'id' => $matches[1]];
        }
        return null;
    }

    private function chatId(Account $account): string
    {
        $chatId = $account->telegramChatId;
        if ($chatId === null) {
            throw new RuntimeException('Aucun chat Telegram associé à ce compte.');
        }
        return $chatId;
    }

    private function assertAvailable(): void
    {
        if (!$this->available()) {
            throw new RuntimeException('La double authentification Telegram n\'est pas configurée.');
        }
    }

    /** @param array<string, mixed> $callback */
    private function handleCallback(array $callback): void
    {
        $callbackId = is_string($callback['id'] ?? null) ? $callback['id'] : '';
        $data = is_string($callback['data'] ?? null) ? $callback['data'] : '';
        $message = is_array($callback['message'] ?? null) ? $callback['message'] : [];
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $chatId = isset($chat['id']) ? (string) $chat['id'] : '';
        $parsed = self::parseCallbackData($data);
        if ($parsed === null) {
            $this->answerCallback($callbackId, 'Action inconnue.');
            return;
        }
        $challengeId = $parsed['id'];
        $record = $this->store->challenge($challengeId);
        if ($record === null) {
            $this->answerCallback($callbackId, 'Demande introuvable ou expirée.');
            return;
        }
        if (!hash_equals((string) ($record['chat_id'] ?? ''), $chatId)) {
            $this->audit->record('auth.2fa', 'failure', (string) ($record['user_id'] ?? ''), [
                'reason' => 'telegram_chat',
            ]);
            $this->answerCallback($callbackId, 'Cette demande ne vous appartient pas.', true);
            return;
        }
        if (($record['status'] ?? '') !== 'pending') {
            $label = $this->decisionLabel((string) ($record['status'] ?? ''));
            $this->answerCallback($callbackId, $label);
            $this->finalizeMessage($record, $label);
            return;
        }
        $account = $this->accounts->find((string) ($record['user_id'] ?? ''));
        $expectedVersion = $record['auth_version'] ?? null;
        if ($account === null || !$account->active
            || !is_int($expectedVersion) || $expectedVersion !== $account->authVersion
            || $account->telegramChatId === null
            || !hash_equals($account->telegramChatId, (string) ($record['chat_id'] ?? ''))) {
            $expired = $this->store->mark($challengeId, 'expired');
            $this->answerCallback($callbackId, 'Demande expirée. Reconnectez-vous.', true);
            $this->finalizeMessage($expired, '⌛ Demande expirée.');
            $this->audit->record('auth.2fa', 'failure', (string) ($record['user_id'] ?? ''), [
                'channel' => 'telegram',
                'reason' => 'revoked',
            ]);
            return;
        }

        if ($parsed['action'] === 'refuse') {
            $decided = $this->store->decide($challengeId, 'refused');
            $this->answerCallback($callbackId, 'Connexion refusée.');
            $this->finalizeMessage($decided, '❌ Connexion refusée.');
            $this->audit->record('auth.2fa', 'refused', (string) ($record['user_id'] ?? ''), [
                'channel' => 'telegram',
            ]);
            return;
        }

        $number = $parsed['number'] ?? '';
        $chosenHash = $number === '' ? '' : hash_hmac('sha256', $number, $this->config->appKey());
        $result = $this->store->decideNumber($challengeId, $chosenHash);
        $decided = $result['record'];
        $status = (string) ($decided['status'] ?? '');
        if (!$result['decided']) {
            $label = $this->decisionLabel($status);
            $this->answerCallback($callbackId, $label);
            $this->finalizeMessage($decided, $label);
            return;
        }
        if ($status === 'approved') {
            $this->answerCallback($callbackId, '✅ Numéro correct. Connexion approuvée.');
            $this->finalizeMessage($decided, '✅ Numéro correct — connexion approuvée.');
            $this->audit->record('auth.2fa', 'approved', (string) ($record['user_id'] ?? ''), [
                'channel' => 'telegram',
            ]);
            return;
        }
        if ($status === 'expired') {
            $this->answerCallback($callbackId, 'Demande expirée.');
            $this->finalizeMessage($decided, '⌛ Demande expirée.');
            $this->audit->record('auth.2fa', 'failure', (string) ($record['user_id'] ?? ''), [
                'channel' => 'telegram',
                'reason' => 'expired',
            ]);
            return;
        }
        // Une seule réponse est autorisée : un numéro erroné refuse la demande.
        $this->answerCallback($callbackId, 'Numéro incorrect. Connexion refusée.', true);
        $this->finalizeMessage($decided, '❌ Numéro incorrect — connexion refusée.');
        $this->audit->record('auth.2fa', 'refused', (string) ($record['user_id'] ?? ''), [
            'channel' => 'telegram',
            'reason' => 'number',
        ]);
    }

    /** @param array<string, mixed> $message */
    private function handleMessage(array $message): void
    {
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $chatId = isset($chat['id']) ? (string) $chat['id'] : '';
        $fromId = isset($from['id']) ? (string) $from['id'] : '';
        $chatType = is_string($chat['type'] ?? null) ? $chat['type'] : '';
        $text = is_string($message['text'] ?? null) ? trim($message['text']) : '';
        if ($chatId === '' || $text === '') {
            return;
        }
        if (preg_match('/\A\/start(?:@[A-Za-z0-9_]+)?(?:\s+([A-Za-z0-9_-]{8,64}))?\z/', $text, $matches) !== 1) {
            return;
        }
        if ($chatType !== 'private' || $chatId !== $fromId) {
            $this->sendMessage($chatId, 'Utilisez ce bot en conversation privée pour associer votre compte.');
            return;
        }
        $code = $matches[1] ?? '';
        if ($code === '') {
            $this->sendMessage(
                $chatId,
                "Bonjour,\n\nOuvrez la page « Mon compte » de " . $this->config->appName()
                . " puis cliquez sur « Associer mon Telegram » pour obtenir un lien d'appairage.",
            );
            return;
        }
        $link = $this->store->consumeLink($code);
        if ($link === null) {
            $this->sendMessage($chatId, "Lien d'appairage invalide ou expiré. Recommencez depuis la page « Mon compte ».");
            return;
        }
        $userId = $link['user_id'];
        $account = $this->accounts->find($userId);
        if ($account === null || !$account->active) {
            $this->sendMessage($chatId, "Ce compte est indisponible. Contactez un administrateur.");
            return;
        }
        if ($account->authVersion !== $link['auth_version']) {
            $this->audit->record('account.telegram', 'failure', $userId, ['reason' => 'revoked']);
            $this->sendMessage($chatId, "Ce lien d'appairage a été révoqué. Recommencez depuis la page « Mon compte ».");
            return;
        }
        $username = is_string($from['username'] ?? null) ? mb_substr($from['username'], 0, 64) : null;
        // Révoquer les autres liens avant de remplacer le chat : si la
        // révocation échoue, l'association n'est pas modifiée.
        $this->store->revokeLinks($userId);
        try {
            $this->accounts->linkTelegram($userId, $chatId, $username, $link['auth_version']);
        } catch (AccountException $error) {
            $this->audit->record('account.telegram', 'failure', $userId, ['reason' => 'revoked']);
            $this->sendMessage(
                $chatId,
                "Ce lien d'appairage a expiré ou un chat est déjà associé. Recommencez depuis la page « Mon compte ».",
            );
            return;
        }
        $this->audit->record('account.telegram', 'linked', $userId, ['channel' => 'telegram']);
        $this->sendMessage(
            $chatId,
            '✅ Telegram est associé au compte ' . $userId . ' de ' . $this->config->appName()
            . ".\nRevenez dans l'application pour choisir votre méthode de double authentification.",
        );
    }

    /** @param array<string, mixed> $record */
    private function finalizeMessage(array $record, string $label): void
    {
        $messageId = $record['message_id'] ?? null;
        $chatId = $record['chat_id'] ?? null;
        if (!is_int($messageId) || !is_string($chatId) || $messageId <= 0) {
            return;
        }
        $base = is_string($record['message_text'] ?? null) && $record['message_text'] !== ''
            ? $record['message_text']
            : $this->config->appName() . ' — demande de connexion';
        $this->api->call('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => mb_substr($base, 0, 3800) . "\n\n" . $label,
            'reply_markup' => ['inline_keyboard' => []],
            'disable_web_page_preview' => true,
        ], $this->config->telegramTimeout());
    }

    private function decisionLabel(string $status): string
    {
        return match ($status) {
            'approved' => '✅ Connexion déjà approuvée.',
            'refused' => '❌ Connexion refusée.',
            'expired' => '⌛ Demande expirée.',
            'superseded' => '⌛ Demande remplacée par une nouvelle.',
            'consumed' => '✅ Connexion déjà utilisée.',
            default => 'Cette demande a déjà été traitée.',
        };
    }

    private function answerCallback(string $callbackId, string $text, bool $alert = false): void
    {
        if ($callbackId === '') {
            return;
        }
        $this->api->call('answerCallbackQuery', [
            'callback_query_id' => $callbackId,
            'text' => mb_substr($text, 0, 200),
            'show_alert' => $alert,
        ], $this->config->telegramTimeout());
    }

    private function sendMessage(string $chatId, string $text): void
    {
        $this->api->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ], $this->config->telegramTimeout());
    }

    /** @return array<string, mixed>|null */
    private function readCache(string $path): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        try {
            return JsonFile::read($path, 65536);
        } catch (Throwable) {
            return null;
        }
    }
}
