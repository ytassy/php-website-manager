<?php

declare(strict_types=1);

use WebsiteManager\Support\Version;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "Not found\n";
    exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';

$options = $argv ?? [];
if (in_array('--version', $options, true)) {
    echo Version::CURRENT . "\n";
    exit(0);
}
if (in_array('--help', $options, true) || in_array('-h', $options, true)) {
    echo "Exécuteur de tâches — PHP Website Manager\n";
    echo "Les sauvegardes seront disponibles au lot 5.\n";
    echo "Options à venir : --group=, --groups=, --pending, --job=, --list, --status=.\n";
    exit(0);
}

echo "Aucune tâche de sauvegarde n'est encore disponible (lot 5).\n";
exit(0);
