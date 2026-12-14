<?php

declare(strict_types=1);

namespace WebsiteManager\Security;

use RuntimeException;
use WebsiteManager\Auth\Account;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\Paths;

/**
 * Session PHP en fichiers privés, avec timeout d'inactivité, timeout absolu
 * et cookie adapté au chemin d'installation (sous-dossier inclus).
 */
final class SessionManager
{
    private bool $expired = false;
    private bool $started = false;
    private string $cookieName;

    public function __construct(private readonly Configuration $config)
    {
    }

    public function start(): void
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            return;
        }

        $directory = $this->config->dataDir() . DIRECTORY_SEPARATOR . 'sessions';
        Paths::directory($directory);
        session_save_path($directory);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.gc_maxlifetime', (string) ($this->config->sessionAbsoluteHours() * 3600));
        // Depuis PHP 8.4, ces réglages sont dépréciés : les valeurs par défaut
        // de PHP sont conservées. Sur PHP 8.3, on garde l'entropie renforcée.
        if (PHP_VERSION_ID < 80400) {
            ini_set('session.sid_length', '48');
            ini_set('session.sid_bits_per_character', '6');
        }

        $secure = $this->config->https();
        $path = $this->config->basePath() === '' ? '/' : $this->config->basePath();
        $this->cookieName = $secure && $path === '/'
            ? '__Host-' . $this->config->sessionName()
            : $this->config->sessionName();

        session_name($this->cookieName);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $path,
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        if (!session_start()) {
            throw new RuntimeException('Impossible de démarrer la session.');
        }
        $this->started = true;

        $now = time();
        $meta = $_SESSION['_meta'] ?? null;
        if (!is_array($meta) || !isset($meta['created_at'], $meta['last_activity'])
            || !is_int($meta['created_at']) || !is_int($meta['last_activity'])) {
            $_SESSION['_meta'] = ['created_at' => $now, 'last_activity' => $now];
            return;
        }

        $idleLimit = $now - ($this->config->sessionIdleMinutes() * 60);
        $absoluteLimit = $now - ($this->config->sessionAbsoluteHours() * 3600);
        if ($meta['last_activity'] < $idleLimit || $meta['created_at'] < $absoluteLimit) {
            $this->expired = true;
            $this->restartEmpty();
            return;
        }
        $_SESSION['_meta']['last_activity'] = $now;
    }

    public function expired(): bool
    {
        return $this->expired;
    }

    public function cookieName(): string
    {
        return $this->cookieName;
    }

    public function login(Account $account): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->start();
        }
        session_regenerate_id(true);
        $now = time();
        $_SESSION = [
            '_meta' => ['created_at' => $now, 'last_activity' => $now],
            '_user_id' => $account->id,
            '_auth_version' => $account->authVersion,
            '_auth_time' => $now,
        ];
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $this->expireCookie();
        $this->started = false;
    }

    public function idHash(): string
    {
        return hash('sha256', session_id() ?: 'no-session');
    }

    public function currentUserId(): ?string
    {
        $id = $_SESSION['_user_id'] ?? null;
        return is_string($id) && $id !== '' ? $id : null;
    }

    public function currentAuthVersion(): ?int
    {
        $version = $_SESSION['_auth_version'] ?? null;
        return is_int($version) ? $version : null;
    }

    public function updateAuthVersion(int $version): void
    {
        $_SESSION['_auth_version'] = $version;
    }

    public function isAuthenticated(): bool
    {
        return $this->currentUserId() !== null;
    }

    /** @return array<string, mixed>|null */
    public function pendingTwoFactor(): ?array
    {
        $pending = $_SESSION['_2fa'] ?? null;
        return is_array($pending) ? $pending : null;
    }

    public function isTwoFactorPending(): bool
    {
        return $this->pendingTwoFactor() !== null;
    }

    public function startTwoFactor(string $userId, string $codeHash, int $expiresAt, string $emailHint): void
    {
        $_SESSION['_2fa'] = [
            'user_id' => $userId,
            'code_hash' => $codeHash,
            'expires_at' => $expiresAt,
            'attempts' => 0,
            'email_hint' => $emailHint,
            'last_sent_at' => time(),
            'resends' => 0,
        ];
    }

    public function refreshTwoFactor(string $codeHash, int $expiresAt): void
    {
        if (!$this->isTwoFactorPending()) {
            return;
        }
        $_SESSION['_2fa']['code_hash'] = $codeHash;
        $_SESSION['_2fa']['expires_at'] = $expiresAt;
        $_SESSION['_2fa']['last_sent_at'] = time();
        $_SESSION['_2fa']['resends'] = (int) ($_SESSION['_2fa']['resends'] ?? 0) + 1;
    }

    public function incrementTwoFactorAttempts(): int
    {
        if (!$this->isTwoFactorPending()) {
            return 0;
        }
        $attempts = (int) ($_SESSION['_2fa']['attempts'] ?? 0) + 1;
        $_SESSION['_2fa']['attempts'] = $attempts;
        return $attempts;
    }

    public function clearTwoFactor(): void
    {
        unset($_SESSION['_2fa']);
    }

    private function restartEmpty(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $this->expireCookie();
        if (!session_start()) {
            throw new RuntimeException('Impossible de redémarrer la session.');
        }
        session_regenerate_id(true);
        $now = time();
        $_SESSION['_meta'] = ['created_at' => $now, 'last_activity' => $now];
    }

    private function expireCookie(): void
    {
        if (ini_get('session.use_cookies') === '1') {
            setcookie($this->cookieName ?: $this->config->sessionName(), '', [
                'expires' => time() - 42000,
                'path' => $this->config->basePath() === '' ? '/' : $this->config->basePath(),
                'secure' => $this->config->https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
    }
}
