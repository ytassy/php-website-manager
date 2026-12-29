<?php

declare(strict_types=1);

use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Backup\BackupRunner;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\Paths;
use WebsiteManager\Support\Version;

$root = dirname(__DIR__);
if (is_file($root . '/var/maintenance')) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Une mise à jour est en cours ; réessayez plus tard.\n");
        exit(1);
    }
    http_response_code(503);
    header('Retry-After: 120');
    header('Cache-Control: no-store, private');
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"MAINTENANCE","message":"Une mise à jour est en cours."}}';
    exit;
}
require $root . '/vendor/autoload.php';
$isCli = PHP_SAPI === 'cli';

/** @param mixed $value */
function out(mixed $value, bool $json = false): void
{
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        return;
    }
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            echo $key . ': ' . (is_scalar($item) || $item === null ? (string) $item : json_encode($item, JSON_UNESCAPED_SLASHES)) . "\n";
        }
        return;
    }
    echo (string) $value . "\n";
}

function runner(): BackupRunner
{
    global $root;
    $config = Configuration::fromFile($root . '/config/Configuration.php');
    Paths::ensure($config->dataDir(), $config->archiveDir());
    return new BackupRunner($config, new BackupConfiguration($config));
}

if ($isCli) {
    $args = array_slice($argv ?? [], 1);
    $options = [];
    foreach ($args as $arg) {
        if (!str_starts_with($arg, '--')) continue;
        $pair = substr($arg, 2);
        if (str_contains($pair, '=')) {
            [$key, $value] = explode('=', $pair, 2);
            $options[$key] = $value;
        } else {
            $options[$pair] = true;
        }
    }
    if (isset($options['version'])) { echo Version::CURRENT . "\n"; exit(0); }
    if (isset($options['help'])) {
        echo "Exécuteur de sauvegardes — PHP Website Manager\n";
        echo "  --group=<id>      Exécute un groupe\n";
        echo "  --groups=<id1,id2> Exécute une sélection\n";
        echo "  --pending         Exécute les tâches en attente (--group= pour restreindre)\n";
        echo "  --job=<uuid>      Exécute une tâche\n";
        echo "  --token=<jeton>   Jeton de la tâche (avec --job)\n";
        echo "  --list            Liste les groupes\n";
        echo "  --status=<uuid>   Affiche une tâche\n";
        exit(0);
    }
    try {
        $runner = runner();
        if (isset($options['list'])) { out($runner->enabledGroups()); exit(0); }
        if (isset($options['status']) && is_string($options['status'])) { out($runner->job($options['status']), true); exit(0); }
        if (isset($options['job']) && is_string($options['job'])) {
            $token = isset($options['token']) && is_string($options['token']) ? $options['token'] : null;
            $job = $runner->runJob($options['job'], $token, $token === null);
            out($job, true); exit(($job['status'] ?? '') === 'failed' ? 1 : 0);
        }
        if (isset($options['pending'])) {
            $count = 0;
            $pendingGroup = isset($options['group']) && is_string($options['group']) ? $options['group'] : null;
            while (($job = $runner->runPending($pendingGroup)) !== null && $count < 10) {
                out($job, true);
                ++$count;
                if (($job['status'] ?? '') === 'pending') break;
            }
            exit(0);
        }
        $groups = [];
        if (isset($options['group']) && is_string($options['group'])) $groups = [$options['group']];
        if (isset($options['groups']) && is_string($options['groups'])) $groups = array_values(array_filter(array_map('trim', explode(',', $options['groups']))));
        if ($groups === []) $groups = $runner->enabledGroups();
        foreach ($groups as $group) {
            $job = $runner->runGroup($group, 'cli');
            out($job, true);
            if (($job['status'] ?? '') === 'failed') exit(1);
        }
        exit(0);
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
}

// HTTP : uniquement avec un jeton de tâche ou un jeton worker.
@set_time_limit(0);
@ignore_user_abort(true);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$token = isset($_GET['token']) && is_string($_GET['token']) ? $_GET['token'] : (isset($_POST['token']) && is_string($_POST['token']) ? $_POST['token'] : '');
$jobId = isset($_GET['job']) && is_string($_GET['job']) ? $_GET['job'] : (isset($_POST['job']) && is_string($_POST['job']) ? $_POST['job'] : '');
$signature = isset($_GET['sig']) && is_string($_GET['sig']) ? $_GET['sig'] : '';
$expires = isset($_GET['exp']) && is_string($_GET['exp']) ? (int) $_GET['exp'] : 0;
$group = isset($_GET['group']) && is_string($_GET['group']) ? $_GET['group'] : null;
$groupsParam = isset($_GET['groups']) && is_string($_GET['groups']) ? $_GET['groups'] : '';
$pending = isset($_GET['pending']) && in_array((string) $_GET['pending'], ['1', 'true'], true);
$action = $pending ? 'pending' : 'run';
if ($token === '' && ($jobId === '' || $signature === '')) {
    http_response_code(404);
    out(['ok' => false, 'error' => 'Jeton requis.'], true);
    exit;
}
try {
    $runner = runner();
    if ($jobId !== '') {
        $job = $runner->runJob($jobId, $token !== '' ? $token : null, false, $signature !== '' ? $signature : null, $expires);
        out(['ok' => ($job['status'] ?? '') !== 'failed', 'job' => $job], true);
        exit(($job['status'] ?? '') === 'failed' ? 1 : 0);
    }
    if (!$runner->verifyWorkerToken($token, $group, $action)) {
        http_response_code(404);
        out(['ok' => false, 'error' => 'Jeton invalide.'], true);
        exit;
    }
    if ($pending) {
        $jobs = [];
        $count = 0;
        while (($job = $runner->runPending($group)) !== null && $count < 10) {
            $jobs[] = $job;
            ++$count;
            if (($job['status'] ?? '') === 'pending') break;
        }
        out(['ok' => true, 'jobs' => $jobs], true);
        exit(0);
    }
    $groups = $group !== null ? [$group] : ($groupsParam !== '' ? array_values(array_filter(array_map('trim', explode(',', $groupsParam)))) : $runner->enabledGroups());
    $results = [];
    // Chaque groupe sélectionné est mis en file puis déclenché. Une seule
    // sauvegarde s'exécute à la fois : les suivantes restent en attente et
    // sont lancées automatiquement à la fin de la précédente, au lieu de
    // renvoyer JOB_BUSY et d'abandonner les groupes restants.
    foreach ($groups as $item) $results[] = $runner->start($item, 'url');
    out(['ok' => true, 'jobs' => $results], true);
    exit(0);
} catch (BackupException $error) {
    http_response_code($error->getMessage() === 'JOB_BUSY' ? 409 : 404);
    out(['ok' => false, 'error' => $error->getMessage()], true);
    exit;
} catch (Throwable $error) {
    http_response_code(500);
    out(['ok' => false, 'error' => 'Erreur interne.'], true);
    exit;
}
