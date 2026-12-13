<?php

declare(strict_types=1);

namespace WebsiteManager\Security;

/** Jeton CSRF lié à la session. */
final class Csrf
{
    public function __construct(private readonly SessionManager $session)
    {
        $this->session->start();
    }

    public function token(): string
    {
        $token = $_SESSION['_csrf'] ?? null;
        $issued = $_SESSION['_csrf_issued'] ?? null;
        if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
            || !is_int($issued) || $issued < time() - 7200) {
            return $this->rotate();
        }
        return $token;
    }

    public function validate(?string $token): bool
    {
        if (!is_string($token) || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1) {
            return false;
        }
        $expected = $_SESSION['_csrf'] ?? null;
        return is_string($expected) && hash_equals($expected, $token);
    }

    public function rotate(): string
    {
        $token = bin2hex(random_bytes(32));
        $_SESSION['_csrf'] = $token;
        $_SESSION['_csrf_issued'] = time();
        return $token;
    }
}
