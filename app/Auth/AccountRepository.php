<?php

declare(strict_types=1);

namespace WebsiteManager\Auth;

use WebsiteManager\Support\AtomicFile;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;

/** Comptes utilisateurs dans un fichier JSON privé, sans base de données. */
final class AccountRepository
{
    private const MAX_BYTES = 1048576;
    private const ID_PATTERN = '/\A[a-z0-9][a-z0-9._-]{1,39}\z/';

    public function __construct(
        private readonly string $path,
        private readonly PasswordHasher $hasher,
        private readonly int $maxUsers = 20,
    ) {
    }

    /** @return list<Account> */
    public function all(): array
    {
        $raw = $this->readRaw();
        $accounts = [];
        foreach ($raw['users'] as $user) {
            $accounts[] = Account::fromArray($user);
        }
        usort($accounts, static fn (Account $a, Account $b): int => strcmp($a->id, $b->id));
        return $accounts;
    }

    public function find(string $id): ?Account
    {
        foreach ($this->all() as $account) {
            if ($account->id === $id) {
                return $account;
            }
        }
        return null;
    }

    public function findByIdentifier(string $identifier): ?Account
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }
        foreach ($this->all() as $account) {
            if (strcasecmp($account->id, $identifier) === 0
                || strcasecmp($account->email, $identifier) === 0) {
                return $account;
            }
        }
        return null;
    }

    public function countActive(): int
    {
        $count = 0;
        foreach ($this->all() as $account) {
            if ($account->active) {
                ++$count;
            }
        }
        return $count;
    }

    public function create(
        string $id,
        string $email,
        string $displayName,
        string $password,
        bool $twoFactor = false,
        string $mfaMethod = Account::MFA_EMAIL,
        ?string $telegramChatId = null,
        ?string $telegramUsername = null,
    ): Account {
        $id = trim($id);
        $email = mb_strtolower(trim($email));
        $displayName = trim($displayName);
        $this->assertIdentity($id, $email, $displayName);
        $this->hasher->assertPolicy($password, $id, $email);
        $this->assertMfa($mfaMethod, $telegramChatId, $telegramUsername);

        return $this->withLock(function () use ($id, $email, $displayName, $password, $twoFactor, $mfaMethod, $telegramChatId, $telegramUsername): Account {
            $raw = $this->readRaw();
            if (count($raw['users']) >= $this->maxUsers) {
                throw new AccountException('Le nombre maximal de comptes est atteint.');
            }
            foreach ($raw['users'] as $user) {
                if (strcasecmp((string) $user['id'], $id) === 0) {
                    throw new AccountException('Cet identifiant est déjà utilisé.');
                }
                if (strcasecmp((string) $user['email'], $email) === 0) {
                    throw new AccountException('Cette adresse e-mail est déjà utilisée.');
                }
            }
            $now = gmdate('c');
            $account = new Account(
                $id,
                $email,
                $displayName,
                $this->hasher->hash($password),
                $twoFactor,
                $mfaMethod,
                $telegramChatId === null ? null : Account::assertChatId($telegramChatId),
                $telegramUsername,
                $telegramChatId === null ? null : $now,
                true,
                false,
                1,
                $now,
                $now,
            );
            $raw['users'][] = $account->toArray();
            $this->writeRaw($raw);
            return $account;
        });
    }

    /** @param array<string, mixed> $changes */
    public function update(string $id, array $changes): Account
    {
        return $this->withLock(function () use ($id, $changes): Account {
            $raw = $this->readRaw();
            $index = $this->indexOf($raw, $id);
            $current = Account::fromArray($raw['users'][$index]);

            $email = $current->email;
            if (array_key_exists('email', $changes)) {
                $email = mb_strtolower(trim((string) $changes['email']));
                if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                    throw new AccountException('Adresse e-mail invalide.');
                }
                foreach ($raw['users'] as $other) {
                    if (strcasecmp((string) $other['id'], $id) !== 0
                        && strcasecmp((string) $other['email'], $email) === 0) {
                        throw new AccountException('Cette adresse e-mail est déjà utilisée.');
                    }
                }
            }
            $displayName = $current->displayName;
            if (array_key_exists('display_name', $changes)) {
                $displayName = trim((string) $changes['display_name']);
                if ($displayName === '' || mb_strlen($displayName) > 80) {
                    throw new AccountException('Le nom affiché est invalide.');
                }
            }
            $twoFactor = $current->twoFactor;
            if (array_key_exists('two_factor', $changes)) {
                if (!is_bool($changes['two_factor'])) {
                    throw new AccountException('La valeur two_factor est invalide.');
                }
                $twoFactor = $changes['two_factor'];
            }
            $mfaMethod = $current->mfaMethod;
            if (array_key_exists('mfa_method', $changes)) {
                if (!is_string($changes['mfa_method'])
                    || !in_array($changes['mfa_method'], Account::MFA_METHODS, true)) {
                    throw new AccountException('Méthode de double authentification invalide.');
                }
                $mfaMethod = $changes['mfa_method'];
            }
            $telegramChatId = $current->telegramChatId;
            if (array_key_exists('telegram_chat_id', $changes)) {
                $telegramChatId = $changes['telegram_chat_id'] === null
                    ? null : Account::assertChatId($changes['telegram_chat_id']);
            }
            $telegramUsername = $current->telegramUsername;
            if (array_key_exists('telegram_username', $changes)) {
                $value = $changes['telegram_username'];
                if ($value !== null && (!is_string($value) || $value === '' || mb_strlen($value) > 64)) {
                    throw new AccountException('Identifiant Telegram invalide.');
                }
                $telegramUsername = $value;
            }
            $telegramLinkedAt = $current->telegramLinkedAt;
            if (array_key_exists('telegram_linked_at', $changes)) {
                $value = $changes['telegram_linked_at'];
                if ($value !== null && (!is_string($value) || $value === '')) {
                    throw new AccountException('Date d\'association Telegram invalide.');
                }
                $telegramLinkedAt = $value;
            }
            $mfaChanged = false;
            foreach (['two_factor', 'mfa_method', 'telegram_chat_id', 'telegram_username', 'telegram_linked_at'] as $key) {
                if (array_key_exists($key, $changes)) {
                    $mfaChanged = true;
                    break;
                }
            }
            // Ne pas bloquer la correction d'un ancien compte incohérent qui
            // ne touche pas aux réglages de 2FA. Toute écriture MFA est
            // strictement validée.
            if ($mfaChanged) {
                $this->assertMfa($mfaMethod, $telegramChatId, $telegramUsername);
            }
            $active = $current->active;
            if (array_key_exists('active', $changes)) {
                if (!is_bool($changes['active'])) {
                    throw new AccountException('La valeur active est invalide.');
                }
                $active = $changes['active'];
            }
            if (!$active && $current->active && $this->countActiveRaw($raw, $id) === 0) {
                throw new AccountException('Le dernier compte actif ne peut pas être désactivé.');
            }
            $mustChange = $current->mustChangePassword;
            if (array_key_exists('must_change_password', $changes)) {
                if (!is_bool($changes['must_change_password'])) {
                    throw new AccountException('La valeur must_change_password est invalide.');
                }
                $mustChange = $changes['must_change_password'];
            }

            // L'association d'un chat Telegram ne révoque pas la session en
            // cours : elle a lieu hors session (webhook/polling) et la page
            // Compte doit rester utilisable. La méthode et l'activation, elles,
            // révoquent les autres sessions.
            $bump = ($twoFactor !== $current->twoFactor)
                || ($active !== $current->active)
                || ($mfaMethod !== $current->mfaMethod);
            $updated = new Account(
                $current->id,
                $email,
                $displayName,
                $current->passwordHash,
                $twoFactor,
                $mfaMethod,
                $telegramChatId,
                $telegramUsername,
                $telegramLinkedAt,
                $active,
                $mustChange,
                $current->authVersion + ($bump ? 1 : 0),
                $current->createdAt,
                gmdate('c'),
            );
            $raw['users'][$index] = $updated->toArray();
            $this->writeRaw($raw);
            return $updated;
        });
    }

    /**
     * Associe un chat Telegram de façon atomique : sous le verrou du fichier,
     * vérifie que la version d'authentification n'a pas changé et qu'aucun
     * chat n'a été associé entre-temps.
     */
    public function linkTelegram(
        string $id,
        string $chatId,
        ?string $telegramUsername,
        int $expectedAuthVersion,
    ): Account {
        $chatId = Account::assertChatId($chatId);
        if ($telegramUsername !== null && ($telegramUsername === '' || mb_strlen($telegramUsername) > 64)) {
            throw new AccountException('Identifiant Telegram invalide.');
        }

        return $this->withLock(function () use ($id, $chatId, $telegramUsername, $expectedAuthVersion): Account {
            $raw = $this->readRaw();
            $index = $this->indexOf($raw, $id);
            $current = Account::fromArray($raw['users'][$index]);
            if (!$current->active || $current->authVersion !== $expectedAuthVersion) {
                throw new AccountException('Lien d\'appairage expiré ou révoqué.');
            }
            if ($current->telegramChatId !== null) {
                throw new AccountException('Un chat Telegram est déjà associé à ce compte.');
            }
            $updated = new Account(
                $current->id,
                $current->email,
                $current->displayName,
                $current->passwordHash,
                $current->twoFactor,
                $current->mfaMethod,
                $chatId,
                $telegramUsername,
                gmdate('c'),
                $current->active,
                $current->mustChangePassword,
                $current->authVersion,
                $current->createdAt,
                gmdate('c'),
            );
            $raw['users'][$index] = $updated->toArray();
            $this->writeRaw($raw);
            return $updated;
        });
    }

    public function setPassword(string $id, string $password, bool $mustChange = false): Account
    {
        return $this->withLock(function () use ($id, $password, $mustChange): Account {
            $raw = $this->readRaw();
            $index = $this->indexOf($raw, $id);
            $current = Account::fromArray($raw['users'][$index]);
            $this->hasher->assertPolicy($password, $current->id, $current->email);
            $updated = new Account(
                $current->id,
                $current->email,
                $current->displayName,
                $this->hasher->hash($password),
                $current->twoFactor,
                $current->mfaMethod,
                $current->telegramChatId,
                $current->telegramUsername,
                $current->telegramLinkedAt,
                $current->active,
                $mustChange,
                $current->authVersion + 1,
                $current->createdAt,
                gmdate('c'),
            );
            $raw['users'][$index] = $updated->toArray();
            $this->writeRaw($raw);
            return $updated;
        });
    }

    public function verifyPassword(Account $account, string $password): bool
    {
        return $this->hasher->verify($password, $account->passwordHash);
    }

    public function dummyVerify(string $password): void
    {
        $this->hasher->dummyVerify($password);
    }

    public function authVersion(string $id): ?int
    {
        return $this->find($id)?->authVersion;
    }

    /** @param array<string, mixed> $raw */
    private function indexOf(array $raw, string $id): int
    {
        foreach ($raw['users'] as $index => $user) {
            if ((string) ($user['id'] ?? '') === $id) {
                return (int) $index;
            }
        }
        throw new AccountException('Compte introuvable.');
    }

    /** @param array<string, mixed> $raw */
    private function countActiveRaw(array $raw, string $exceptId): int
    {
        $count = 0;
        foreach ($raw['users'] as $user) {
            if ((string) ($user['id'] ?? '') === $exceptId) {
                continue;
            }
            if (($user['active'] ?? false) === true) {
                ++$count;
            }
        }
        return $count;
    }

    private function assertMfa(
        string $mfaMethod,
        ?string $telegramChatId,
        ?string $telegramUsername,
    ): void {
        if (!in_array($mfaMethod, Account::MFA_METHODS, true)) {
            throw new AccountException('Méthode de double authentification invalide.');
        }
        if ($telegramChatId !== null) {
            Account::assertChatId($telegramChatId);
        }
        if ($telegramUsername !== null && ($telegramUsername === '' || mb_strlen($telegramUsername) > 64)) {
            throw new AccountException('Identifiant Telegram invalide.');
        }
        if ($mfaMethod !== Account::MFA_EMAIL && $telegramChatId === null) {
            throw new AccountException('La double authentification Telegram exige un chat associé.');
        }
    }

    private function assertIdentity(string $id, string $email, string $displayName): void
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new AccountException('L\'identifiant doit contenir 2 à 40 caractères minuscules, chiffres, points, tirets ou tirets bas.');
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new AccountException('Adresse e-mail invalide.');
        }
        if ($displayName === '' || mb_strlen($displayName) > 80) {
            throw new AccountException('Le nom affiché est invalide.');
        }
    }

    /** @return array{schema:int,users:list<array<string,mixed>>} */
    private function readRaw(): array
    {
        if (is_link($this->path)) {
            throw new AccountException('Le fichier des comptes est un lien symbolique.');
        }
        if (!is_file($this->path)) {
            return ['schema' => 1, 'users' => []];
        }
        $raw = JsonFile::read($this->path, self::MAX_BYTES);
        if (($raw['schema'] ?? null) !== 1 || !isset($raw['users']) || !is_array($raw['users']) || !array_is_list($raw['users'])) {
            throw new AccountException('Le fichier des comptes est invalide.');
        }
        return $raw;
    }

    /** @param array<string, mixed> $raw */
    private function writeRaw(array $raw): void
    {
        Paths::directory(dirname($this->path));
        if (is_file($this->path) && !is_link($this->path)) {
            @copy($this->path, $this->path . '.bak');
            @chmod($this->path . '.bak', 0600);
        }
        JsonFile::write($this->path, $raw, 0600);
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T
     */
    private function withLock(callable $callback): mixed
    {
        $directory = dirname($this->path);
        Paths::directory($directory);
        $lockPath = $this->path . '.lock';
        if (is_link($lockPath)) {
            throw new AccountException('Verrou des comptes invalide.');
        }
        $handle = @fopen($lockPath, 'c+b');
        if ($handle === false) {
            throw new AccountException('Impossible de verrouiller le fichier des comptes.');
        }
        try {
            @chmod($lockPath, 0600);
            if (!flock($handle, LOCK_EX)) {
                throw new AccountException('Impossible de verrouiller le fichier des comptes.');
            }
            return $callback();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
