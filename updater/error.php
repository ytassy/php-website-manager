<?php
/**
 * Page d'erreur minimale de l'utilitaire de mise à jour.
 *
 * @var int $status
 * @var string $message
 * @var string $dashboardUrl
 */
if (!defined('WM_UPDATER_ERROR')) {
    http_response_code(404);
    exit;
}
$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?><!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Mise à jour — erreur</title>
    <link rel="icon" type="image/png" sizes="32x32" href="../favicon-32.png">
    <link rel="stylesheet" href="style.css">
</head>
<body>
<main class="wrap">
    <header class="head">
        <div>
            <p class="eyebrow">Mise à jour</p>
            <h1>Utilitaire indisponible</h1>
        </div>
    </header>

    <section class="card">
        <div class="alert alert--danger" role="alert">
            <strong>Impossible d’ouvrir l’utilitaire.</strong>
            <p><?= $e($message) ?></p>
        </div>
        <p class="muted">
            Si une mise à jour est déjà en cours, rouvrez le lien fourni par le
            tableau de bord. Sinon, préparez-la à nouveau depuis le tableau de bord.
        </p>
        <a class="button button--primary" href="<?= $e($dashboardUrl) ?>">Retour au tableau de bord</a>
    </section>

    <footer class="footer">
        PHP Website Manager — code <?= $e((string) $status) ?>
    </footer>
</main>
</body>
</html>
