<?php

declare(strict_types=1);

$root = dirname(__DIR__);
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
    'email_hint' => $pending['email_hint'] ?? null,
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
        $manifest = new AssetManifest($root . '/public/assets/.vite/manifest.json', $config->basePath());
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
