<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use Aws\S3\S3Client;
use Throwable;

/** Stockage d'archives sur un disque compatible S3. */
final class S3Storage
{
    private readonly S3Client $client;

    /** @param array<string, mixed> $disk */
    public function __construct(private readonly array $disk)
    {
        $options = [
            'version' => 'latest',
            'region' => (string) $disk['region'],
            'endpoint' => (string) $disk['endpoint'],
            'use_path_style_endpoint' => (bool) ($disk['path_style'] ?? false),
            'credentials' => [
                'key' => (string) $disk['access_key'],
                'secret' => (string) $disk['secret_key'],
            ],
            'http' => ['timeout' => (int) ($disk['timeout'] ?? 30), 'connect_timeout' => min(10, (int) ($disk['timeout'] ?? 30))],
            'retries' => 2,
        ];
        $this->client = new S3Client($options);
    }

    /**
     * @param array<string, mixed> $metadata
     * @return array{key:string,etag:?string,size:int}
     */
    public function uploadArchive(string $path, string $name, string $groupPrefix, array $metadata): array
    {
        $key = $this->key(rtrim($groupPrefix, '/') . '/' . ltrim($name, '/'));
        $handle = @fopen($path, 'rb');
        if ($handle === false) throw new BackupException('Archive locale illisible pour S3.');
        try {
            $params = [
                'Bucket' => (string) $this->disk['bucket'],
                'Key' => $key,
                'Body' => $handle,
                'ContentType' => 'application/zip',
                'Metadata' => array_map(static fn ($value): string => (string) $value, $metadata),
            ];
            $sse = $this->disk['sse'] ?? null;
            if (is_string($sse) && in_array($sse, ['AES256', 'aws:kms'], true)) $params['ServerSideEncryption'] = $sse;
            $result = $this->client->putObject($params);
            return ['key' => $key, 'etag' => isset($result['ETag']) ? trim((string) $result['ETag'], '"') : null, 'size' => (int) (filesize($path) ?: 0)];
        } finally {
            fclose($handle);
        }
    }

    /** @param array<string, mixed> $metadata */
    public function uploadSidecar(string $path, string $archiveKey, array $metadata): string
    {
        $key = $archiveKey . '.meta.json';
        $handle = @fopen($path, 'rb');
        if ($handle === false) throw new BackupException('Sidecar illisible pour S3.');
        try {
            $this->client->putObject([
                'Bucket' => (string) $this->disk['bucket'], 'Key' => $key, 'Body' => $handle,
                'ContentType' => 'application/json',
                'Metadata' => array_map(static fn ($value): string => (string) $value, $metadata),
            ]);
        } finally {
            fclose($handle);
        }
        return $key;
    }

    /** @param array<string, string> $expected */
    public function verify(string $key, int $size, array $expected = []): bool
    {
        try {
            $result = $this->client->headObject(['Bucket' => (string) $this->disk['bucket'], 'Key' => $key]);
        } catch (Throwable) {
            return false;
        }
        if ((int) ($result['ContentLength'] ?? -1) !== $size) return false;
        $metadata = is_array($result['Metadata'] ?? null) ? $result['Metadata'] : [];
        $metadata = array_change_key_case($metadata, CASE_LOWER);
        foreach ($expected as $name => $value) {
            $name = strtolower($name);
            if (($metadata[$name] ?? $metadata['x-amz-meta-' . $name] ?? null) !== $value) return false;
        }
        return true;
    }

    /** @return list<array{key:string,size:int,last_modified:?string}> */
    public function listArchives(string $groupPrefix): array
    {
        $prefix = trim((string) ($this->disk['base_prefix'] ?? '') . '/' . $groupPrefix, '/') . '/';
        $result = [];
        $token = null;
        do {
            $params = ['Bucket' => (string) $this->disk['bucket'], 'Prefix' => $prefix, 'MaxKeys' => 1000];
            if ($token !== null) $params['ContinuationToken'] = $token;
            $page = $this->client->listObjectsV2($params);
            foreach ($page['Contents'] ?? [] as $object) {
                $key = (string) ($object['Key'] ?? '');
                if (!str_ends_with($key, '.zip')) continue;
                $result[] = ['key' => $key, 'size' => (int) ($object['Size'] ?? 0), 'last_modified' => isset($object['LastModified']) ? (string) $object['LastModified'] : null];
            }
            $token = ($page['IsTruncated'] ?? false) ? (string) ($page['NextContinuationToken'] ?? '') : null;
        } while ($token);
        return $result;
    }

    public function test(): void
    {
        $this->client->listObjectsV2(['Bucket' => (string) $this->disk['bucket'], 'MaxKeys' => 1]);
    }

    public function delete(string $key): void
    {
        $this->client->deleteObject(['Bucket' => (string) $this->disk['bucket'], 'Key' => $key]);
    }

    public function key(string $key): string
    {
        $base = trim((string) ($this->disk['base_prefix'] ?? ''), '/');
        $key = trim($key, '/');
        return $base === '' ? $key : $base . '/' . $key;
    }

    public function bucket(): string
    {
        return (string) $this->disk['bucket'];
    }
}
