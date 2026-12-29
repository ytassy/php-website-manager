<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/**
 * Décomposition de la progression d'une tâche de sauvegarde par phase.
 *
 * Les phases et leurs plages reprennent celles de BackupArchiveBuilder. La
 * progression locale est déduite du pourcentage global : elle est recalculée
 * à chaque lecture, sans champ supplémentaire à persister dans la tâche.
 */
final class BackupProgress
{
    /**
     * Phases ordonnées et plage correspondante dans la progression globale
     * (0 à 1). Les phases atomiques n'affichent 100 % qu'une fois terminées.
     *
     * @var array<string, array{label:string,start:float,end:float}>
     */
    private const PHASES = [
        'preflight' => ['label' => 'Préparation', 'start' => 0.0, 'end' => 0.0],
        'plan' => ['label' => 'Analyse des sources', 'start' => 0.0, 'end' => 0.10],
        'collect' => ['label' => 'Collecte', 'start' => 0.10, 'end' => 0.80],
        'verify' => ['label' => 'Vérification stricte', 'start' => 0.80, 'end' => 0.81],
        'seal' => ['label' => 'Préparation de l’archive', 'start' => 0.81, 'end' => 0.82],
        'encrypt' => ['label' => 'Chiffrement', 'start' => 0.82, 'end' => 0.88],
        'hash' => ['label' => 'Calcul de l’empreinte', 'start' => 0.88, 'end' => 0.89],
        'publish' => ['label' => 'Publication', 'start' => 0.89, 'end' => 0.90],
        'upload' => ['label' => 'Envoi S3', 'start' => 0.90, 'end' => 0.99],
    ];

    private const ATOMIC_PHASES = ['preflight', 'seal', 'publish'];

    /**
     * @param array<string, mixed> $job
     * @param array{encryption?:bool,upload?:bool} $options
     * @return array<string, mixed>
     */
    public function attach(array $job, array $options = []): array
    {
        $job['phases'] = $this->phases($job, $options);
        return $job;
    }

    /**
     * @param array<string, mixed> $job
     * @param array{encryption?:bool,upload?:bool} $options
     * @return list<array{id:string,label:string,status:string,progress:float}>
     */
    public function phases(array $job, array $options = []): array
    {
        $definitions = self::PHASES;
        // Comme la tâche de déchiffrement à la restauration, les phases sans
        // objet (chiffrement désactivé, S3 non configuré) sont masquées.
        if (!(bool) ($options['encryption'] ?? false)) {
            unset($definitions['encrypt']);
        }
        if (!(bool) ($options['upload'] ?? false)) {
            unset($definitions['upload']);
        }

        $phase = (string) ($job['phase'] ?? '');
        $status = (string) ($job['status'] ?? 'pending');
        $percent = max(0.0, min(1.0, ((float) ($job['progress']['percent'] ?? 0)) / 100));
        $ids = array_keys($definitions);
        $finished = in_array($status, ['succeeded', 'partial'], true) || $phase === 'done';
        $failed = $status === 'failed' || $phase === 'failed';
        $cancelled = $status === 'cancelled' || $phase === 'cancelled';
        $current = array_search($phase, $ids, true);

        if ($finished) {
            $current = count($ids);
        } elseif ($current === false) {
            if ($failed || $cancelled || $percent > 0.0) {
                // Phase perdue (échec, annulation) ou état ancien : retrouver
                // la phase correspondant au pourcentage global.
                $current = $this->phaseIndexAt($definitions, $percent);
                if (($failed || $cancelled) && $current >= count($ids)) {
                    $current = max(0, count($ids) - 1);
                }
            } else {
                $current = -1;
            }
        }

        $phases = [];
        $position = 0;
        foreach ($definitions as $id => $definition) {
            if ($finished || $position < $current) {
                $phaseStatus = 'done';
                $progress = 1.0;
            } elseif ($position > $current) {
                $phaseStatus = 'pending';
                $progress = 0.0;
            } else {
                $progress = in_array($id, self::ATOMIC_PHASES, true)
                    ? 0.0
                    : self::fraction($percent, $definition);
                if ($cancelled) {
                    $phaseStatus = 'cancelled';
                } elseif ($failed) {
                    $phaseStatus = 'failed';
                } elseif ($status === 'running') {
                    $phaseStatus = 'running';
                } else {
                    $phaseStatus = 'pending';
                }
            }
            $phases[] = [
                'id' => $id,
                'label' => $definition['label'],
                'status' => $phaseStatus,
                'progress' => round($progress, 4),
            ];
            ++$position;
        }
        return $phases;
    }

    /**
     * @param array<string, array{label:string,start:float,end:float}> $definitions
     */
    private function phaseIndexAt(array $definitions, float $percent): int
    {
        if ($percent <= 0.0) {
            return 0;
        }
        $position = 0;
        foreach ($definitions as $definition) {
            if ($definition['end'] > $definition['start'] && $percent < $definition['end']) {
                return $position;
            }
            ++$position;
        }
        return $position;
    }

    /**
     * @param array{label:string,start:float,end:float} $definition
     */
    private static function fraction(float $percent, array $definition): float
    {
        $range = $definition['end'] - $definition['start'];
        if ($range <= 0.0) {
            return 0.0;
        }
        return max(0.0, min(1.0, ($percent - $definition['start']) / $range));
    }
}
