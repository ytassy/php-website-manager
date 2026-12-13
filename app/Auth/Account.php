<?php

declare(strict_types=1);

namespace WebsiteManager\Auth;

final readonly class Account
{
    public function __construct(
        public string $id,
        public string $email,
        public string $displayName,
        public string $passwordHash,
        public bool $twoFactor,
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

        return new self(
            (string) $data['id'],
            (string) $data['email'],
            (string) $data['display_name'],
            (string) $data['password_hash'],
            (bool) $data['two_factor'],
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
}
