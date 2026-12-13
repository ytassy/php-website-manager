<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use Google\Service\Webmasters;
use Google\Service\Webmasters\SearchAnalyticsQueryRequest;
use WebsiteManager\Support\Paths;

/** Export Search Console en CSV et JSONL. */
final class GscSource
{
    /** @param array<string, mixed> $source
     *  @param string $destination
     *  @return array<string, mixed>
     */
    public function fetch(array $source, string $destination): array
    {
        $auth = $source['auth'] ?? null;
        if (!is_array($auth)) throw new BackupException('Configuration Search Console incomplète.');
        $site = (string) ($source['site'] ?? '');
        if ($site === '') throw new BackupException('Propriété Search Console manquante.');
        $client = GoogleAuth::client($auth, [Webmasters::WEBMASTERS_READONLY]);
        $service = new Webmasters($client);
        $daysBefore = max(1, (int) ($source['days_before'] ?? 15));
        $lag = max(0, (int) ($source['data_lag_days'] ?? 3));
        $start = gmdate('Y-m-d', time() - ($daysBefore * 86400));
        $end = gmdate('Y-m-d', time() - ($lag * 86400));
        $types = is_array($source['search_types'] ?? null) ? $source['search_types'] : ['web'];
        $dimensions = is_array($source['dimensions'] ?? null) ? $source['dimensions'] : ['date', 'query', 'page', 'country', 'device'];
        $formats = is_array($source['format'] ?? null) ? $source['format'] : ['csv', 'jsonl'];
        $period = $start . '_' . $end;
        $dir = rtrim($destination, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $period;
        Paths::directory($dir);
        $totalRows = 0;
        $warnings = [];
        foreach ($types as $type) {
            if (!in_array($type, ['web', 'image', 'video', 'news'], true)) continue;
            $rows = [];
            $startRow = 0;
            do {
                $request = new SearchAnalyticsQueryRequest();
                $request->setStartDate($start);
                $request->setEndDate($end);
                $request->setDimensions($dimensions);
                $request->setSearchType($type);
                $request->setRowLimit(25000);
                $request->setStartRow($startRow);
                $request->setDataState('final');
                $response = $service->searchanalytics->query($site, $request);
                $pageRows = $response->getRows() ?? [];
                foreach ($pageRows as $row) {
                    $rows[] = [
                        'keys' => $row->getKeys() ?? [],
                        'clicks' => (int) $row->getClicks(),
                        'impressions' => (int) $row->getImpressions(),
                        'ctr' => (float) $row->getCtr(),
                        'position' => (float) $row->getPosition(),
                    ];
                }
                $startRow += count($pageRows);
            } while (count($pageRows) === 25000);
            $base = $dir . DIRECTORY_SEPARATOR . $type;
            if (in_array('jsonl', $formats, true)) {
                $handle = fopen($base . '.jsonl', 'wb');
                if ($handle === false) throw new BackupException('Écriture Search Console impossible.');
                foreach ($rows as $row) fwrite($handle, json_encode($row, JSON_UNESCAPED_SLASHES) . "\n");
                fclose($handle);
            }
            if (in_array('csv', $formats, true)) {
                $handle = fopen($base . '.csv', 'wb');
                if ($handle === false) throw new BackupException('Écriture Search Console impossible.');
                fputcsv($handle, ['date', 'query', 'page', 'country', 'device', 'clicks', 'impressions', 'ctr', 'position']);
                foreach ($rows as $row) {
                    $keys = array_pad($row['keys'], count($dimensions), '');
                    fputcsv($handle, array_merge(array_slice($keys, 0, count($dimensions)), [$row['clicks'], $row['impressions'], $row['ctr'], $row['position']]));
                }
                fclose($handle);
            }
            $totalRows += count($rows);
        }
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'summary.json', json_encode([
            'site' => $site, 'period' => ['start' => $start, 'end' => $end],
            'search_types' => $types, 'dimensions' => $dimensions, 'rows' => $totalRows, 'warnings' => $warnings,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        return ['path' => $dir, 'file_count' => 0, 'total_bytes' => 0, 'rows' => $totalRows, 'warnings' => $warnings, 'complete' => true];
    }
}
