<?php

declare(strict_types=1);

$root = dirname(__DIR__);
if (is_file($root . '/var/maintenance')) {
    http_response_code(503);
    header('Retry-After: 120');
    header('Cache-Control: no-store, private');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Mise à jour en cours</title><body style="margin:0;font-family:system-ui,sans-serif;background:#f6f7fb;color:#1e2550">'
        . '<main style="max-width:560px;margin:12vh auto;padding:2rem;background:#fff;border:1px solid #dee2e6;border-radius:12px">'
        . '<p style="margin:0;color:#1b6a8f;font-size:.75rem;font-weight:700;letter-spacing:.08em;text-transform:uppercase">PHP Website Manager</p>'
        . '<h1 style="margin:.4rem 0 .8rem;color:#252d78;font-size:1.5rem">Mise à jour en cours</h1>'
        . '<p style="margin:0;color:#6c757d">L’application est momentanément indisponible. Rechargez cette page dans quelques instants.</p>'
        . '</main></body></html>';
    exit;
}
require $root . '/vendor/autoload.php';

use WebsiteManager\Support\AssetManifest;
use WebsiteManager\Http\Request;
use WebsiteManager\Kernel;
use WebsiteManager\Security\SecurityHeaders;

$request = Request::fromGlobals();
try {
    $context = Kernel::boot($root, $request);
} catch (Throwable $error) {
    Kernel::fail($root, 'web', $error);
}

$config = $context->config;
$nonce = base64_encode(random_bytes(18));
SecurityHeaders::send($config, $config->isDev(), $nonce);

$account = $context->auth->currentAccount();
$pending = $context->session->pendingTwoFactor();
$boot = [
    'version' => $config->version(),
    'app_name' => $config->appName(),
    'base_path' => $config->basePath(),
    'router_base' => $config->routerBase(),
    'api_url' => $config->basePath() . '/api.php',
    'home_url' => $config->basePath() . '/',
    'csrf' => $context->csrf->token(),
    'authenticated' => $account !== null,
    'two_factor_required' => $pending !== null,
    'two_factor_method' => $pending['method'] ?? null,
    'two_factor_hint' => $pending['hint'] ?? null,
    'two_factor_number' => $pending['number'] ?? null,
    'email_hint' => $pending['hint'] ?? null,
    'must_change_password' => $account === null ? false : $account->mustChangePassword,
    'user' => $account?->sanitized(),
    'dev' => $config->isDev(),
    'vite_origin' => $config->devViteOrigin(),
    'timezone' => $config->timezone(),
];

$styles = [];
$scripts = [];
$assetError = null;

if ($config->isDev()) {
    $vite = $config->devViteOrigin();
    $scripts = [$vite . '/@vite/client', $vite . '/src/main.js'];
} else {
    try {
        $manifest = new AssetManifest(
            $root . '/public/assets/.vite/manifest.json',
            $config->basePath(),
            $config->version(),
        );
        $entry = $manifest->entry();
        $styles = $entry['css'];
        $scripts = $entry['js'];
    } catch (Throwable $error) {
        $context->logger->error('Manifeste Vite introuvable ou invalide.', ['error' => get_class($error)]);
        $assetError = 'L\'interface n\'est pas compilée. Exécutez le build des assets.';
        http_response_code(500);
    }
}

$bootJson = json_encode($boot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
require $root . '/resources/templates/app.php';
