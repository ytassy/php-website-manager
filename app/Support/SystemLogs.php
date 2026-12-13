<?php

declare(strict_types=1);

namespace WebsiteManager\Support;

/** Lecture et purge des journaux applicatifs et d'audit. */
final class SystemLogs
{
    /** @return list<array<string, mixed>> */
    public static function tail(string $dataDir, string $type, int $limit = 100): array
    {
        if (!in_array($type, ['app', 'audit'], true)) return [];
        $limit = max(1, min(500, $limit));
        $files = glob($dataDir . '/logs/' . $type . '-*.jsonl') ?: [];
        usort($files, static fn (string $a, string $b): int => strcmp($b, $a));
        $lines = [];
        foreach ($files as $file) {
            if (is_link($file) || !is_file($file)) continue;
            $fileLines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach (array_reverse($fileLines) as $line) {
                $record = json_decode($line, true);
                if (is_array($record)) $lines[] = $record;
                if (count($lines) >= $limit) break 2;
            }
        }
        return array_reverse($lines);
    }

    public static function prune(string $dataDir, int $days): int
    {
        $days = max(1, $days);
        $cutoff = time() - ($days * 86400);
        $deleted = 0;
        foreach (glob($dataDir . '/logs/*.jsonl') ?: [] as $file) {
            if (!is_file($file) || is_link($file)) continue;
            if ((int) filemtime($file) < $cutoff && @unlink($file)) ++$deleted;
        }
        return $deleted;
    }
}
