<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\JsonLineWriter;
use WebsiteManager\Support\Paths;

/** État, verrous et journaux des tâches de sauvegarde. */
final class BackupJobStore
{
    /**
     * Un heartbeat plus vieux que ce délai ne suffit pas à déclarer la tâche
     * interrompue : on vérifie d'abord que le verrou global est libre. Un gros
     * export de base peut rester longtemps sans écrire de heartbeat.
     */
    private const HEARTBEAT_TIMEOUT_SECONDS = 300;

    /** Statuts d'une tâche terminée pouvant être purgée. */
    private const TERMINAL_STATUSES = ['succeeded', 'partial', 'failed', 'cancelled', 'interrupted'];

    private readonly string $jobsDir;
    private readonly string $logsDir;
    private readonly string $locksDir;
    private readonly JsonLineWriter $writer;
    private readonly int $maxLogBytes;

    public function __construct(private readonly string $dataDir, int $maxLogBytes = 0)
    {
        $this->jobsDir = $dataDir . DIRECTORY_SEPARATOR . 'jobs';
        $this->logsDir = $this->jobsDir . DIRECTORY_SEPARATOR . 'logs';
        $this->locksDir = $dataDir . DIRECTORY_SEPARATOR . 'locks';
        $this->maxLogBytes = max(0, $maxLogBytes);
        Paths::directory($this->jobsDir);
        Paths::directory($this->logsDir);
        Paths::directory($this->locksDir);
        $this->writer = new JsonLineWriter($this->logsDir);
    }

    /** @return array<string, mixed> */
    public function create(string $groupId, string $trigger): array
    {
        $id = self::uuid();
        $token = bin2hex(random_bytes(24));
        $now = gmdate('c');
        $job = [
            'id' => $id,
            'type' => 'backup',
            'group' => $groupId,
            'trigger' => $trigger,
            'status' => 'pending',
            'phase' => 'queued',
            'progress' => ['percent' => 0, 'bytes_done' => 0, 'items_done' => 0, 'items_total' => 0],
            'created_at' => $now,
            'started_at' => null,
            'finished_at' => null,
            'heartbeat_at' => null,
            'archive' => null,
            'error' => null,
            'warnings' => [],
            'token_hash' => hash('sha256', $token),
            'token_expires_at' => gmdate('c', time() + 900),
        ];
        $this->write($job);
        $this->appendLog($id, 'info', 'Tâche créée.', ['trigger' => $trigger, 'group' => $groupId]);
        return $job + ['token' => $token];
    }

    /** @param array<string, mixed> $job */
    public function write(array $job): void
    {
        $id = (string) ($job['id'] ?? '');
        if ($id === '') {
            throw new BackupException('Tâche sans identifiant.');
        }
        // L'état d'une tâche n'a pas besoin d'être fsyncé : une écriture
        // atomique (rename) suffit et évite un fsync coûteux à chaque heartbeat.
        JsonFile::write($this->path($id), $job, 0600, false);
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        return $this->refreshRunning($this->readJob($id));
    }

    /**
     * Lecture brute, sans transition d'état (utilisée avant autorisation).
     *
     * @return array<string, mixed>
     */
    private function readJob(string $id): array
    {
        $path = $this->path($id);
        if (!is_file($path)) {
            throw new BackupException('Tâche introuvable.');
        }
        return JsonFile::read($path, 1048576);
    }

    /** @return list<array<string, mixed>> */
    public function list(int $limit = 30): array
    {
        $jobs = [];
        foreach (glob($this->jobsDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $path) {
            try {
                $jobs[] = $this->refreshRunning(JsonFile::read($path, 1048576));
            } catch (\Throwable) {
                continue;
            }
        }
        usort($jobs, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        return array_slice($jobs, 0, $limit);
    }

    /**
     * Applique la rétention aux tâches terminées (âge et nombre), sans jamais
     * toucher aux tâches pending/running. Supprime aussi leur journal, leur
     * marqueur d'annulation et les journaux orphelins.
     *
     * @param int $maxAgeDays 0 désactive le critère d'âge.
     * @param int $maxJobs 0 désactive le critère de nombre.
     * @return array{ids: list<string>, logs: int}
     */
    public function prune(int $maxAgeDays, int $maxJobs): array
    {
        $entries = $this->terminalEntries();
        $selected = [];
        if ($maxAgeDays > 0) {
            $cutoff = time() - ($maxAgeDays * 86400);
            foreach ($entries as $entry) {
                if ($entry['time'] !== null && $entry['time'] < $cutoff) {
                    $selected[$entry['id']] = $entry;
                }
            }
        }
        if ($maxJobs > 0) {
            $remaining = [];
            foreach ($entries as $entry) {
                if (!isset($selected[$entry['id']])) $remaining[] = $entry;
            }
            usort($remaining, static fn (array $a, array $b): int => ($b['time'] ?? 0) <=> ($a['time'] ?? 0));
            foreach (array_slice($remaining, $maxJobs) as $entry) {
                $selected[$entry['id']] = $entry;
            }
        }
        return $this->deleteEntries(array_values($selected));
    }

    /**
     * Purge manuelle de toutes les tâches terminées, en conservant les tâches
     * pending/running.
     *
     * @return array{ids: list<string>, logs: int}
     */
    public function purgeTerminal(): array
    {
        return $this->deleteEntries($this->terminalEntries());
    }

    /** @return array<string, mixed>|null */
    public function findPending(?string $group = null): ?array
    {
        foreach (array_reverse($this->list(100)) as $job) {
            if (($job['status'] ?? '') !== 'pending') {
                continue;
            }
            if ($group !== null && (string) ($job['group'] ?? '') !== $group) {
                continue;
            }
            return $job;
        }
        return null;
    }

    /** @param array<string, mixed> $context */
    public function appendLog(string $id, string $level, string $message, array $context = []): void
    {
        $record = ['ts' => gmdate('c'), 'level' => $level, 'message' => $message];
        if ($context !== []) $record['context'] = $context;
        $this->writer->append($id . '.jsonl', $record);
        if ($this->maxLogBytes > 0) $this->trimLog($id . '.jsonl');
    }

    /** @return list<array<string, mixed>> */
    public function logs(string $id, int $limit = 100): array
    {
        $path = $this->logsDir . DIRECTORY_SEPARATOR . $id . '.jsonl';
        if (!is_file($path) || is_link($path)) return [];
        // Ne lire que la fin du journal : il grossit pendant la sauvegarde.
        $size = @filesize($path);
        $handle = @fopen($path, 'rb');
        if ($handle === false) return [];
        try {
            $start = is_int($size) && $size > 131072 ? $size - 131072 : 0;
            if ($start > 0) fseek($handle, $start);
            $contents = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
        if (!is_string($contents) || $contents === '') return [];
        $lines = explode("\n", $contents);
        if ($start > 0) array_shift($lines);
        $lines = array_values(array_filter($lines, static fn (string $line): bool => $line !== ''));
        $lines = array_slice($lines, -$limit);
        $result = [];
        foreach ($lines as $line) {
            $data = json_decode($line, true);
            if (is_array($data)) $result[] = $data;
        }
        return $result;
    }

    public function requestCancel(string $id): void
    {
        $path = $this->cancelPath($id);
        @file_put_contents($path, gmdate('c'));
        @chmod($path, 0600);
    }

    public function isCancelRequested(string $id): bool
    {
        return is_file($this->cancelPath($id));
    }

    public function clearCancel(string $id): void
    {
        @unlink($this->cancelPath($id));
    }

    /**
     * @return list<array{id: string, path: string, time: ?int}>
     */
    private function terminalEntries(): array
    {
        $entries = [];
        foreach (glob($this->jobsDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $path) {
            if (is_link($path) || !is_file($path)) continue;
            try {
                $job = $this->refreshRunning(JsonFile::read($path, 1048576));
            } catch (\Throwable) {
                continue;
            }
            $status = (string) ($job['status'] ?? '');
            if (!in_array($status, self::TERMINAL_STATUSES, true)) continue;
            $id = (string) ($job['id'] ?? '');
            if ($id === '' || basename($path) !== $id . '.json') continue;
            $entries[] = ['id' => $id, 'path' => $path, 'time' => $this->timestampOf($job)];
        }
        return $entries;
    }

    /** @param array<string, mixed> $job */
    private function timestampOf(array $job): ?int
    {
        foreach (['finished_at', 'heartbeat_at', 'created_at'] as $field) {
            $raw = $job[$field] ?? null;
            if (!is_string($raw) || $raw === '') continue;
            $timestamp = strtotime($raw);
            if ($timestamp !== false) return $timestamp;
        }
        return null;
    }

    /**
     * @param list<array{id: string, path: string, time: ?int}> $entries
     * @return array{ids: list<string>, logs: int}
     */
    private function deleteEntries(array $entries): array
    {
        $ids = [];
        $logs = 0;
        foreach ($entries as $entry) {
            $path = $entry['path'];
            if (is_link($path) || !is_file($path) || !@unlink($path)) continue;
            $id = $entry['id'];
            $ids[] = $id;
            $this->clearCancel($id);
            $logPath = $this->logsDir . DIRECTORY_SEPARATOR . $id . '.jsonl';
            if (!is_link($logPath) && is_file($logPath) && @unlink($logPath)) ++$logs;
        }
        $this->pruneOrphanCancelMarkers();
        $logs += $this->pruneOrphanLogs();
        $this->trimExistingLogs();
        return ['ids' => $ids, 'logs' => $logs];
    }

    private function pruneOrphanLogs(): int
    {
        $deleted = 0;
        foreach (glob($this->logsDir . DIRECTORY_SEPARATOR . '*.jsonl') ?: [] as $path) {
            if (is_link($path) || !is_file($path)) continue;
            $id = basename($path, '.jsonl');
            if (preg_match('/\A[0-9a-f-]{36}\z/', $id) !== 1) continue;
            if (is_file($this->jobsDir . DIRECTORY_SEPARATOR . $id . '.json')) continue;
            if (@unlink($path)) ++$deleted;
        }
        return $deleted;
    }

    private function trimExistingLogs(): void
    {
        if ($this->maxLogBytes <= 0) return;
        foreach (glob($this->logsDir . DIRECTORY_SEPARATOR . '*.jsonl') ?: [] as $path) {
            if (is_link($path) || !is_file($path)) continue;
            $size = @filesize($path);
            if (is_int($size) && $size > $this->maxLogBytes) $this->trimLog(basename($path));
        }
    }

    private function pruneOrphanCancelMarkers(): void
    {
        foreach (glob($this->jobsDir . DIRECTORY_SEPARATOR . '*.json.cancel') ?: [] as $path) {
            if (is_link($path) || !is_file($path)) continue;
            $id = substr(basename($path), 0, -strlen('.json.cancel'));
            if (preg_match('/\A[0-9a-f-]{36}\z/', $id) !== 1) continue;
            if (is_file($this->jobsDir . DIRECTORY_SEPARATOR . $id . '.json')) continue;
            @unlink($path);
        }
    }

    /** Conserve les dernières lignes du journal d'une tâche au-delà du plafond configuré. */
    private function trimLog(string $filename): void
    {
        $path = $this->logsDir . DIRECTORY_SEPARATOR . $filename;
        if (is_link($path) || !is_file($path)) return;
        $size = @filesize($path);
        if (!is_int($size) || $size <= $this->maxLogBytes) return;
        $handle = @fopen($path, 'rb');
        if ($handle === false) return;
        try {
            fseek($handle, $size - $this->maxLogBytes);
            $tail = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }
        if (!is_string($tail) || $tail === '') return;
        $newline = strpos($tail, "\n");
        if ($newline === false) return;
        $tail = substr($tail, $newline + 1);
        if ($tail === '') return;
        $temporary = $path . '.trim.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, $tail) !== strlen($tail)) {
            @unlink($temporary);
            return;
        }
        @chmod($temporary, 0600);
        if (!@rename($temporary, $path)) @unlink($temporary);
    }

    private function cancelPath(string $id): string
    {
        return $this->path($id) . '.cancel';
    }

    /** @return list<resource> */
    public function acquireLocks(string $group): array
    {
        $handles = [];
        foreach (['backup-global', 'group-' . $group] as $name) {
            $path = $this->locksDir . DIRECTORY_SEPARATOR . $name . '.lock';
            $handle = @fopen($path, 'c');
            if ($handle === false) {
                $this->releaseLocks($handles);
                throw new BackupException('Verrou de sauvegarde inaccessible.');
            }
            @chmod($path, 0600);
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                $this->releaseLocks($handles);
                throw new BackupException('JOB_BUSY');
            }
            $handles[] = $handle;
        }
        return $handles;
    }

    /** @param list<resource> $handles */
    public function releaseLocks(array $handles): void
    {
        foreach ($handles as $handle) {
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    public function verifyToken(string $id, string $token): bool
    {
        // Vérifier un jeton ne doit pas modifier l'état de la tâche (par
        // exemple la marquer interrompue avant même de rejeter le jeton).
        $job = $this->readJob($id);
        $expires = (string) ($job['token_expires_at'] ?? '');
        if ($expires === '' || strtotime($expires) < time()) return false;
        return hash_equals((string) ($job['token_hash'] ?? ''), hash('sha256', $token));
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function refreshRunning(array $job): array
    {
        if (($job['status'] ?? '') !== 'running' || ($job['heartbeat_at'] ?? null) === null) return $job;
        if (strtotime((string) $job['heartbeat_at']) >= time() - self::HEARTBEAT_TIMEOUT_SECONDS) return $job;
        if ($this->isLocked()) return $job;
        $job['status'] = 'interrupted';
        $job['error'] = 'Exécution interrompue (heartbeat expiré).';
        $job['finished_at'] = gmdate('c');
        $this->write($job);
        return $job;
    }

    /** Le verrou global est-il tenu par un worker vivant ? */
    private function isLocked(): bool
    {
        $path = $this->locksDir . DIRECTORY_SEPARATOR . 'backup-global.lock';
        $handle = @fopen($path, 'c');
        if ($handle === false) return true;
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }
        fclose($handle);
        return true;
    }

    public function lockPath(string $id): string
    {
        return $this->locksDir . DIRECTORY_SEPARATOR . 'group-' . $id . '.lock';
    }

    private function path(string $id): string
    {
        if (preg_match('/\A[0-9a-f-]{36}\z/', $id) !== 1) {
            throw new BackupException('Identifiant de tâche invalide.');
        }
        return $this->jobsDir . DIRECTORY_SEPARATOR . $id . '.json';
    }

    private static function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
