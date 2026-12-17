<?php

declare(strict_types=1);

namespace WebsiteManager\Auth;

final readonly class Account
{
    public const MFA_EMAIL = 'email';
    public const MFA_TELEGRAM_CODE = 'telegram_code';
    public const MFA_TELEGRAM_NUMBER = 'telegram_number';

    /** @var list<string> */
    public const MFA_METHODS = [
        self::MFA_EMAIL,
        self::MFA_TELEGRAM_CODE,
        self::MFA_TELEGRAM_NUMBER,
    ];

    public function __construct(
        public string $id,
        public string $email,
        public string $displayName,
        public string $passwordHash,
        public bool $twoFactor,
        public string $mfaMethod,
        public ?string $telegramChatId,
        public ?string $telegramUsername,
        public ?string $telegramLinkedAt,
        public bool $active,
        public bool $mustChangePassword,
        public int $authVersion,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        foreach (['id', 'email', 'display_name', 'password_hash', 'created_at', 'updated_at'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key]) || $data[$key] === '') {
                throw new AccountException('Compte utilisateur invalide : ' . $key);
            }
        }
        if (!is_bool($data['two_factor'] ?? null) || !is_bool($data['active'] ?? null)
            || !is_bool($data['must_change_password'] ?? null)
            || !is_int($data['auth_version'] ?? null)) {
            throw new AccountException('Compte utilisateur invalide.');
        }
        if (filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new AccountException('Adresse e-mail invalide.');
        }

        $mfaMethod = $data['mfa_method'] ?? self::MFA_EMAIL;
        if (!is_string($mfaMethod) || !in_array($mfaMethod, self::MFA_METHODS, true)) {
            throw new AccountException('Méthode de double authentification invalide.');
        }
        $telegramChatId = $data['telegram_chat_id'] ?? null;
        if ($telegramChatId !== null) {
            self::assertChatId($telegramChatId);
        }
        $telegramUsername = $data['telegram_username'] ?? null;
        if ($telegramUsername !== null) {
            if (!is_string($telegramUsername) || $telegramUsername === '' || mb_strlen($telegramUsername) > 64) {
                throw new AccountException('Identifiant Telegram invalide.');
            }
        }
        $telegramLinkedAt = $data['telegram_linked_at'] ?? null;
        if ($telegramLinkedAt !== null && (!is_string($telegramLinkedAt) || $telegramLinkedAt === '')) {
            throw new AccountException('Date d\'association Telegram invalide.');
        }
        // Un ancien enregistrement peut conserver une méthode Telegram alors
        // que la 2FA est désactivée. Il reste lisible ; l'exigence de chat est
        // vérifiée à l'activation et à l'écriture.
        if ((bool) $data['two_factor'] && $mfaMethod !== self::MFA_EMAIL && $telegramChatId === null) {
            throw new AccountException('La double authentification Telegram exige un chat associé.');
        }

        return new self(
            (string) $data['id'],
            (string) $data['email'],
            (string) $data['display_name'],
            (string) $data['password_hash'],
            (bool) $data['two_factor'],
            $mfaMethod,
            $telegramChatId,
            $telegramUsername,
            $telegramLinkedAt,
            (bool) $data['active'],
            (bool) $data['must_change_password'],
            (int) $data['auth_version'],
            (string) $data['created_at'],
            (string) $data['updated_at'],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'display_name' => $this->displayName,
            'password_hash' => $this->passwordHash,
            'two_factor' => $this->twoFactor,
            'mfa_method' => $this->mfaMethod,
            'telegram_chat_id' => $this->telegramChatId,
            'telegram_username' => $this->telegramUsername,
            'telegram_linked_at' => $this->telegramLinkedAt,
            'active' => $this->active,
            'must_change_password' => $this->mustChangePassword,
            'auth_version' => $this->authVersion,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }

    /** @return array<string, mixed> */
    public function sanitized(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'display_name' => $this->displayName,
            'two_factor' => $this->twoFactor,
            'mfa_method' => $this->mfaMethod,
            'telegram_linked' => $this->telegramChatId !== null,
            'telegram_username' => $this->telegramUsername,
            'telegram_link_hint' => $this->telegramLinkHint(),
            'telegram_linked_at' => $this->telegramLinkedAt,
            'active' => $this->active,
            'must_change_password' => $this->mustChangePassword,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }

    public function emailHint(): string
    {
        $parts = explode('@', $this->email, 2);
        if (count($parts) !== 2) {
            return '***';
        }
        $local = $parts[0];
        $visible = mb_substr($local, 0, 1);
        return $visible . '***@' . $parts[1];
    }

    public function telegramLinkHint(): ?string
    {
        if ($this->telegramChatId === null) {
            return null;
        }
        $tail = mb_substr($this->telegramChatId, -4);
        return '••••' . $tail;
    }

    public function usesTelegram(): bool
    {
        return $this->mfaMethod === self::MFA_TELEGRAM_CODE
            || $this->mfaMethod === self::MFA_TELEGRAM_NUMBER;
    }

    public static function assertChatId(mixed $chatId): string
    {
        if (!is_string($chatId) || preg_match('/\A-?[0-9]{1,32}\z/', $chatId) !== 1) {
            throw new AccountException('Identifiant du chat Telegram invalide.');
        }
        return $chatId;
    }
}
