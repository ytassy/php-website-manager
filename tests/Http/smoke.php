<?php

declare(strict_types=1);

// Test HTTP de fumée, exécuté dans le conteneur web après le démarrage.
// Il vérifie les parcours réels, le CSRF, le sous-dossier et la 2FA via Mailpit.

$base = getenv('WM_SMOKE_URL') ?: 'http://127.0.0.1/manager';
$mailpit = getenv('WM_MAILPIT_URL') ?: 'http://mailpit:8025';
$cookie = tempnam(sys_get_temp_dir(), 'wm-cookie-');
$failures = [];

/** @param list<string> $headers */
function request(string $url, string $method = 'GET', ?array $payload = null, array $headers = [], ?string $cookie = null): array
{
    $ch = curl_init($url);
    $responseHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER => false,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($payload !== null) {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge($headers, ['Content-Type: application/json']));
    }
    if ($cookie !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    }
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$responseHeaders): int {
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
            $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
        return strlen($line);
    });
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($body === false) {
        throw new RuntimeException('Requête HTTP impossible : ' . $error);
    }
    return ['status' => $status, 'body' => (string) $body, 'headers' => $responseHeaders];
}

/** @return array<string, mixed> */
function jsonRequest(string $url, string $method = 'GET', ?array $payload = null, array $headers = [], ?string $cookie = null): array
{
    $response = request($url, $method, $payload, $headers, $cookie);
    $data = json_decode($response['body'], true);
    return is_array($data) ? $data : ['raw' => $response['body']];
}

try {
    // Page servie dans le sous-dossier.
    $page = request($base . '/', 'GET', null, [], $cookie);
    if ($page['status'] !== 200 || !str_contains($page['body'], 'wm-bootstrap')) {
        $failures[] = 'La page de connexion n’est pas servie dans /manager/.';
    }
    if (!str_contains($page['body'], '/manager/assets') && !str_contains($page['body'], 'localhost:3000')) {
        $failures[] = 'Les assets ne sont pas préfixés par base_path.';
    }
    if (($page['headers']['x-frame-options'] ?? '') !== 'DENY') {
        $failures[] = 'En-tête X-Frame-Options absent.';
    }

    // Session et jeton CSRF.
    $session = jsonRequest($base . '/api.php?action=session', 'GET', null, [], $cookie);
    $csrf = $session['data']['csrf'] ?? null;
    if (!is_string($csrf) || strlen($csrf) !== 64) {
        $failures[] = 'Jeton CSRF absent de la session.';
    }

    // Sans CSRF, la connexion doit être refusée.
    $noCsrf = jsonRequest($base . '/api.php', 'POST', ['action' => 'auth.login', 'username' => 'admin', 'password' => 'x'], [], $cookie);
    if (($noCsrf['error']['code'] ?? null) !== 'CSRF_INVALID') {
        $failures[] = 'Une connexion sans CSRF n’est pas refusée.';
    }

    // Mauvais mot de passe.
    $bad = jsonRequest($base . '/api.php', 'POST', ['action' => 'auth.login', 'username' => 'admin', 'password' => 'x'], ['X-CSRF-Token: ' . $csrf], $cookie);
    if (($bad['error']['code'] ?? null) !== 'AUTH_INVALID') {
        $failures[] = 'Un mauvais mot de passe n’est pas refusé.';
    }

    // Connexion avec le mot de passe de développement.
    $password = getenv('WM_DEV_ADMIN_PASSWORD') ?: '';
    $login = jsonRequest($base . '/api.php', 'POST', [
        'action' => 'auth.login',
        'username' => 'admin',
        'password' => $password,
    ], ['X-CSRF-Token: ' . $csrf], $cookie);

    if (($login['data']['two_factor_required'] ?? false) !== true) {
        $failures[] = 'La double authentification n’est pas demandée.';
    }

    // Récupérer le code dans Mailpit.
    $messages = jsonRequest($mailpit . '/api/v1/messages');
    $messagesList = $messages['messages'] ?? [];
    $messageId = is_array($messagesList) && isset($messagesList[0]['ID']) ? $messagesList[0]['ID'] : null;
    $code = null;
    if (is_string($messageId)) {
        $message = jsonRequest($mailpit . '/api/v1/message/' . rawurlencode($messageId));
        $text = ($message['Text'] ?? '') . ' ' . ($message['HTML'] ?? '');
        if (preg_match('/code de connexion[^0-9]{0,80}([0-9]{6})/i', strip_tags($text), $match) === 1) {
            $code = $match[1];
        }
    }
    if ($code === null) {
        $failures[] = 'Le code 2FA n’a pas été retrouvé dans Mailpit.';
    } else {
        $verify = jsonRequest($base . '/api.php', 'POST', ['action' => 'auth.verify', 'code' => $code], ['X-CSRF-Token: ' . $csrf], $cookie);
        if (($verify['data']['authenticated'] ?? false) !== true) {
            $failures[] = 'Le code 2FA correct n’est pas accepté.';
        }
        $csrf = is_string($verify['data']['csrf'] ?? null) ? $verify['data']['csrf'] : $csrf;
        $session2 = jsonRequest($base . '/api.php?action=session', 'GET', null, [], $cookie);
        if (($session2['data']['authenticated'] ?? false) !== true) {
            $failures[] = 'La session n’est pas authentifiée après 2FA.';
        }
    }

    // Déconnexion.
    $logout = jsonRequest($base . '/api.php', 'POST', ['action' => 'auth.logout'], ['X-CSRF-Token: ' . $csrf], $cookie);
    if (($logout['data']['authenticated'] ?? true) !== false) {
        $failures[] = 'La déconnexion ne vide pas la session.';
    }
} catch (Throwable $error) {
    $failures[] = 'Exception : ' . $error->getMessage();
} finally {
    @unlink($cookie);
}

if ($failures !== []) {
    fwrite(STDERR, "Échecs du test HTTP :\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

echo "Test HTTP OK : sous-dossier, CSRF, connexion, 2FA et déconnexion.\n";
