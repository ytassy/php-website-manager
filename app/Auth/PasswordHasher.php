<?php

declare(strict_types=1);

namespace WebsiteManager\Auth;

use RuntimeException;

/** Hachage Argon2id et politique de mot de passe. */
final class PasswordHasher
{
    private const WEAK = [
        'password', 'password1', 'motdepasse', 'azerty', 'qwerty', '123456',
        '12345678', '123456789', 'admin', 'administrateur', 'letmein', 'welcome',
        'changeme', 'bonjour', 'soleil', 'iloveyou',
    ];

    private static ?string $dummyHash = null;

    /** @return array{memory_cost:int,time_cost:int,threads:int} */
    private function options(): array
    {
        return ['memory_cost' => 65536, 'time_cost' => 3, 'threads' => 1];
    }

    public function hash(string $password): string
    {
        if (strlen($password) > 1024) {
            throw new AccountException('Mot de passe trop long.');
        }
        return password_hash($password, PASSWORD_ARGON2ID, $this->options());
    }

    public function verify(string $password, string $hash): bool
    {
        if (strlen($password) > 1024 || $hash === '') {
            return false;
        }
        return password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, $this->options());
    }

    /** Vérification factice pour égaliser le temps de réponse d'un identifiant inconnu. */
    public function dummyVerify(string $password): void
    {
        self::$dummyHash ??= password_hash('dummy-password-never-used', PASSWORD_ARGON2ID, $this->options());
        password_verify($password, self::$dummyHash);
    }

    public function assertPolicy(string $password, string $username, string $email): void
    {
        if (strlen($password) < 12) {
            throw new AccountException('Le mot de passe doit contenir au moins 12 caractères.');
        }
        if (strlen($password) > 1024) {
            throw new AccountException('Le mot de passe est trop long.');
        }
        $lower = mb_strtolower($password);
        $name = mb_strtolower(trim($username));
        $mail = mb_strtolower(trim($email));
        if ($name !== '' && $lower === $name) {
            throw new AccountException('Le mot de passe ne doit pas être l\'identifiant.');
        }
        if ($mail !== '' && $lower === $mail) {
            throw new AccountException('Le mot de passe ne doit pas être l\'adresse e-mail.');
        }
        if (in_array($lower, self::WEAK, true) || preg_match('/^(?:1234|abcd|qwerty|azerty)/', $lower) === 1) {
            throw new AccountException('Ce mot de passe est trop courant.');
        }
    }
}
