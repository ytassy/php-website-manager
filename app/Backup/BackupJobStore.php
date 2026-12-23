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

    private readonly string $jobsDir;
    private readonly string $logsDir;
    private readonly string $locksDir;
    private readonly JsonLineWriter $writer;

    public function __construct(private readonly string $dataDir)
    {
        $this->jobsDir = $dataDir . DIRECTORY_SEPARATOR . 'jobs';
        $this->logsDir = $this->jobsDir . DIRECTORY_SEPARATOR . 'logs';
        $this->locksDir = $dataDir . DIRECTORY_SEPARATOR . 'locks';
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
