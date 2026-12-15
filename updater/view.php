<?php
/**
 * Interface de procédure de l'utilitaire de mise à jour.
 *
 * @var array<string, mixed> $data
 */
if (!defined('WM_UPDATER_VIEW')) {
    http_response_code(404);
    exit;
}

$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$formatBytes = static function (int $bytes): string {
    if ($bytes <= 0) {
        return '—';
    }
    if ($bytes < 1024) {
        return $bytes . ' o';
    }
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, 1, ',', ' ') . ' Ko';
    }

    return number_format($bytes / 1048576, 1, ',', ' ') . ' Mo';
};

$status = (string) $data['status'];
$currentStep = (int) $data['step'];
$done = $status === 'done';
$error = is_string($data['error'] ?? null) ? $data['error'] : null;
$shaExpected = (string) $data['sha_expected'];
$shaComputed = (string) $data['sha_computed'];
$shaMatch = $shaExpected !== '' && $shaComputed !== '' && hash_equals($shaExpected, $shaComputed);
$removals = is_array($data['removals']) ? $data['removals'] : [];
$removalWarnings = is_array($data['removals_warnings']) ? $data['removals_warnings'] : [];
$removalRemoved = is_array($data['removals_removed']) ? $data['removals_removed'] : [];
$removalFailed = is_array($data['removals_failed']) ? $data['removals_failed'] : [];
$warnings = is_array($data['warnings']) ? $data['warnings'] : [];
$backupDirs = is_array($data['backup']['dirs'] ?? null) ? $data['backup']['dirs'] : [];
$extract = is_array($data['extract']) ? $data['extract'] : ['index' => 0, 'total' => 0];

$stepClasses = [];
$stepStates = [
    'is-done' => 'Terminé',
    'is-current' => 'En cours',
    'is-pending' => 'À faire',
    'is-error' => 'Erreur',
];
foreach ($data['steps'] as $number => $label) {
    if ($done || $number < $currentStep) {
        $class = 'is-done';
    } elseif ($number === $currentStep) {
        $class = $status === 'error' ? 'is-error' : 'is-current';
    } else {
        $class = 'is-pending';
    }
    $stepClasses[$number] = $class;
}

$mode = null;
$buttonLabel = '';
if ($status === 'error') {
    $mode = 'retry';
    $buttonLabel = 'Réessayer';
} elseif (!$done) {
    if ($status === 'paused' || $currentStep >= 3) {
        $mode = 'apply';
        $buttonLabel = 'Appliquer la mise à jour';
    } elseif ($status === 'running') {
        $mode = 'continue';
        $buttonLabel = 'Continuer';
    } else {
        $mode = 'start';
        $buttonLabel = 'Démarrer la mise à jour';
    }
}

$extractIndex = is_int($extract['index'] ?? null) ? $extract['index'] : 0;
$extractTotal = is_int($extract['total'] ?? null) ? $extract['total'] : 0;
$showProgress = $status === 'running' || ($currentStep === 2 && $extractTotal > 0);
$percent = $extractTotal > 0 ? (int) min(100, round($extractIndex / $extractTotal * 100)) : 0;
$stateJson = json_encode(
    ['status' => $status, 'step' => $currentStep],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES,
);
?><!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#252D78">
    <meta name="robots" content="noindex, nofollow">
    <title>Mise à jour — <?= $e((string) $data['app_name']) ?></title>
    <link rel="icon" type="image/png" sizes="32x32" href="../favicon-32.png">
    <link rel="stylesheet" href="style.css">
</head>
<body>
<main class="wrap">
    <header class="head">
        <div class="head__brand">
            <img src="../brand/logo.webp" alt="" width="200" height="100">
            <div>
                <p class="eyebrow">Utilitaire autonome</p>
                <h1>Mise à jour</h1>
            </div>
        </div>
        <a class="link" href="<?= $e((string) $data['dashboard_url']) ?>">Retour au tableau de bord</a>
    </header>

    <p class="lead">
        <?= $e((string) $data['app_name']) ?> —
        version installée <strong><?= $e((string) $data['current']) ?></strong>,
        cible <strong><?= $e((string) $data['release']['version']) ?></strong>.
    </p>

    <section class="card">
        <div class="summary">
            <div>
                <span class="label">Dépôt</span>
                <?php if ((string) $data['repository'] !== ''): ?>
                <a href="<?= $e((string) $data['repository']) ?>" target="_blank" rel="noopener noreferrer"><?= $e((string) $data['repository']) ?></a>
                <?php else: ?>
                <span>—</span>
                <?php endif; ?>
            </div>
            <div>
                <span class="label">Release</span>
                <?php if ((string) $data['release']['html_url'] !== ''): ?>
                <a href="<?= $e((string) $data['release']['html_url']) ?>" target="_blank" rel="noopener noreferrer">Notes de version</a>
                <?php else: ?>
                <span>—</span>
                <?php endif; ?>
            </div>
            <div>
                <span class="label">Archive</span>
                <span><?= $e((string) $data['release']['asset']['name']) ?></span>
            </div>
            <div>
                <span class="label">Taille</span>
                <span><?= $e($formatBytes((int) $data['release']['asset']['size'])) ?></span>
            </div>
        </div>
    </section>

    <section class="card">
        <h2>Intégrité</h2>
        <p class="label">SHA-256 attendu (release GitHub)</p>
        <code class="sha"><?= $e($shaExpected !== '' ? $shaExpected : 'indisponible') ?></code>

        <?php if ($shaComputed !== ''): ?>
        <p class="label">SHA-256 calculé</p>
        <code class="sha"><?= $e($shaComputed) ?></code>
        <p>
            <?php if ($shaMatch): ?>
            <span class="badge badge--ok">Identique</span>
            <?php else: ?>
            <span class="badge badge--bad">Différent — ne pas appliquer</span>
            <?php endif; ?>
        </p>
        <?php else: ?>
        <p class="muted small">Le SHA-256 calculé s’affichera après le téléchargement.</p>
        <?php endif; ?>

        <p class="hint">
            Comparez manuellement le SHA attendu avec la page de la release GitHub
            avant d’appliquer l’étape 3.
        </p>
    </section>

    <section class="card">
        <h2>Procédure</h2>
        <ol class="steps">
            <?php foreach ($data['steps'] as $number => $label): ?>
            <li class="step <?= $e($stepClasses[$number]) ?>">
                <span class="step__num"><?= (int) $number ?></span>
                <span class="step__label"><?= $e((string) $label) ?></span>
                <span class="step__state"><?= $e($stepStates[$stepClasses[$number]]) ?></span>
            </li>
            <?php endforeach; ?>
        </ol>

        <div id="wm-progress" class="progress"<?= $showProgress ? '' : ' hidden' ?>>
            <div class="progress__bar" id="wm-progress-bar" style="width: <?= $percent ?>%" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $percent ?>"></div>
        </div>
        <p id="wm-progress-text" class="muted small">
            <?= $showProgress ? $e($extractIndex . ' / ' . $extractTotal . ' fichiers') : 'En attente de votre action.' ?>
        </p>

        <?php if ($status === 'error'): ?>
        <div class="alert alert--danger" role="alert">
            <strong>La mise à jour a échoué.</strong>
            <p><?= $e($error ?? 'Erreur inconnue.') ?></p>
            <?php if ($backupDirs !== []): ?>
            <p>Les anciens dossiers sont conservés :</p>
            <ul class="list">
                <?php foreach ($backupDirs as $directory): ?>
                <?php if (is_string($directory)): ?>
                <li><code><?= $e($directory) ?></code></li>
                <?php endif; ?>
                <?php endforeach; ?>
            </ul>
            <p class="small">Ils permettent une restauration manuelle par FTP si nécessaire.</p>
            <?php endif; ?>
        </div>
        <?php elseif ($done): ?>
        <div class="alert alert--success" role="status">
            <strong>Mise à jour terminée.</strong>
            <p>La nouvelle version est installée. Le dossier temporaire peut être supprimé depuis le tableau de bord.</p>
        </div>
        <?php else: ?>
        <div class="alert alert--warning" role="alert">
            <strong>Étapes 3 à 5 destructives.</strong>
            <p>
                Les anciens dossiers de code seront conservés jusqu’à la clôture.
                Ne fermez pas cette page pendant l’application ; en cas d’interruption,
                rechargez-la pour reprendre à l’étape courante.
            </p>
        </div>
        <?php endif; ?>

        <div id="wm-action-error" class="alert alert--danger" role="alert" hidden>
            <span id="wm-action-error-text"></span>
        </div>

        <div class="actions">
            <?php if ($mode !== null): ?>
            <button id="wm-action" type="button" class="button button--primary" data-mode="<?= $e($mode) ?>">
                <?= $e($buttonLabel) ?>
            </button>
            <?php endif; ?>
            <a class="button button--secondary" href="<?= $e((string) $data['dashboard_url']) ?>">Tableau de bord</a>
        </div>
    </section>

    <section class="card">
        <h2>Suppressions prévues</h2>
        <?php if ($removals === [] && $currentStep < 3): ?>
        <p class="muted">La liste sera affichée après la décompression (étape 2).</p>
        <?php elseif ($removals === []): ?>
        <p class="muted">Aucune suppression prévue par cette release.</p>
        <?php else: ?>
        <p>Les chemins suivants seront supprimés à l’étape 3 :</p>
        <ul class="list">
            <?php foreach ($removals as $removal): ?>
            <?php if (is_string($removal)): ?>
            <li><code><?= $e($removal) ?></code></li>
            <?php endif; ?>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <?php if ($removalWarnings !== []): ?>
        <div class="alert alert--warning">
            <strong>Entrées ignorées</strong>
            <ul class="list">
                <?php foreach ($removalWarnings as $warning): ?>
                <?php if (is_string($warning)): ?>
                <li><?= $e($warning) ?></li>
                <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <?php if ($removalRemoved !== []): ?>
        <details>
            <summary><?= count($removalRemoved) ?> suppression(s) effectuée(s)</summary>
            <ul class="list">
                <?php foreach ($removalRemoved as $removal): ?>
                <?php if (is_string($removal)): ?>
                <li><code><?= $e($removal) ?></code></li>
                <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </details>
        <?php endif; ?>

        <?php if ($removalFailed !== []): ?>
        <div class="alert alert--danger">
            <strong>Suppressions en échec</strong>
            <ul class="list">
                <?php foreach ($removalFailed as $failure): ?>
                <?php if (is_string($failure)): ?>
                <li><?= $e($failure) ?></li>
                <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>
    </section>

    <?php if ($warnings !== []): ?>
    <section class="card">
        <h2>Avertissements</h2>
        <ul class="list">
            <?php foreach ($warnings as $warning): ?>
            <?php if (is_string($warning)): ?>
            <li><?= $e($warning) ?></li>
            <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>

    <?php if (is_array($data['log']) && $data['log'] !== []): ?>
    <section class="card">
        <details>
            <summary>Journal des opérations</summary>
            <ul class="list list--log">
                <?php foreach ($data['log'] as $entry): ?>
                <?php if (is_array($entry)): ?>
                <li>
                    <span class="muted"><?= $e((string) ($entry['ts'] ?? '')) ?></span>
                    <strong><?= $e((string) ($entry['level'] ?? '')) ?></strong>
                    <?= $e((string) ($entry['message'] ?? '')) ?>
                </li>
                <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </details>
    </section>
    <?php endif; ?>

    <footer class="footer">
        PHP Website Manager — mise à jour <?= $e((string) $data['release']['version']) ?> — utilitaire autonome
    </footer>
</main>

<script id="wm-updater-state" type="application/json"><?= $stateJson ?></script>
<script src="app.js" defer></script>
</body>
</html>
