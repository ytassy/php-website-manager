<?php

declare(strict_types=1);

// Test HTTP de sauvegarde de bout en bout : déclenchement UI/API, exécution
// (CLI, loopback et/ou étapes) et attente du résultat final.

$base = getenv('WM_BACKUP_URL') ?: 'http://127.0.0.1:8088/manager';
if (getenv('WM_SMOKE_URL')) {
    $base = rtrim((string) getenv('WM_SMOKE_URL'), '/');
}
$mailpit = getenv('WM_MAILPIT_URL') ?: 'http://mailpit:8025';
$cookie = tempnam(sys_get_temp_dir(), 'wm-backup-cookie-');
$expectSteps = getenv('WM_BACKUP_EXPECT_STEPS');
$failures = [];
$jobId = null;
$archiveName = null;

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
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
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
    return is_array($data) ? $data : ['raw' => $response['body'], 'status' => $response['status']];
}

function mailCode(string $mailpit): ?string
{
    for ($attempt = 0; $attempt < 10; ++$attempt) {
        $messages = jsonRequest($mailpit . '/api/v1/messages');
        $list = $messages['messages'] ?? [];
        $id = is_array($list) && isset($list[0]['ID']) ? $list[0]['ID'] : null;
        if (is_string($id)) {
            $message = jsonRequest($mailpit . '/api/v1/message/' . rawurlencode($id));
            $text = ($message['Text'] ?? '') . ' ' . ($message['HTML'] ?? '');
            if (preg_match('/code de connexion[^0-9]{0,80}([0-9]{6})/i', strip_tags((string) $text), $match) === 1) {
                return $match[1];
            }
        }
        usleep(300000);
    }
    return null;
}

try {
    $session = jsonRequest($base . '/api.php?action=session', 'GET', null, [], $cookie);
    $csrf = $session['data']['csrf'] ?? null;
    if (!is_string($csrf) || strlen($csrf) !== 64) {
        throw new RuntimeException('Jeton CSRF absent.');
    }
    $password = getenv('WM_DEV_ADMIN_PASSWORD') ?: '';
    $login = jsonRequest($base . '/api.php', 'POST', [
        'action' => 'auth.login', 'username' => 'admin', 'password' => $password,
    ], ['X-CSRF-Token: ' . $csrf], $cookie);
    if (($login['data']['two_factor_required'] ?? false) !== true) {
        throw new RuntimeException('2FA non demandée.');
    }
    $code = mailCode($mailpit);
    if ($code === null) {
        throw new RuntimeException('Code 2FA introuvable dans Mailpit.');
    }
    $verify = jsonRequest($base . '/api.php', 'POST', [
        'action' => 'auth.verify', 'code' => $code,
    ], ['X-CSRF-Token: ' . $csrf], $cookie);
    if (($verify['data']['authenticated'] ?? false) !== true) {
        throw new RuntimeException('Code 2FA refusé.');
    }
    $csrf = is_string($verify['data']['csrf'] ?? null) ? $verify['data']['csrf'] : $csrf;

    $start = jsonRequest($base . '/api.php', 'POST', [
        'action' => 'backups.start', 'group' => 'site-demo',
    ], ['X-CSRF-Token: ' . $csrf], $cookie);
    $started = $start['data'] ?? null;
    if (!is_array($started) || !is_string($started['id'] ?? null)) {
        throw new RuntimeException('Démarrage refusé : ' . json_encode($start));
    }
    $jobId = $started['id'];
    $deadline = microtime(true) + (int) (getenv('WM_BACKUP_TIMEOUT') ?: 90);
    $job = $started;
    while (microtime(true) < $deadline) {
        $status = (string) ($job['status'] ?? '');
        if (in_array($status, ['succeeded', 'partial', 'failed', 'cancelled'], true)) {
            break;
        }
        usleep(300000);
        $poll = jsonRequest($base . '/api.php', 'POST', [
            'action' => 'backups.job', 'id' => $jobId,
        ], ['X-CSRF-Token: ' . $csrf], $cookie);
        $job = is_array($poll['data'] ?? null) ? $poll['data'] : $job;
    }

    $status = (string) ($job['status'] ?? '');
    if ($status !== 'succeeded') {
        $failures[] = 'Statut final inattendu : ' . $status . ($job['error'] ? ' — ' . $job['error'] : '');
    }
    $archive = $job['archive']['archive'] ?? null;
    if (!is_string($archive) || $archive === '') {
        $failures[] = 'Aucune archive publiée.';
    } else {
        $archiveName = $archive;
    }
    $messages = array_map(
        static fn (array $line): string => (string) ($line['message'] ?? ''),
        is_array($job['logs'] ?? null) ? $job['logs'] : [],
    );
    $hasStep = false;
    foreach ($messages as $message) {
        if (str_contains($message, 'reprise planifiée')) {
            $hasStep = true;
            break;
        }
    }
    if ($expectSteps === '1' && !$hasStep) {
        $failures[] = 'Aucune étape intermédiaire journalisée alors que single_step=false.';
    }
    if ($expectSteps === '0' && $hasStep) {
        $failures[] = 'Étapes intermédiaires inattendues alors que single_step=true.';
    }
} catch (Throwable $error) {
    $failures[] = 'Exception : ' . $error->getMessage();
} finally {
    @unlink($cookie);
}

if ($failures !== []) {
    fwrite(STDERR, "Échecs du test de sauvegarde :\n - " . implode("\n - ", $failures) . "\n");
    exit(1);
}

// Nettoyage des artefacts du test en développement.
$root = dirname(__DIR__, 2);
if (is_string($jobId)) {
    @unlink($root . '/var/jobs/' . $jobId . '.json');
    @unlink($root . '/var/jobs/' . $jobId . '.json.cancel');
    @unlink($root . '/var/jobs/logs/' . $jobId . '.jsonl');
}
if (is_string($archiveName)) {
    @unlink($root . '/var/backups/' . $archiveName);
    @unlink($root . '/var/backups/' . $archiveName . '.meta.json');
}

echo 'Test sauvegarde OK (étapes=' . ($expectSteps === null ? 'indifférent' : $expectSteps) . ").\n";
