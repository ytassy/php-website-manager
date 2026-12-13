<?php

declare(strict_types=1);

namespace WebsiteManager\Auth;

use WebsiteManager\Audit\AuditLogger;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Http\HttpException;
use WebsiteManager\Mail\MailerInterface;
use WebsiteManager\Security\Csrf;
use WebsiteManager\Security\RateLimiter;
use WebsiteManager\Security\SessionManager;
use WebsiteManager\Support\Logger;

/** Authentification, double facteur et gestion du compte courant. */
final class AuthService
{
    public function __construct(
        private readonly Configuration $config,
        private readonly AccountRepository $accounts,
        private readonly PasswordHasher $hasher,
        private readonly SessionManager $session,
        private readonly Csrf $csrf,
        private readonly RateLimiter $limiter,
        private readonly MailerInterface $mailer,
        private readonly AuditLogger $audit,
        private readonly Logger $logger,
    ) {
    }

    /** @return array<string, mixed> */
    public function login(string $identifier, string $password, string $ip): array
    {
        $identifier = trim($identifier);
        if ($identifier === '' || strlen($identifier) > 254 || $password === '' || strlen($password) > 1024) {
            throw new HttpException(401, 'AUTH_INVALID', 'Identifiants invalides.');
        }

        $identifierKey = 'login:' . $ip . ':' . mb_strtolower($identifier);
        $ipKey = 'login-ip:' . $ip;
        $this->assertAllowed($identifierKey, $this->config->loginMaxAttempts(), $this->config->loginWindowMinutes() * 60);
        $this->assertAllowed($ipKey, $this->config->loginMaxAttempts() * 4, $this->config->loginWindowMinutes() * 60);

        $account = $this->accounts->findByIdentifier($identifier);
        if ($account === null) {
            $this->accounts->dummyVerify($password);
            $this->audit->record('auth.login', 'failure', null, ['reason' => 'unknown']);
            throw new HttpException(401, 'AUTH_INVALID', 'Identifiants invalides.');
        }

        $valid = $this->accounts->verifyPassword($account, $password);
        if (!$valid || !$account->active) {
            $this->audit->record('auth.login', 'failure', $account->id, ['reason' => $valid ? 'inactive' : 'password']);
            throw new HttpException(401, 'AUTH_INVALID', 'Identifiants invalides.');
        }

        $this->limiter->clear($identifierKey);
        $this->audit->record('auth.login', 'success', $account->id, ['step' => 'password']);

        if ($account->twoFactor) {
            $code = sprintf('%06d', random_int(0, 999999));
            $expiresAt = time() + $this->config->twoFactorTtlMinutes() * 60;
            $this->session->startTwoFactor(
                $account->id,
                $this->hashCode($code),
                $expiresAt,
                $account->emailHint(),
            );
            try {
                $this->sendCode($account, $code, $expiresAt);
            } catch (\Throwable $error) {
                $this->session->clearTwoFactor();
                $this->logger->error('Envoi du code 2FA impossible.', ['error' => get_class($error)]);
                throw new HttpException(503, 'UNAVAILABLE', 'Le code de vérification n\'a pas pu être envoyé.');
            }
            $this->audit->record('auth.2fa', 'sent', $account->id);
            return [
                'authenticated' => false,
                'two_factor_required' => true,
                'email_hint' => $account->emailHint(),
                'expires_in' => $this->config->twoFactorTtlMinutes() * 60,
            ];
        }

        return $this->startAuthenticatedSession($account);
    }

    /** @return array<string, mixed> */
    public function verifyTwoFactor(string $code, string $ip): array
    {
        $pending = $this->session->pendingTwoFactor();
        if ($pending === null) {
            throw new HttpException(401, 'AUTH_REQUIRED', 'Aucune vérification en attente.');
        }
        $code = trim($code);
        if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            $this->audit->record('auth.2fa', 'failure', (string) ($pending['user_id'] ?? ''), ['reason' => 'format']);
            throw new HttpException(401, 'AUTH_INVALID', 'Code invalide.');
        }
        if ((int) ($pending['expires_at'] ?? 0) < time()) {
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'failure', (string) ($pending['user_id'] ?? ''), ['reason' => 'expired']);
            throw new HttpException(401, 'AUTH_INVALID', 'Code expiré. Reconnectez-vous.');
        }

        $key = '2fa:' . $this->session->idHash();
        $this->assertAllowed($key, $this->config->twoFactorMaxAttempts(), $this->config->twoFactorTtlMinutes() * 60);
        $attempts = $this->session->incrementTwoFactorAttempts();
        if ($attempts > $this->config->twoFactorMaxAttempts()) {
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'failure', (string) ($pending['user_id'] ?? ''), ['reason' => 'too_many']);
            throw new HttpException(401, 'AUTH_INVALID', 'Trop de tentatives. Reconnectez-vous.');
        }

        $expected = $pending['code_hash'] ?? null;
        if (!is_string($expected) || !hash_equals($expected, $this->hashCode($code))) {
            $this->audit->record('auth.2fa', 'failure', (string) ($pending['user_id'] ?? ''), ['reason' => 'code']);
            throw new HttpException(401, 'AUTH_INVALID', 'Code invalide.');
        }

        $account = $this->accounts->find((string) ($pending['user_id'] ?? ''));
        if ($account === null || !$account->active) {
            $this->session->clearTwoFactor();
            throw new HttpException(401, 'AUTH_INVALID', 'Compte indisponible.');
        }

        $this->limiter->clear($key);
        $this->session->clearTwoFactor();
        $this->audit->record('auth.2fa', 'success', $account->id);
        return $this->startAuthenticatedSession($account);
    }

    /** @return array<string, mixed> */
    public function resendTwoFactor(string $ip): array
    {
        $pending = $this->session->pendingTwoFactor();
        if ($pending === null) {
            throw new HttpException(401, 'AUTH_REQUIRED', 'Aucune vérification en attente.');
        }
        if ((int) ($pending['resends'] ?? 0) >= 3) {
            throw new HttpException(429, 'RATE_LIMITED', 'Nombre maximal de renvois atteint. Reconnectez-vous.');
        }
        $lastSent = (int) ($pending['last_sent_at'] ?? 0);
        $wait = $lastSent + $this->config->twoFactorResendSeconds() - time();
        if ($wait > 0) {
            throw new HttpException(429, 'RATE_LIMITED', 'Patientez avant de renvoyer le code.', ['retry_after' => $wait]);
        }
        $account = $this->accounts->find((string) ($pending['user_id'] ?? ''));
        if ($account === null || !$account->active) {
            $this->session->clearTwoFactor();
            throw new HttpException(401, 'AUTH_REQUIRED', 'Compte indisponible.');
        }
        $code = sprintf('%06d', random_int(0, 999999));
        $expiresAt = time() + $this->config->twoFactorTtlMinutes() * 60;
        $this->session->refreshTwoFactor($this->hashCode($code), $expiresAt);
        try {
            $this->sendCode($account, $code, $expiresAt);
        } catch (\Throwable $error) {
            $this->logger->error('Renvoi du code 2FA impossible.', ['error' => get_class($error)]);
            throw new HttpException(503, 'UNAVAILABLE', 'Le code n\'a pas pu être renvoyé.');
        }
        $this->audit->record('auth.2fa', 'resent', $account->id);
        return [
            'two_factor_required' => true,
            'email_hint' => $account->emailHint(),
            'expires_in' => $this->config->twoFactorTtlMinutes() * 60,
            'retry_after' => $this->config->twoFactorResendSeconds(),
        ];
    }

    public function logout(): void
    {
        $userId = $this->session->currentUserId();
        $this->session->logout();
        if ($userId !== null) {
            $this->audit->record('auth.logout', 'success', $userId);
        }
    }

    public function currentAccount(): ?Account
    {
        $id = $this->session->currentUserId();
        if ($id === null) {
            return null;
        }
        $account = $this->accounts->find($id);
        if ($account === null || !$account->active || $account->authVersion !== $this->session->currentAuthVersion()) {
            $this->session->logout();
            return null;
        }
        return $account;
    }

    public function requireAccount(): Account
    {
        if ($this->session->isTwoFactorPending()) {
            throw new HttpException(403, 'TWO_FACTOR_REQUIRED', 'La double authentification est requise.');
        }
        $account = $this->currentAccount();
        if ($account === null) {
            throw new HttpException(401, 'AUTH_REQUIRED', 'Session expirée ou non authentifiée.');
        }
        return $account;
    }

    /** @return array<string, mixed> */
    public function changePassword(string $currentPassword, string $newPassword): array
    {
        $account = $this->requireAccount();
        if (!$this->accounts->verifyPassword($account, $currentPassword)) {
            $this->audit->record('account.password', 'failure', $account->id, ['reason' => 'current']);
            throw new HttpException(401, 'AUTH_INVALID', 'Mot de passe actuel invalide.');
        }
        $this->hasher->assertPolicy($newPassword, $account->id, $account->email);
        $updated = $this->accounts->setPassword($account->id, $newPassword, false);
        $this->session->updateAuthVersion($updated->authVersion);
        $this->audit->record('account.password', 'success', $account->id);
        return ['user' => $updated->sanitized()];
    }

    /** @return array<string, mixed> */
    public function updateProfile(string $displayName, string $email): array
    {
        $account = $this->requireAccount();
        $updated = $this->accounts->update($account->id, [
            'display_name' => $displayName,
            'email' => $email,
        ]);
        $this->audit->record('account.profile', 'success', $account->id);
        return ['user' => $updated->sanitized()];
    }

    /** @return array<string, mixed> */
    public function setTwoFactor(bool $enabled, string $password): array
    {
        $account = $this->requireAccount();
        if (!$this->accounts->verifyPassword($account, $password)) {
            $this->audit->record('account.two_factor', 'failure', $account->id, ['reason' => 'password']);
            throw new HttpException(401, 'AUTH_INVALID', 'Mot de passe invalide.');
        }
        $updated = $this->accounts->update($account->id, ['two_factor' => $enabled]);
        $this->session->updateAuthVersion($updated->authVersion);
        $this->audit->record('account.two_factor', 'success', $account->id, ['enabled' => $enabled]);
        return ['user' => $updated->sanitized()];
    }

    /** @return array<string, mixed> */
    private function startAuthenticatedSession(Account $account): array
    {
        $this->session->login($account);
        $csrf = $this->csrf->rotate();
        return [
            'authenticated' => true,
            'user' => $account->sanitized(),
            'csrf' => $csrf,
            'must_change_password' => $account->mustChangePassword,
        ];
    }

    private function hashCode(string $code): string
    {
        return hash_hmac('sha256', $code, $this->config->appKey());
    }

    private function assertAllowed(string $key, int $max, int $window): void
    {
        $result = $this->limiter->consume($key, $max, $window);
        if (!$result->allowed) {
            throw new HttpException(429, 'RATE_LIMITED', 'Trop de tentatives. Réessayez plus tard.', [
                'retry_after' => $result->retryAfter,
            ]);
        }
    }

    private function sendCode(Account $account, string $code, int $expiresAt): void
    {
        $minutes = max(1, (int) ceil(($expiresAt - time()) / 60));
        $subject = 'Votre code de connexion — ' . $this->config->appName();
        $text = "Bonjour " . $account->displayName . ",\n\n"
            . "Votre code de connexion est : " . $code . "\n\n"
            . "Il expire dans " . $minutes . " minute(s).\n"
            . "Si vous n'êtes pas à l'origine de cette demande, ignorez ce message.\n\n"
            . "Date : " . date('d/m/Y H:i') . "\n"
            . "Adresse IP : " . ($_SERVER['REMOTE_ADDR'] ?? 'inconnue') . "\n";
        $safeName = htmlspecialchars($account->displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<p>Bonjour ' . $safeName . ',</p>'
            . '<p>Votre code de connexion est :</p>'
            . '<p style="font-size:28px;font-weight:bold;letter-spacing:6px">' . $code . '</p>'
            . '<p>Il expire dans ' . $minutes . ' minute(s).</p>'
            . '<p>Si vous n\'êtes pas à l\'origine de cette demande, ignorez ce message.</p>'
            . '<p style="color:#666;font-size:12px">' . date('d/m/Y H:i') . ' — IP : '
            . htmlspecialchars((string) ($_SERVER['REMOTE_ADDR'] ?? 'inconnue'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</p>';
        $this->mailer->send($account->email, $subject, $text, $html);
    }
}
