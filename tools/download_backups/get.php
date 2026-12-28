<?php

declare(strict_types=1);

/**
 * Télécharge les nouvelles sauvegardes locales de l'application.
 * PHP 8.3+ requis.
 */

require __DIR__ . '/lib.php';
require __DIR__ . '/lib_api.php';
require __DIR__ . '/lib_store.php';
require __DIR__ . '/lib_notify.php';

/** @param list<string> $argv
 *  @return array<string, mixed>
 */
function wm_cli_options(array $argv): array
{
    $options = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (in_array($arg, ['-h', '--help'], true)) {
            $options['help'] = true;
            continue;
        }
        if ($arg === '--dry-run') {
            $options['dry-run'] = true;
            continue;
        }
        if (!str_starts_with($arg, '--') || !str_contains($arg, '=')) {
            throw new RuntimeException('Option inconnue : ' . $arg);
        }
        [$key, $value] = explode('=', substr($arg, 2), 2);
        if (!in_array($key, ['config', 'keep', 'min-age-days'], true)) {
            throw new RuntimeException('Option inconnue : --' . $key);
        }
        if ($value === '' || isset($options[$key])) {
            throw new RuntimeException('Option invalide ou en double : --' . $key);
        }
        $options[$key] = $value;
    }
    return $options;
}

function wm_cli_usage(): string
{
    return <<<'TXT'
Usage : php get.php [options]
  --config=<chemin>       Configuration (défaut : conf.php dans ce dossier)
  --dry-run               Montre les actions sans écrire ni supprimer
  --keep=<N>              Conserve N archives récentes par groupe (0 = pas de suppression)
  --min-age-days=<J>      Ne supprime pas une archive de moins de J jours
  -h, --help              Affiche cette aide

TXT;
}

$exitCode = 0;
$lock = null;
$config = null;
$dryRun = true;
try {
    $options = wm_cli_options($argv ?? []);
    if (isset($options['help'])) {
        echo wm_cli_usage();
        exit(0);
    }
    $dryRun = isset($options['dry-run']);

    $configPath = isset($options['config'])
        ? (string) $options['config']
        : __DIR__ . '/conf.php';
    $realPath = realpath($configPath);
    if ($realPath !== false) {
        $configPath = $realPath;
    }
    $config = wm_conf_load($configPath);

    foreach (['keep' => 'keep', 'min-age-days' => 'min_age_days'] as $option => $key) {
        if (!isset($options[$option])) {
            continue;
        }
        $value = (string) $options[$option];
        if (preg_match('/\A[0-9]+\z/', $value) !== 1) {
            throw new RuntimeException('--' . $option . ' doit être un entier positif ou nul.');
        }
        $config[$key] = (int) $value;
    }

    if (!$dryRun) {
        wm_store_ensure_directory($config['destination']);
        $lock = @fopen($config['destination'] . DIRECTORY_SEPARATOR . '.sync.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Impossible d’ouvrir le verrou de synchronisation.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $lock = null;
            throw new RuntimeException('Une synchronisation est déjà en cours dans ce dossier.');
        }
    }

    wm_log(($dryRun ? 'Simulation' : 'Synchronisation') . ' vers ' . $config['destination']);
    if (!$dryRun) {
        $cleaned = wm_store_cleanup_temporary($config['destination']);
        if ($cleaned !== []) {
            wm_log('Nettoyage : ' . count($cleaned) . ' fichier(s) temporaire(s) supprimé(s).');
        }
    }
    $archives = wm_api_list($config);
    $selected = array_values(array_filter(
        $archives,
        static fn (array $archive): bool => wm_groups_allowed($config['groups'], $archive['group']),
    ));
    usort($selected, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));
    if ($selected === []) {
        wm_log('Aucune archive distante disponible pour les groupes configurés.');
    }

    // Rétention : N archives les plus récentes par groupe, parmi les archives
    // locales et distantes. Une archive ancienne encore proposée par le
    // serveur mais sortie de cette sélection n'est pas retéléchargée.
    $retained = [];
    if ($config['keep'] > 0) {
        $localNames = wm_store_local_names($config['destination']);
        $remoteNames = [];
        foreach ($selected as $archive) {
            if ($archive['group'] !== null) {
                $remoteNames[$archive['group']][] = $archive['name'];
            }
        }
        $groups = [];
        foreach (array_keys($localNames + $remoteNames) as $group) {
            if (wm_groups_allowed($config['groups'], $group)) {
                $groups[$group] = true;
            }
        }
        foreach (array_keys($groups) as $group) {
            $names = array_values(array_unique(array_merge(
                $localNames[$group] ?? [],
                $remoteNames[$group] ?? [],
            )));
            rsort($names, SORT_STRING);
            $retained[$group] = array_fill_keys(array_slice($names, 0, $config['keep']), true);
        }
    }

    $downloaded = 0;
    $sidecars = 0;
    $upToDate = 0;
    $skippedRetention = 0;
    $errors = [];
    foreach ($selected as $archive) {
        if ($config['keep'] > 0 && $archive['group'] !== null
            && !isset($retained[$archive['group']][$archive['name']])) {
            ++$skippedRetention;
            wm_log(($dryRun ? 'Ignorerait' : 'Ignorée') . ' (rétention locale) : ' . $archive['name']);
            continue;
        }
        try {
            $result = wm_store_sync_one($archive, $config, $dryRun);
            if ($result['sidecar']) {
                ++$sidecars;
                wm_log(($dryRun ? 'Sidecar à télécharger : ' : 'Sidecar téléchargé : ') . $archive['name']);
            }
            if ($result['archive']) {
                ++$downloaded;
                wm_log(
                    ($dryRun ? 'Archive à télécharger : ' : 'Archive téléchargée : ')
                    . $archive['name'] . ' (' . wm_format_bytes($archive['size']) . ')',
                );
            }
            if (!$result['sidecar'] && !$result['archive']) {
                ++$upToDate;
            }
        } catch (Throwable $error) {
            $errors[] = $archive['name'] . ' : ' . $error->getMessage();
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Échec ' . $archive['name'] . ' : ' . $error->getMessage() . "\n");
        }
    }

    $removed = [];
    if ($errors !== []) {
        fwrite(STDERR, "Suppression roulante ignorée en raison d’erreurs de téléchargement.\n");
        $exitCode = 1;
        if (!$dryRun && $config !== null && wm_notify_is_configured($config)) {
            $details = implode(' ; ', array_slice($errors, 0, 5));
            if (count($errors) > 5) {
                $details .= ' ; …';
            }
            wm_notify_dispatch(
                $config,
                true,
                wm_notify_failure_message(
                    $config['destination'],
                    count($errors) . ' archive(s) en erreur : ' . $details,
                ),
            );
        }
    } elseif ($config['keep'] > 0) {
        $removed = wm_store_prune($config, $dryRun, $retained);
        foreach ($removed as $name) {
            wm_log(($dryRun ? 'Supprimerait : ' : 'Supprimée : ') . $name);
        }
    }

    wm_log(sprintf(
        '%s : %d archive(s), %d sidecar(s), %d à jour, %d ignorée(s), %d supprimée(s).',
        $dryRun ? 'Simulation terminée' : 'Synchronisation terminée',
        $downloaded,
        $sidecars,
        $upToDate,
        $skippedRetention,
        count($removed),
    ));
    if ($exitCode === 0 && !$dryRun && $config !== null && wm_notify_is_configured($config)) {
        wm_notify_dispatch(
            $config,
            false,
            wm_notify_success_message($config['destination'], [
                'downloaded' => $downloaded,
                'sidecars' => $sidecars,
                'up_to_date' => $upToDate,
                'skipped' => $skippedRetention,
                'removed' => count($removed),
            ]),
        );
    }
} catch (Throwable $error) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] Erreur : ' . $error->getMessage() . "\n");
    $exitCode = 1;
    if ($config !== null && !$dryRun && wm_notify_is_configured($config)) {
        wm_notify_dispatch(
            $config,
            true,
            wm_notify_failure_message((string) $config['destination'], $error->getMessage()),
        );
    }
}

if (is_resource($lock)) {
    flock($lock, LOCK_UN);
    fclose($lock);
}
exit($exitCode);
