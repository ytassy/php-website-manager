<?php

declare(strict_types=1);

namespace WebsiteManager\Security;

use WebsiteManager\Config\Configuration;

/** En-têtes de sécurité communs aux points d'entrée. */
final class SecurityHeaders
{
    public static function send(Configuration $config, bool $dev, string $nonce = ''): void
    {
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header('Cache-Control: no-store, private');

        if ($config->https()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }

        $vite = $config->devViteOrigin();
        $script = "'self'";
        $style = "'self' 'unsafe-inline'";
        $connect = "'self'";
        $font = "'self'";
        $img = "'self' data: blob:";
        if ($nonce !== '') {
            $script .= " 'nonce-" . $nonce . "'";
        }
        if ($dev) {
            $script .= ' ' . $vite . " 'unsafe-eval'";
            $style .= ' ' . $vite;
            $connect .= ' ' . $vite . ' ' . preg_replace('#^http#', 'ws', $vite);
            $font .= ' ' . $vite;
            $img .= ' ' . $vite;
        }

        $csp = "default-src 'none'; manifest-src 'self'; script-src " . $script
            . '; style-src ' . $style
            . '; img-src ' . $img
            . '; font-src ' . $font
            . '; connect-src ' . $connect
            . "; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'";
        header('Content-Security-Policy: ' . $csp);
    }
}
