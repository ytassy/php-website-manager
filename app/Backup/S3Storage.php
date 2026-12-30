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
            // Les identifiants sont fournis explicitement : inutile de laisser
            // le SDK parcourir ~/.aws/config et ~/.aws/credentials. Sur un
            // hébergement mutualisé, cette lecture déclenche des alertes
            // d'accès non autorisé.
            'use_aws_shared_config_files' => false,
            'http' => ['timeout' => (int) ($disk['timeout'] ?? 30), 'connect_timeout' => min(10, (int) ($disk['timeout'] ?? 30))],
            'retries' => 2,
            // Certains fournisseurs S3 compatibles refusent le CRC32
            // automatique du SDK lors d'un UploadPart si l'upload multipart
            // n'a pas déclaré d'algorithme de checksum. L'intégrité est déjà
            // couverte par la taille, les métadonnées et le SHA-256 du sidecar.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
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
        return $this->putArchive($path, $key, $metadata);
    }

    /**
     * Envoi simple (fichier de petite taille) vers une clé déjà préfixée.
     *
     * @param array<string, mixed> $metadata
     * @return array{key:string,etag:?string,size:int}
     */
    public function putArchive(string $path, string $key, array $metadata): array
    {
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

    /**
     * Démarre un envoi multipart et renvoie son identifiant.
     *
     * @param array<string, mixed> $metadata
     */
    public function beginMultipartUpload(string $key, array $metadata): string
    {
        $params = [
            'Bucket' => (string) $this->disk['bucket'],
            'Key' => $key,
            'ContentType' => 'application/zip',
            'Metadata' => array_map(static fn ($value): string => (string) $value, $metadata),
        ];
        $sse = $this->disk['sse'] ?? null;
        if (is_string($sse) && in_array($sse, ['AES256', 'aws:kms'], true)) {
            $params['ServerSideEncryption'] = $sse;
        }
        $result = $this->client->createMultipartUpload($params);
        $uploadId = (string) ($result['UploadId'] ?? '');
        if ($uploadId === '') {
            throw new BackupException('S3 n’a pas renvoyé d’identifiant d’envoi multipart.');
        }
        return $uploadId;
    }

    /** Envoie une partie et renvoie son ETag. */
    public function uploadPart(string $key, string $uploadId, int $partNumber, string $body): string
    {
        $result = $this->client->uploadPart([
            'Bucket' => (string) $this->disk['bucket'],
            'Key' => $key,
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
            'Body' => $body,
        ]);
        $etag = (string) ($result['ETag'] ?? '');
        if ($etag === '') {
            throw new BackupException('S3 n’a pas renvoyé d’ETag pour la partie ' . $partNumber . '.');
        }
        return $etag;
    }

    /**
     * @param list<array{PartNumber:int,ETag:string}> $parts
     */
    public function completeMultipartUpload(string $key, string $uploadId, array $parts): void
    {
        $this->client->completeMultipartUpload([
            'Bucket' => (string) $this->disk['bucket'],
            'Key' => $key,
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => $parts],
        ]);
    }

    public function abortMultipartUpload(string $key, string $uploadId): void
    {
        $this->client->abortMultipartUpload([
            'Bucket' => (string) $this->disk['bucket'],
            'Key' => $key,
            'UploadId' => $uploadId,
        ]);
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
