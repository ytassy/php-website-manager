<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use Google\Service\Drive;
use WebsiteManager\Support\AtomicFile;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;

/** Miroir incrémental Google Drive, exports Docs/Sheets/Slides. */
final class DriveSource
{
    /** @param array<string, mixed> $source
     *  @return array<string, mixed>
     */
    public function sync(array $source, string $mirrorRoot): array
    {
        $auth = $source['auth'] ?? null;
        if (!is_array($auth)) throw new BackupException('Configuration Google Drive incomplète.');
        $client = GoogleAuth::client($auth, [Drive::DRIVE_READONLY]);
        $service = new Drive($client);
        $mirrorId = preg_replace('/[^a-z0-9._-]+/i', '-', (string) ($source['mirror_id'] ?? $source['id'] ?? 'drive'));
        if (!is_string($mirrorId) || $mirrorId === '') $mirrorId = 'drive';
        $mirror = rtrim($mirrorRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $mirrorId;
        Paths::directory($mirror);
        $indexPath = $mirror . DIRECTORY_SEPARATOR . 'index.json';
        $index = is_file($indexPath) ? JsonFile::read($indexPath, 8 * 1024 * 1024) : ['schema' => 1, 'files' => []];
        $existing = [];
        foreach ($index['files'] as $item) if (is_array($item) && isset($item['id'])) $existing[(string) $item['id']] = $item;
        $types = is_array($source['types'] ?? null) ? $source['types'] : ['document', 'spreadsheet', 'presentation'];
        $conversions = [
            'document' => ['application/vnd.google-apps.document', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', '.docx'],
            'spreadsheet' => ['application/vnd.google-apps.spreadsheet', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', '.xlsx'],
            'presentation' => ['application/vnd.google-apps.presentation', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', '.pptx'],
        ];
        $all = [];
        $warnings = [];
        try {
            foreach ($types as $type) {
                if (!isset($conversions[$type])) continue;
                [$sourceMime, $exportMime, $extension] = $conversions[$type];
                $token = null;
                do {
                    $params = ['q' => "mimeType='{$sourceMime}' and trashed=false", 'fields' => 'nextPageToken,files(id,name,modifiedTime,mimeType)', 'pageSize' => 1000];
                    if ($token) $params['pageToken'] = $token;
                    $page = $service->files->listFiles($params);
                    foreach ($page->getFiles() as $file) {
                        $all[$file->getId()] = ['id' => $file->getId(), 'name' => $file->getName(), 'modified' => (string) $file->getModifiedTime(), 'mime' => $sourceMime, 'export_mime' => $exportMime, 'ext' => $extension];
                    }
                    $token = $page->getNextPageToken();
                } while ($token);
            }
            if ((bool) ($source['include_binary_files'] ?? false)) {
                $token = null;
                do {
                    $params = ['q' => "trashed=false and mimeType != 'application/vnd.google-apps.folder'", 'fields' => 'nextPageToken,files(id,name,modifiedTime,mimeType)', 'pageSize' => 1000];
                    if ($token) $params['pageToken'] = $token;
                    $page = $service->files->listFiles($params);
                    foreach ($page->getFiles() as $file) {
                        $mime = (string) $file->getMimeType();
                        if (str_starts_with($mime, 'application/vnd.google-apps')) continue;
                        $all[$file->getId()] = ['id' => $file->getId(), 'name' => $file->getName(), 'modified' => (string) $file->getModifiedTime(), 'mime' => $mime, 'export_mime' => null, 'ext' => ''];
                    }
                    $token = $page->getNextPageToken();
                } while ($token);
            }
            $newFiles = 0;
            $bytes = 0;
            foreach ($all as $id => $file) {
                $old = $existing[$id] ?? null;
                if ($old !== null && is_file($mirror . DIRECTORY_SEPARATOR . $old['file']) && strtotime((string) $old['modified']) >= strtotime($file['modified'])) {
                    continue;
                }
                $name = $this->safeName($id . ' - ' . gmdate('Y_m_d__H_i_s', strtotime($file['modified'])) . ' - ' . $file['name'] . $file['ext']);
                $path = $mirror . DIRECTORY_SEPARATOR . $name;
                if ($file['export_mime'] !== null) {
                    $response = $service->files->export($id, $file['export_mime'], ['alt' => 'media']);
                    $contents = $response->getBody()->getContents();
                } else {
                    $response = $service->files->get($id, ['alt' => 'media']);
                    $contents = $response->getBody()->getContents();
                }
                AtomicFile::write($path, $contents, 0600);
                if ($old !== null && isset($old['file']) && $old['file'] !== $name) @unlink($mirror . DIRECTORY_SEPARATOR . $old['file']);
                $existing[$id] = ['id' => $id, 'name' => $file['name'], 'modified' => $file['modified'], 'file' => $name, 'deleted_at' => null];
                ++$newFiles;
                $bytes += strlen($contents);
            }
            foreach ($existing as $id => &$item) {
                if (!isset($all[$id])) {
                    if (!array_key_exists('deleted_at', $item) || $item['deleted_at'] === null) $item['deleted_at'] = gmdate('c');
                    if (!(bool) ($source['keep_deleted'] ?? true) && isset($item['file'])) @unlink($mirror . DIRECTORY_SEPARATOR . $item['file']);
                } else {
                    $item['deleted_at'] = null;
                }
            }
            unset($item);
            JsonFile::write($indexPath, ['schema' => 1, 'files' => array_values($existing)], 0600);
        } catch (\Throwable $error) {
            throw new BackupException('Synchronisation Drive impossible : ' . $error->getMessage());
        }
        return ['file_count' => $newFiles, 'total_bytes' => $bytes, 'warnings' => $warnings, 'complete' => true, 'mirror' => $mirror];
    }

    private function safeName(string $name): string
    {
        $name = preg_replace('/[^a-zA-Z0-9._ -]+/u', '_', $name) ?? 'fichier';
        return trim(substr($name, 0, 180), ' .') ?: 'fichier';
    }
}
