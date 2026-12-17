<?php
/**
 * Coquille HTML servie par PHP. Les données de démarrage sont un bloc JSON
 * non exécutable ; aucun script inline applicatif n'est autorisé.
 *
 * @var array{version:string,app_name:string,base_path:string,router_base:string,api_url:string,home_url:string,csrf:string,authenticated:bool,two_factor_required:bool,two_factor_method:?string,two_factor_hint:?string,two_factor_number:?string,email_hint:?string,must_change_password:bool,user:?array,dev:bool,vite_origin:string,timezone:string} $boot
 * @var list<string> $styles
 * @var list<string> $scripts
 * @var string $bootJson
 * @var string $nonce
 * @var string|null $assetError
 * @var \WebsiteManager\Config\Configuration $config
 */
$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?><!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#252D78">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $e($boot['app_name']) ?></title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?= $e($config->publicFile('favicon-32.png')) ?>">
    <link rel="icon" type="image/png" sizes="16x16" href="<?= $e($config->publicFile('favicon-16.png')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= $e($config->publicFile('apple-touch-icon.png')) ?>">
    <link rel="manifest" href="<?= $e($config->publicFile('site.webmanifest')) ?>">
    <link rel="preload" as="image" href="<?= $e($config->publicFile('brand/logo.webp')) ?>">
    <?php foreach ($styles as $style): ?>
    <link rel="stylesheet" href="<?= $e($style) ?>">
    <?php endforeach; ?>
    <script id="wm-bootstrap" type="application/json" nonce="<?= $e($nonce) ?>"><?= $bootJson ?></script>
    <?php foreach ($scripts as $script): ?>
    <script type="module" src="<?= $e($script) ?>"<?= $boot['dev'] ? ' crossorigin' : '' ?>></script>
    <?php endforeach; ?>
</head>
<body>
    <div id="app">
        <div class="boot-loading" role="status">
            <img src="<?= $e($config->publicFile('brand/logo.webp')) ?>" alt="" width="280">
            <p>Chargement de l'interface…</p>
        </div>
        <?php if ($assetError !== null): ?>
        <div class="boot-error" role="alert"><?= $e($assetError) ?></div>
        <?php endif; ?>
    </div>
    <noscript>
        <div class="boot-error" role="alert">
            JavaScript est nécessaire pour utiliser <?= $e($boot['app_name']) ?>.
        </div>
    </noscript>
</body>
</html>
