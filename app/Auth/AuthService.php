<?php

declare(strict_types=1);

namespace WebsiteManager\Auth;

use WebsiteManager\Audit\AuditLogger;
use WebsiteManager\Auth\Telegram\TelegramMfaService;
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
        private readonly TelegramMfaService $telegram,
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
            return $this->startTwoFactorChallenge($account, $ip);
        }

        return $this->startAuthenticatedSession($account);
    }

    /**
     * Démarre le challenge 2FA selon la méthode du compte. Si Telegram est
     * indisponible ou non associé, un repli explicite sur l'e-mail est opéré
     * pour ne pas verrouiller le compte.
     *
     * @return array<string, mixed>
     */
    private function startTwoFactorChallenge(Account $account, string $ip): array
    {
        $method = $account->mfaMethod;
        if ($method === Account::MFA_TELEGRAM_NUMBER && $this->telegram->readyFor($account)) {
            return $this->startTelegramNumber($account, $ip);
        }
        if ($method === Account::MFA_TELEGRAM_CODE && $this->telegram->readyFor($account)) {
            return $this->startTelegramCode($account, $ip);
        }
        if ($account->usesTelegram()) {
            $this->audit->record('auth.2fa', 'fallback', $account->id, ['reason' => 'telegram_unavailable']);
            $this->logger->warning('MFA Telegram indisponible, repli sur l\'e-mail.', ['user' => $account->id]);
        }
        return $this->startEmailCode($account);
    }

    /** @return array<string, mixed> */
    private function startEmailCode(Account $account): array
    {
        $code = $this->newCode();
        $expiresAt = time() + $this->config->twoFactorTtlMinutes() * 60;
        $this->session->startTwoFactor([
            'user_id' => $account->id,
            'auth_version' => $account->authVersion,
            'channel' => $account->email,
            'method' => Account::MFA_EMAIL,
            'hint' => $account->emailHint(),
            'code_hash' => $this->hashCode($code),
            'expires_at' => $expiresAt,
        ]);
        try {
            $this->sendEmailCode($account, $code, $expiresAt);
        } catch (\Throwable $error) {
            $this->session->clearTwoFactor();
            $this->logger->error('Envoi du code 2FA impossible.', ['error' => get_class($error)]);
            throw new HttpException(503, 'UNAVAILABLE', 'Le code de vérification n\'a pas pu être envoyé.');
        }
        $this->audit->record('auth.2fa', 'sent', $account->id, ['method' => Account::MFA_EMAIL]);
        return $this->pendingResponse(Account::MFA_EMAIL, $account->emailHint());
    }

    /** @return array<string, mixed> */
    private function startTelegramCode(Account $account, string $ip): array
    {
        $code = $this->newCode();
        $expiresAt = time() + $this->config->twoFactorTtlMinutes() * 60;
        $hint = 'Telegram ' . ($account->telegramLinkHint() ?? '');
        $this->session->startTwoFactor([
            'user_id' => $account->id,
            'auth_version' => $account->authVersion,
            'channel' => (string) $account->telegramChatId,
            'method' => Account::MFA_TELEGRAM_CODE,
            'hint' => trim($hint),
            'code_hash' => $this->hashCode($code),
            'expires_at' => $expiresAt,
        ]);
        try {
            $this->telegram->sendCode($account, $code, $expiresAt, $ip);
        } catch (\Throwable $error) {
            $this->session->clearTwoFactor();
            $this->logger->error('Envoi du code 2FA Telegram impossible.', ['error' => get_class($error)]);
            throw new HttpException(503, 'UNAVAILABLE', 'Le code de vérification n\'a pas pu être envoyé.');
        }
        $this->audit->record('auth.2fa', 'sent', $account->id, ['method' => Account::MFA_TELEGRAM_CODE]);
        return $this->pendingResponse(Account::MFA_TELEGRAM_CODE, trim($hint));
    }

    /** @return array<string, mixed> */
    private function startTelegramNumber(Account $account, string $ip): array
    {
        $hint = 'Telegram ' . ($account->telegramLinkHint() ?? '');
        try {
            $challenge = $this->telegram->startNumberChallenge($account, $this->session->idHash(), $ip);
        } catch (\Throwable $error) {
            $this->session->clearTwoFactor();
            $this->logger->error('Demande de validation Telegram impossible.', ['error' => get_class($error)]);
            throw new HttpException(503, 'UNAVAILABLE', 'La demande de validation n\'a pas pu être envoyée.');
        }
        $this->session->startTwoFactor([
            'user_id' => $account->id,
            'auth_version' => $account->authVersion,
            'channel' => (string) $account->telegramChatId,
            'method' => Account::MFA_TELEGRAM_NUMBER,
            'hint' => trim($hint),
            'code_hash' => null,
            'challenge_id' => $challenge['id'],
            'number' => $challenge['number'],
            'expires_at' => $challenge['expires_at'],
        ]);
        $this->audit->record('auth.2fa', 'sent', $account->id, ['method' => Account::MFA_TELEGRAM_NUMBER]);
        return $this->pendingResponse(Account::MFA_TELEGRAM_NUMBER, trim($hint), [
            'number' => $challenge['number'],
            'challenge' => ['id' => $challenge['id'], 'expires_in' => $challenge['expires_in']],
            'expires_in' => $challenge['expires_in'],
        ]);
    }

    /** @param array<string, mixed> $extra
     *  @return array<string, mixed>
     */
    private function pendingResponse(string $method, string $hint, array $extra = []): array
    {
        return $extra + [
            'authenticated' => false,
            'two_factor_required' => true,
            'method' => $method,
            'hint' => $hint,
            'email_hint' => $hint,
            'expires_in' => $this->config->twoFactorTtlMinutes() * 60,
        ];
    }

    /** @return array<string, mixed> */
    public function verifyTwoFactor(string $code, string $ip): array
    {
        $pending = $this->session->pendingTwoFactor();
        if ($pending === null) {
            throw new HttpException(401, 'AUTH_REQUIRED', 'Aucune vérification en attente.');
        }
        if (($pending['method'] ?? Account::MFA_EMAIL) === Account::MFA_TELEGRAM_NUMBER) {
            $this->audit->record('auth.2fa', 'failure', (string) ($pending['user_id'] ?? ''), ['reason' => 'method']);
            throw new HttpException(401, 'AUTH_INVALID', 'Cette connexion se valide depuis Telegram.');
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
        if (!$this->pendingAccountMatches($pending, $account)) {
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'failure', $account->id, ['reason' => 'revoked']);
            throw new HttpException(401, 'AUTH_INVALID', 'Code expiré. Reconnectez-vous.');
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
        if (!$this->pendingAccountMatches($pending, $account)) {
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'failure', $account->id, ['reason' => 'revoked']);
            throw new HttpException(401, 'AUTH_REQUIRED', 'Votre session de vérification a expiré. Reconnectez-vous.');
        }

        $method = (string) ($pending['method'] ?? Account::MFA_EMAIL);
        $resends = (int) ($pending['resends'] ?? 0) + 1;
        if ($method === Account::MFA_TELEGRAM_NUMBER) {
            return $this->resendNumberChallenge($account, $pending, $ip, $resends);
        }

        $code = $this->newCode();
        $expiresAt = time() + $this->config->twoFactorTtlMinutes() * 60;
        $this->session->updateTwoFactor([
            'code_hash' => $this->hashCode($code),
            'expires_at' => $expiresAt,
            'last_sent_at' => time(),
            'resends' => $resends,
        ]);
        try {
            if ($method === Account::MFA_TELEGRAM_CODE) {
                if (!$this->telegram->readyFor($account)) {
                    throw new \RuntimeException('Telegram indisponible.');
                }
                $this->telegram->sendCode($account, $code, $expiresAt, $ip);
            } else {
                $this->sendEmailCode($account, $code, $expiresAt);
            }
        } catch (\Throwable $error) {
            $this->logger->error('Renvoi du code 2FA impossible.', ['error' => get_class($error)]);
            throw new HttpException(503, 'UNAVAILABLE', 'Le code n\'a pas pu être renvoyé.');
        }
        $this->audit->record('auth.2fa', 'resent', $account->id, ['method' => $method]);
        return $this->pendingResponse($method, (string) ($pending['hint'] ?? '')) + [
            'expires_in' => max(0, $expiresAt - time()),
            'retry_after' => $this->config->twoFactorResendSeconds(),
        ];
    }

    /** @param array<string, mixed> $pending
     *  @return array<string, mixed>
     */
    private function resendNumberChallenge(Account $account, array $pending, string $ip, int $resends): array
    {
        if (!$this->telegram->readyFor($account)) {
            throw new HttpException(503, 'UNAVAILABLE', 'La double authentification Telegram est indisponible.');
        }
        $this->telegram->cancelNumber(
            is_string($pending['challenge_id'] ?? null) ? $pending['challenge_id'] : null,
        );
        try {
            $challenge = $this->telegram->startNumberChallenge($account, $this->session->idHash(), $ip);
        } catch (\Throwable $error) {
            $this->logger->error('Renvoi de la validation Telegram impossible.', ['error' => get_class($error)]);
            throw new HttpException(503, 'UNAVAILABLE', 'La demande de validation n\'a pas pu être renvoyée.');
        }
        $this->session->updateTwoFactor([
            'challenge_id' => $challenge['id'],
            'number' => $challenge['number'],
            'expires_at' => $challenge['expires_at'],
            'last_sent_at' => time(),
            'resends' => $resends,
        ]);
        $this->audit->record('auth.2fa', 'resent', $account->id, ['method' => Account::MFA_TELEGRAM_NUMBER]);
        return $this->pendingResponse(Account::MFA_TELEGRAM_NUMBER, (string) ($pending['hint'] ?? ''), [
            'number' => $challenge['number'],
            'challenge' => ['id' => $challenge['id'], 'expires_in' => $challenge['expires_in']],
            'expires_in' => $challenge['expires_in'],
            'retry_after' => $this->config->twoFactorResendSeconds(),
        ]);
    }

    /**
     * Relève l'état du challenge courant. Pour la validation Telegram, cette
     * méthode interroge aussi les mises à jour et termine la connexion si le
     * challenge a été approuvé depuis le même chat.
     *
     * @return array<string, mixed>
     */
    public function twoFactorStatus(): array
    {
        $pending = $this->session->pendingTwoFactor();
        if ($pending === null) {
            return [
                'authenticated' => $this->currentAccount() !== null,
                'two_factor_required' => false,
            ];
        }

        $method = (string) ($pending['method'] ?? Account::MFA_EMAIL);
        $userId = (string) ($pending['user_id'] ?? '');
        $account = $this->accounts->find($userId);
        if ($account === null || !$account->active || !$this->pendingAccountMatches($pending, $account)) {
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'failure', $userId, ['reason' => 'revoked']);
            return $this->expiredResponse();
        }
        $expiresIn = max(0, (int) ($pending['expires_at'] ?? 0) - time());
        if ($expiresIn <= 0) {
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'failure', $userId, ['reason' => 'expired']);
            return $this->expiredResponse();
        }

        if ($method !== Account::MFA_TELEGRAM_NUMBER) {
            return [
                'authenticated' => false,
                'two_factor_required' => true,
                'method' => $method,
                'hint' => (string) ($pending['hint'] ?? ''),
                'expires_in' => $expiresIn,
            ];
        }

        try {
            $this->telegram->pollUpdates();
        } catch (\Throwable $error) {
            $this->logger->warning('Relève Telegram impossible.', ['error' => get_class($error)]);
        }

        $challengeId = is_string($pending['challenge_id'] ?? null) ? $pending['challenge_id'] : null;
        $challenge = $this->telegram->status($challengeId, $this->session->idHash(), $userId);
        if ($challenge === null) {
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'failure', $userId, ['reason' => 'challenge_missing']);
            return $this->expiredResponse();
        }

        $status = (string) ($challenge['status'] ?? 'pending');
        if ($status === 'approved') {
            // La relève Telegram peut avoir pris du temps : revérifier la
            // révocation juste avant de consommer le challenge.
            $current = $this->accounts->find($userId);
            if ($current === null || !$current->active || !$this->pendingAccountMatches($pending, $current)) {
                $this->session->clearTwoFactor();
                $this->audit->record('auth.2fa', 'failure', $userId, ['reason' => 'revoked']);
                return $this->expiredResponse();
            }
            $account = $current;
            if ($account->telegramChatId === null
                || !hash_equals($account->telegramChatId, (string) ($challenge['chat_id'] ?? ''))
                || !$this->telegram->consume((string) $challengeId, $this->session->idHash(), $userId)) {
                $this->session->clearTwoFactor();
                $this->audit->record('auth.2fa', 'failure', $userId, ['reason' => 'challenge_consume']);
                throw new HttpException(401, 'AUTH_INVALID', 'La connexion n\'a pas pu être finalisée. Reconnectez-vous.');
            }
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'success', $account->id, ['method' => Account::MFA_TELEGRAM_NUMBER]);
            return ['two_factor_required' => false] + $this->startAuthenticatedSession($account);
        }
        if ($status === 'refused') {
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'refused', $userId, ['method' => Account::MFA_TELEGRAM_NUMBER]);
            return [
                'authenticated' => false,
                'two_factor_required' => false,
                'refused' => true,
                'message' => 'Connexion refusée depuis Telegram.',
            ];
        }
        if (in_array($status, ['expired', 'superseded', 'consumed'], true)) {
            $this->session->clearTwoFactor();
            $this->audit->record('auth.2fa', 'failure', $userId, ['reason' => $status]);
            return $this->expiredResponse();
        }

        return [
            'authenticated' => false,
            'two_factor_required' => true,
            'method' => Account::MFA_TELEGRAM_NUMBER,
            'hint' => (string) ($pending['hint'] ?? ''),
            'number' => (string) ($pending['number'] ?? ''),
            'expires_in' => max(0, (int) ($challenge['expires_at'] ?? 0) - time()),
            'challenge' => ['status' => 'pending'],
        ];
    }

    /**
     * La révocation des liens est une opération de nettoyage : elle ne doit
     * pas faire échouer un changement de mot de passe ou de méthode déjà
     * enregistré.
     */
    private function revokeTelegramLinks(string $userId): void
    {
        try {
            $this->telegram->revokeLinks($userId);
        } catch (\Throwable $error) {
            $this->logger->warning('Révocation des liens Telegram impossible.', [
                'error' => get_class($error),
            ]);
        }
    }

    /**
     * Un challenge n'est valable que si le compte n'a pas été révoqué et si
     * la destination du second facteur n'a pas changé depuis son émission.
     *
     * @param array<string, mixed> $pending
     */
    private function pendingAccountMatches(array $pending, Account $account): bool
    {
        $version = $pending['auth_version'] ?? null;
        if (!is_int($version) || $version !== $account->authVersion) {
            return false;
        }
        $channel = $pending['channel'] ?? null;
        if (!is_string($channel) || $channel === '') {
            return false;
        }
        return match ((string) ($pending['method'] ?? Account::MFA_EMAIL)) {
            Account::MFA_EMAIL => hash_equals($channel, $account->email),
            Account::MFA_TELEGRAM_CODE, Account::MFA_TELEGRAM_NUMBER => $account->telegramChatId !== null
                && hash_equals($channel, $account->telegramChatId),
            default => false,
        };
    }

    /** @return array<string, mixed> */
    private function expiredResponse(): array
    {
        return [
            'authenticated' => false,
            'two_factor_required' => false,
            'expired' => true,
            'message' => 'La vérification a expiré. Reconnectez-vous.',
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
        $this->revokeTelegramLinks($account->id);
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
        $this->assertPassword($account, $password, 'account.two_factor');
        if ($enabled) {
            $this->assertMfaSelectable($account, $account->mfaMethod);
        }
        $updated = $this->accounts->update($account->id, ['two_factor' => $enabled]);
        $this->revokeTelegramLinks($account->id);
        $this->session->updateAuthVersion($updated->authVersion);
        $this->audit->record('account.two_factor', 'success', $account->id, ['enabled' => $enabled]);
        return ['user' => $updated->sanitized(), 'mfa' => $this->mfaStatus($updated)];
    }

    /** @return array<string, mixed> */
    public function setMfaSettings(bool $enabled, string $method, string $password): array
    {
        $account = $this->requireAccount();
        $this->assertPassword($account, $password, 'account.mfa');
        if (!in_array($method, Account::MFA_METHODS, true)) {
            throw new HttpException(400, 'VALIDATION', 'Méthode de double authentification invalide.');
        }
        if ($enabled) {
            $this->assertMfaSelectable($account, $method);
        }
        $updated = $this->accounts->update($account->id, [
            'two_factor' => $enabled,
            'mfa_method' => $method,
        ]);
        $this->revokeTelegramLinks($account->id);
        $this->session->updateAuthVersion($updated->authVersion);
        $this->audit->record('account.mfa', 'success', $account->id, [
            'enabled' => $enabled,
            'method' => $method,
        ]);
        return ['user' => $updated->sanitized(), 'mfa' => $this->mfaStatus($updated)];
    }

    /** @return array<string, mixed> */
    public function mfaStatus(?Account $account = null): array
    {
        $account ??= $this->requireAccount();
        $available = $this->telegram->available();
        $linked = $account->telegramChatId !== null;
        return [
            'two_factor' => $account->twoFactor,
            'method' => $account->mfaMethod,
            'telegram' => [
                'configured' => $available,
                'linked' => $linked,
                'username' => $account->telegramUsername,
                'link_hint' => $account->telegramLinkHint(),
                'linked_at' => $account->telegramLinkedAt,
                'bot_username' => $available ? $this->telegram->botUsername() : null,
            ],
            'methods' => [
                ['id' => Account::MFA_EMAIL, 'available' => true],
                [
                    'id' => Account::MFA_TELEGRAM_CODE,
                    'available' => $available && $linked,
                ],
                [
                    'id' => Account::MFA_TELEGRAM_NUMBER,
                    'available' => $available && $linked,
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function startTelegramLink(string $password): array
    {
        $account = $this->requireAccount();
        $this->assertPassword($account, $password, 'account.telegram');
        if (!$this->telegram->available()) {
            throw new HttpException(503, 'UNAVAILABLE', 'La double authentification Telegram n\'est pas configurée.');
        }
        if ($account->telegramChatId !== null) {
            throw new HttpException(400, 'VALIDATION', 'Dissociez d\'abord le chat Telegram actuel.');
        }
        try {
            $link = $this->telegram->createLink($account);
        } catch (\Throwable $error) {
            $this->logger->error('Création du lien Telegram impossible.', ['error' => get_class($error)]);
            throw new HttpException(503, 'UNAVAILABLE', 'Le lien d\'appairage n\'a pas pu être créé.');
        }
        $this->audit->record('account.telegram', 'link_started', $account->id);
        return $link + ['telegram' => $this->mfaStatus($account)['telegram']];
    }

    /** @return array<string, mixed> */
    public function telegramLinkStatus(): array
    {
        $account = $this->requireAccount();
        try {
            $this->telegram->pollUpdates();
        } catch (\Throwable $error) {
            $this->logger->warning('Relève Telegram impossible.', ['error' => get_class($error)]);
        }
        $updated = $this->accounts->find($account->id) ?? $account;
        return [
            'linked' => $updated->telegramChatId !== null,
            'user' => $updated->sanitized(),
            'mfa' => $this->mfaStatus($updated),
        ];
    }

    /** @return array<string, mixed> */
    public function unlinkTelegram(string $password): array
    {
        $account = $this->requireAccount();
        $this->assertPassword($account, $password, 'account.telegram');
        $changes = [
            'telegram_chat_id' => null,
            'telegram_username' => null,
            'telegram_linked_at' => null,
        ];
        if ($account->usesTelegram()) {
            $changes['mfa_method'] = Account::MFA_EMAIL;
        }
        // Révoquer avant l'écriture : si un lien ne peut pas être supprimé,
        // la dissociation échoue plutôt que de laisser un lien réutilisable.
        $this->telegram->revokeLinks($account->id);
        $updated = $this->accounts->update($account->id, $changes);
        $this->session->updateAuthVersion($updated->authVersion);
        $this->audit->record('account.telegram', 'unlinked', $account->id);
        return ['user' => $updated->sanitized(), 'mfa' => $this->mfaStatus($updated)];
    }

    /** @return array<string, mixed> */
    public function sendTelegramTest(string $password): array
    {
        $account = $this->requireAccount();
        $this->assertPassword($account, $password, 'account.telegram');
        if (!$this->telegram->readyFor($account)) {
            throw new HttpException(400, 'VALIDATION', 'Associez d\'abord votre compte Telegram.');
        }
        try {
            $this->telegram->sendTest($account);
        } catch (\Throwable $error) {
            $this->logger->error('Test Telegram impossible.', ['error' => get_class($error)]);
            throw new HttpException(503, 'UNAVAILABLE', 'Le message de test n\'a pas pu être envoyé.');
        }
        $this->audit->record('account.telegram', 'test', $account->id);
        return ['sent' => true];
    }

    private function assertMfaSelectable(Account $account, string $method): void
    {
        if ($method === Account::MFA_EMAIL) {
            return;
        }
        if (!in_array($method, Account::MFA_METHODS, true)) {
            throw new HttpException(400, 'VALIDATION', 'Méthode de double authentification invalide.');
        }
        if (!$this->telegram->available()) {
            throw new HttpException(400, 'VALIDATION', 'La double authentification Telegram n\'est pas configurée.');
        }
        if ($account->telegramChatId === null) {
            throw new HttpException(400, 'VALIDATION', 'Associez d\'abord votre compte Telegram.');
        }
    }

    private function assertPassword(Account $account, string $password, string $event): void
    {
        if (!$this->accounts->verifyPassword($account, $password)) {
            $this->audit->record($event, 'failure', $account->id, ['reason' => 'password']);
            throw new HttpException(401, 'AUTH_INVALID', 'Mot de passe invalide.');
        }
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

    private function newCode(): string
    {
        return sprintf('%06d', random_int(0, 999999));
    }

    private function sendEmailCode(Account $account, string $code, int $expiresAt): void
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
