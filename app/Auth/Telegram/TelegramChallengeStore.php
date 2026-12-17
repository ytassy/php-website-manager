<?php

declare(strict_types=1);

namespace WebsiteManager\Auth\Telegram;

use InvalidArgumentException;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;

/**
 * État durable des demandes de validation, des codes d'appairage et de la
 * position de lecture Telegram. Les fichiers sont privés (0600) et verrouillés.
 */
final class TelegramChallengeStore
{
    private const ID_PATTERN = '/\A[a-f0-9]{32}\z/';
    private const CODE_PATTERN = '/\A[A-Za-z0-9_-]{8,64}\z/';

    private readonly string $root;

    public function __construct(string $dataDir)
    {
        $this->root = rtrim($dataDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'mfa';
        Paths::directory($this->root . DIRECTORY_SEPARATOR . 'challenges');
        Paths::directory($this->root . DIRECTORY_SEPARATOR . 'links');
        Paths::directory($this->root . DIRECTORY_SEPARATOR . 'locks');
    }

    /**
     * @param list<int|string> $choices
     * @return array<string, mixed>
     */
    public function createChallenge(
        string $userId,
        string $chatId,
        string $sessionHash,
        string $ip,
        int $ttlSeconds,
        int $authVersion,
        ?string $numberHash = null,
        array $choices = [],
    ): array {
        $this->cleanup();
        $id = bin2hex(random_bytes(16));
        $now = time();
        $record = [
            'schema' => 1,
            'id' => $id,
            'user_id' => $userId,
            'chat_id' => $chatId,
            'session_hash' => $sessionHash,
            'auth_version' => $authVersion,
            'ip' => mb_substr($ip, 0, 64),
            'status' => 'pending',
            'number_hash' => $numberHash,
            'choices' => array_map(static fn (int|string $choice): string => (string) $choice, $choices),
            'attempts' => 0,
            'created_at' => $now,
            'expires_at' => $now + max(30, $ttlSeconds),
            'message_id' => null,
            'message_text' => '',
            'decided_at' => null,
            'consumed_at' => null,
        ];
        JsonFile::write($this->challengePath($id), $record, 0600);
        return $record;
    }

    /** @return array<string, mixed>|null */
    public function challenge(string $id): ?array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            return null;
        }
        $record = $this->readJson($this->challengePath($id));
        if ($record === null) {
            return null;
        }
        if (($record['status'] ?? '') === 'pending' && (int) ($record['expires_at'] ?? 0) < time()) {
            return $this->mark($id, 'expired');
        }
        return $record;
    }

    /** @param array<string, mixed> $changes
     *  @return array<string, mixed>
     */
    public function updateChallenge(string $id, array $changes): array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Demande Telegram invalide.');
        }
        return $this->withNamedLock('challenge-' . $id, function () use ($id, $changes): array {
            $record = $this->readJson($this->challengePath($id));
            if ($record === null) {
                throw new InvalidArgumentException('Demande Telegram introuvable.');
            }
            $record = array_replace($record, $changes);
            JsonFile::write($this->challengePath($id), $record, 0600);
            return $record;
        });
    }

    /**
     * Enregistre une décision. Idempotent : une demande déjà traitée ou
     * expirée est renvoyée telle quelle.
     *
     * @return array<string, mixed>
     */
    public function decide(string $id, string $decision): array
    {
        if (!in_array($decision, ['approved', 'refused'], true)) {
            throw new InvalidArgumentException('Décision Telegram invalide.');
        }
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Demande Telegram invalide.');
        }

        return $this->withNamedLock('challenge-' . $id, function () use ($id, $decision): array {
            $record = $this->readJson($this->challengePath($id));
            if ($record === null) {
                throw new InvalidArgumentException('Demande Telegram introuvable.');
            }
            if (($record['status'] ?? '') !== 'pending') {
                return $record;
            }
            if ((int) ($record['expires_at'] ?? 0) < time()) {
                $record['status'] = 'expired';
                $record['decided_at'] = time();
            } else {
                $record['status'] = $decision;
                $record['decided_at'] = time();
            }
            JsonFile::write($this->challengePath($id), $record, 0600);
            return $record;
        });
    }

    /**
     * Vérifie le numéro choisi et enregistre la décision sous le même verrou.
     * Une seule réponse peut faire passer le challenge de `pending` à
     * `approved`/`refused`.
     *
     * @return array{record:array<string,mixed>,decided:bool}
     */
    public function decideNumber(string $id, string $chosenHash): array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Demande Telegram invalide.');
        }
        return $this->withNamedLock('challenge-' . $id, function () use ($id, $chosenHash): array {
            $record = $this->readJson($this->challengePath($id));
            if ($record === null) {
                throw new InvalidArgumentException('Demande Telegram introuvable.');
            }
            if (($record['status'] ?? '') !== 'pending') {
                /** @var array<string, mixed> $record */
                return ['record' => $record, 'decided' => false];
            }
            if ((int) ($record['expires_at'] ?? 0) < time()) {
                $record['status'] = 'expired';
                $record['decided_at'] = time();
                JsonFile::write($this->challengePath($id), $record, 0600);
                /** @var array<string, mixed> $record */
                return ['record' => $record, 'decided' => true];
            }
            $expected = $record['number_hash'] ?? null;
            $record['attempts'] = (int) ($record['attempts'] ?? 0) + 1;
            $record['status'] = is_string($expected) && $expected !== '' && $chosenHash !== ''
                && hash_equals($expected, $chosenHash) ? 'approved' : 'refused';
            $record['decided_at'] = time();
            JsonFile::write($this->challengePath($id), $record, 0600);
            /** @var array<string, mixed> $record */
            return ['record' => $record, 'decided' => true];
        });
    }

    /**
     * Compte une tentative de numéro erroné. Renvoie l'état à jour.
     *
     * @return array<string, mixed>
     */
    public function recordAttempt(string $id): array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Demande Telegram invalide.');
        }
        return $this->withNamedLock('challenge-' . $id, function () use ($id): array {
            $record = $this->readJson($this->challengePath($id));
            if ($record === null) {
                throw new InvalidArgumentException('Demande Telegram introuvable.');
            }
            if (($record['status'] ?? '') !== 'pending') {
                return $record;
            }
            if ((int) ($record['expires_at'] ?? 0) < time()) {
                $record['status'] = 'expired';
                $record['decided_at'] = time();
            } else {
                $record['attempts'] = (int) ($record['attempts'] ?? 0) + 1;
            }
            JsonFile::write($this->challengePath($id), $record, 0600);
            return $record;
        });
    }

    /** @return array<string, mixed> */
    public function mark(string $id, string $status): array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException('Demande Telegram invalide.');
        }
        $allowed = ['pending', 'approved', 'refused', 'expired', 'superseded', 'consumed'];
        if (!in_array($status, $allowed, true)) {
            throw new InvalidArgumentException('Statut Telegram invalide.');
        }
        return $this->withNamedLock('challenge-' . $id, function () use ($id, $status): array {
            $record = $this->readJson($this->challengePath($id));
            if ($record === null) {
                throw new InvalidArgumentException('Demande Telegram introuvable.');
            }
            if (($record['status'] ?? '') === 'consumed' && $status !== 'consumed') {
                return $record;
            }
            $record['status'] = $status;
            if (!isset($record['decided_at'])) {
                $record['decided_at'] = time();
            }
            JsonFile::write($this->challengePath($id), $record, 0600);
            return $record;
        });
    }

    public function consume(string $id, string $sessionHash, string $userId): bool
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            return false;
        }
        return $this->withNamedLock('challenge-' . $id, function () use ($id, $sessionHash, $userId): bool {
            $record = $this->readJson($this->challengePath($id));
            if ($record === null
                || ($record['status'] ?? '') !== 'approved'
                || !hash_equals((string) ($record['session_hash'] ?? ''), $sessionHash)
                || !hash_equals((string) ($record['user_id'] ?? ''), $userId)) {
                return false;
            }
            $record['status'] = 'consumed';
            $record['consumed_at'] = time();
            JsonFile::write($this->challengePath($id), $record, 0600);
            return true;
        });
    }

    /** @return array{code:string,expires_at:int} */
    public function createLink(string $userId, int $authVersion, int $ttlSeconds): array
    {
        $this->cleanup();
        $this->revokeLinks($userId);
        $code = bin2hex(random_bytes(8));
        $expiresAt = time() + max(30, $ttlSeconds);
        JsonFile::write($this->linkPath($code), [
            'schema' => 1,
            'user_id' => $userId,
            'auth_version' => $authVersion,
            'created_at' => time(),
            'expires_at' => $expiresAt,
        ], 0600);

        return ['code' => $code, 'expires_at' => $expiresAt];
    }

    /**
     * Consomme un code d'appairage et renvoie le compte et la version
     * d'authentification au moment de sa création.
     *
     * @return array{user_id:string,auth_version:int}|null
     */
    public function consumeLink(string $code): ?array
    {
        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            return null;
        }
        $path = $this->linkPath($code);
        return $this->withNamedLock('link-' . hash('sha256', $code), function () use ($path): ?array {
            $record = $this->readJson($path);
            if ($record === null) {
                return null;
            }
            @unlink($path);
            if ((int) ($record['expires_at'] ?? 0) < time()) {
                return null;
            }
            $userId = $record['user_id'] ?? null;
            $authVersion = $record['auth_version'] ?? null;
            if (!is_string($userId) || $userId === '' || !is_int($authVersion)) {
                return null;
            }
            return ['user_id' => $userId, 'auth_version' => $authVersion];
        });
    }

    /** Révoque tous les liens d'appairage encore valides d'un compte. */
    public function revokeLinks(string $userId): void
    {
        foreach (glob($this->root . DIRECTORY_SEPARATOR . 'links' . DIRECTORY_SEPARATOR . '*.json') ?: [] as $path) {
            $hash = basename($path, '.json');
            if (preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1) {
                continue;
            }
            $this->withNamedLock('link-' . $hash, function () use ($path, $userId): void {
                $record = $this->readJson($path);
                if (is_array($record) && (string) ($record['user_id'] ?? '') === $userId) {
                    @unlink($path);
                }
            });
        }
    }

    public function offset(): int
    {
        $state = $this->readJson($this->root . DIRECTORY_SEPARATOR . 'updates.json');
        return is_array($state) ? max(0, (int) ($state['offset'] ?? 0)) : 0;
    }

    public function setOffset(int $offset): void
    {
        $this->withNamedLock('updates', function () use ($offset): void {
            JsonFile::write($this->root . DIRECTORY_SEPARATOR . 'updates.json', [
                'schema' => 1,
                'offset' => max(0, $offset),
            ], 0600);
        });
    }

    /**
     * Autorise au plus un appel getUpdates par intervalle. Le verrou court
     * évite d'appeler Telegram à chaque relève du navigateur.
     */
    public function beginPoll(int $minIntervalSeconds = 1): bool
    {
        return $this->withNamedLock('poll-state', function () use ($minIntervalSeconds): bool {
            $path = $this->root . DIRECTORY_SEPARATOR . 'poll-state.json';
            $state = $this->readJson($path) ?? ['schema' => 1];
            $last = (int) ($state['last_poll_at'] ?? 0);
            $now = time();
            if ($now - $last < max(1, $minIntervalSeconds)) {
                return false;
            }
            $state['last_poll_at'] = $now;
            JsonFile::write($path, $state, 0600);
            return true;
        });
    }

    /**
     * Verrou non bloquant : si une autre requête interroge déjà Telegram, la
     * requête courante se contente de lire l'état local.
     *
     * @return resource|null
     */
    public function tryPollLock()
    {
        $path = $this->root . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'poll.lock';
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            return null;
        }
        @chmod($path, 0600);
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        return $handle;
    }

    /** @param resource $handle */
    public function releasePollLock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    public function markWebhookActive(): void
    {
        $this->withNamedLock('poll-state', function (): void {
            $path = $this->root . DIRECTORY_SEPARATOR . 'poll-state.json';
            $state = $this->readJson($path) ?? ['schema' => 1];
            $state['webhook_active_at'] = time();
            JsonFile::write($path, $state, 0600);
        });
    }

    public function isWebhookActive(int $ttlSeconds = 3600): bool
    {
        $state = $this->readJson($this->root . DIRECTORY_SEPARATOR . 'poll-state.json');
        $at = is_array($state) ? (int) ($state['webhook_active_at'] ?? 0) : 0;
        return $at > 0 && time() - $at < max(60, $ttlSeconds);
    }

    public function clearWebhookActive(): void
    {
        $this->withNamedLock('poll-state', function (): void {
            $path = $this->root . DIRECTORY_SEPARATOR . 'poll-state.json';
            $state = $this->readJson($path) ?? ['schema' => 1];
            unset($state['webhook_active_at']);
            JsonFile::write($path, $state, 0600);
        });
    }

    public function cleanup(int $olderThanSeconds = 86400): void
    {
        // Nettoyage occasionnel pour ne pas parcourir le dossier à chaque appel.
        if (random_int(0, 19) !== 0) {
            return;
        }
        $threshold = time() - max(3600, $olderThanSeconds);
        foreach (glob($this->root . DIRECTORY_SEPARATOR . 'challenges' . DIRECTORY_SEPARATOR . '*.json') ?: [] as $path) {
            if (is_file($path) && @filemtime($path) < $threshold) {
                @unlink($path);
            }
        }
        foreach (glob($this->root . DIRECTORY_SEPARATOR . 'links' . DIRECTORY_SEPARATOR . '*.json') ?: [] as $path) {
            $record = $this->readJson($path);
            $expiresAt = is_array($record) ? (int) ($record['expires_at'] ?? 0) : 0;
            if ($expiresAt < time()) {
                @unlink($path);
            }
        }
    }

    private function challengePath(string $id): string
    {
        return $this->root . DIRECTORY_SEPARATOR . 'challenges' . DIRECTORY_SEPARATOR . $id . '.json';
    }

    private function linkPath(string $code): string
    {
        return $this->root . DIRECTORY_SEPARATOR . 'links' . DIRECTORY_SEPARATOR . hash('sha256', $code) . '.json';
    }

    /** @return array<string, mixed>|null */
    private function readJson(string $path): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        try {
            return JsonFile::read($path, 65536);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T
     */
    private function withNamedLock(string $name, callable $callback): mixed
    {
        if (preg_match('/\A[a-zA-Z0-9_-]{1,120}\z/', $name) !== 1) {
            throw new InvalidArgumentException('Verrou Telegram invalide.');
        }
        $path = $this->root . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . $name . '.lock';
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new \RuntimeException('Impossible de verrouiller l\'état Telegram.');
        }
        try {
            @chmod($path, 0600);
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('Impossible de verrouiller l\'état Telegram.');
            }
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
