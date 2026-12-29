<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/**
 * Lecteur autonome d'une enveloppe ZIP AES-256 (WinZip AES, AE-2).
 *
 * Contrairement à ZipArchive, ce lecteur n'utilise que PHP et OpenSSL : il ne
 * dépend pas du support AES de libzip. Il sait lire l'enveloppe par accès
 * aléatoire (manifeste interne, début du ZIP) ou l'extraire en flux et par
 * morceaux, avec un état reprenable et une vérification HMAC/CRC en fin
 * d'extraction.
 */
final class ZipAesReader
{
    public const SCHEMA = 1;
    private const CHUNK_BYTES = 4 * 1024 * 1024;

    private readonly string $path;
    private readonly string $key;
    private readonly string $authKey;
    private readonly int $plainSize;
    private readonly int $cipherOffset;
    private readonly string $authCode;
    private readonly int $crc;

    public function __construct(string $path, string $password)
    {
        if (!is_file($path) || is_link($path)) {
            throw new BackupException('Archive chiffrée introuvable.');
        }
        if ($password === '') {
            throw new BackupException('Mot de passe d’archive vide.');
        }
        $size = @filesize($path);
        if ($size === false || $size < 22) {
            throw new BackupException('Archive chiffrée illisible.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new BackupException('Archive chiffrée illisible.');
        }

        try {
            $directory = new ZipDirectoryReader(
                function (int $offset, int $length) use ($handle): string {
                    return self::readFileRange($handle, $offset, $length);
                },
                $size,
            );
            $entry = $directory->find(ArchivePackage::PAYLOAD_ENTRY);
            if ($entry === null) {
                throw new BackupException('Entrée chiffrée introuvable dans l’archive.');
            }
            if ((int) $entry['method'] !== 99) {
                throw new BackupException('L’archive chiffrée n’utilise pas WinZip AES.');
            }
            $aes = $entry['aes'];
            if (!is_array($aes) || (int) ($aes['strength'] ?? 0) !== 3) {
                throw new BackupException('Seul le chiffrement ZIP AES-256 est pris en charge.');
            }
            if (($aes['vendor'] ?? '') !== 'AE') {
                throw new BackupException('Fournisseur AES ZIP inconnu.');
            }
            if ((int) ($aes['method'] ?? -1) !== 0) {
                throw new BackupException('Le contenu chiffré de l’enveloppe doit être stocké sans compression.');
            }
            if (((int) $entry['flags'] & 1) === 0) {
                throw new BackupException('L’entrée AES n’est pas marquée chiffrée.');
            }

            $plainSize = (int) $entry['uncompressed'];
            $compressed = (int) $entry['compressed'];
            if ($plainSize < 0 || $compressed !== $plainSize + ZipAesCrypto::SALT_BYTES + 2 + 10) {
                throw new BackupException('Tailles de l’enveloppe chiffrée incohérentes.');
            }

            $dataOffset = $directory->localDataOffset((int) $entry['localOffset']);
            $header = self::readFileRange($handle, $dataOffset, ZipAesCrypto::SALT_BYTES + 2);
            $salt = substr($header, 0, ZipAesCrypto::SALT_BYTES);
            $verifier = substr($header, ZipAesCrypto::SALT_BYTES, 2);
            $material = ZipAesCrypto::derive($password, $salt);
            if (!hash_equals($verifier, $material['verifier'])) {
                throw new BackupException('Mot de passe d’archive incorrect.');
            }
            $auth = self::readFileRange(
                $handle,
                $dataOffset + ZipAesCrypto::SALT_BYTES + 2 + $plainSize,
                10,
            );

            $this->path = $path;
            $this->key = $material['key'];
            $this->authKey = $material['auth'];
            $this->plainSize = $plainSize;
            $this->cipherOffset = $dataOffset + ZipAesCrypto::SALT_BYTES + 2;
            $this->authCode = $auth;
            $this->crc = (int) $entry['crc'];
        } finally {
            fclose($handle);
        }
    }

    public static function available(): bool
    {
        return ZipAesCrypto::available();
    }

    public function plainSize(): int
    {
        return $this->plainSize;
    }

    /**
     * Retourne une plage de clair sans vérifier le HMAC global. L'intégrité
     * du fichier est vérifiée par le SHA-256 du sidecar avant cet accès, ou
     * par l'extraction complète.
     */
    public function readRange(int $offset, int $length): string
    {
        if ($length === 0) {
            return '';
        }
        if ($offset < 0 || $length < 0 || $offset + $length > $this->plainSize) {
            throw new BackupException('Lecture hors de l’enveloppe chiffrée.');
        }
        $start = $offset - ($offset % 16);
        $prefix = $offset - $start;
        $readLength = $prefix + $length;
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            throw new BackupException('Archive chiffrée illisible.');
        }
        try {
            $cipher = self::readFileRange($handle, $this->cipherOffset + $start, $readLength);
        } finally {
            fclose($handle);
        }
        $plain = ZipAesCrypto::streamXor($cipher, intdiv($start, 16) + 1, $this->key);
        return substr($plain, $prefix, $length);
    }

    /**
     * Lit une entrée du ZIP interne sans extraire toute l'enveloppe.
     */
    public function readInnerEntry(string $name): ?string
    {
        $reader = new ZipDirectoryReader(
            fn (int $offset, int $length): string => $this->readRange($offset, $length),
            $this->plainSize,
        );
        return $reader->readEntry($name);
    }

    /** @return array<string, mixed> */
    public function initialState(): array
    {
        return [
            'schema' => self::SCHEMA,
            'size' => $this->plainSize,
            'offset' => 0,
            'crc' => ZipAesCrypto::encodeContext(hash_init('crc32b')),
            'hmac' => ZipAesCrypto::encodeContext(ZipAesCrypto::hmacInit($this->authKey)),
            'done' => false,
        ];
    }

    /**
     * Extrait l'enveloppe vers un fichier ZIP interne, par morceaux.
     *
     * @param array<string, mixed> $state
     * @param callable(int):void|null $onProgress
     */
    public function extractStep(
        string $outputPath,
        array &$state,
        int $maxBytes,
        ?float $deadline,
        ?callable $onProgress = null,
    ): bool {
        if ((bool) ($state['done'] ?? false)) {
            return true;
        }
        if (isset($state['size']) && (int) $state['size'] !== $this->plainSize) {
            throw new BackupException('La taille de l’enveloppe a changé pendant le déchiffrement.');
        }
        $state['size'] = $this->plainSize;
        $offset = (int) ($state['offset'] ?? 0);
        if ($offset < 0 || $offset > $this->plainSize) {
            throw new BackupException('Position de déchiffrement invalide.');
        }

        if ($offset === 0 || !isset($state['crc'], $state['hmac'])) {
            if ($offset !== 0) {
                throw new BackupException('État de déchiffrement incomplet.');
            }
            $crc = hash_init('crc32b');
            $hmac = ZipAesCrypto::hmacInit($this->authKey);
        } else {
            $crc = ZipAesCrypto::decodeContext((string) $state['crc'], 'CRC32');
            $hmac = ZipAesCrypto::decodeContext((string) $state['hmac'], 'HMAC');
        }

        $out = @fopen($outputPath, 'c+b');
        if ($out === false) {
            throw new BackupException('Création du ZIP interne déchiffré impossible.');
        }
        $in = @fopen($this->path, 'rb');
        if ($in === false) {
            fclose($out);
            throw new BackupException('Archive chiffrée illisible.');
        }

        $failed = false;
        try {
            if ($offset === 0) {
                if (!ftruncate($out, 0) || fseek($out, 0) !== 0) {
                    throw new BackupException('Préparation du déchiffrement impossible.');
                }
            } else {
                $actual = @filesize($outputPath);
                if ($actual === false || $actual < $offset) {
                    throw new BackupException('ZIP interne déchiffré incomplet : reprise impossible.');
                }
                if (!ftruncate($out, $offset) || fseek($out, $offset) !== 0) {
                    throw new BackupException('Reprise du déchiffrement impossible.');
                }
            }

            $budget = max(0, $maxBytes);
            while ($offset < $this->plainSize) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    break;
                }
                if ($budget <= 0) {
                    break;
                }
                $chunk = min(self::CHUNK_BYTES, $this->plainSize - $offset, $budget);
                $last = $offset + $chunk >= $this->plainSize;
                if (!$last && ($chunk % 16) !== 0) {
                    $chunk -= $chunk % 16;
                    if ($chunk <= 0) {
                        $chunk = min(16, $this->plainSize - $offset);
                        $last = $offset + $chunk >= $this->plainSize;
                    }
                }
                $cipher = self::readFileRange($in, $this->cipherOffset + $offset, $chunk);
                $plain = ZipAesCrypto::streamXor($cipher, intdiv($offset, 16) + 1, $this->key);
                self::writeAll($out, $plain);
                hash_update($crc, $plain);
                hash_update($hmac, $cipher);
                $offset += $chunk;
                $budget -= $chunk;
                $state['offset'] = $offset;
                if ($onProgress !== null) {
                    $onProgress($offset);
                }
            }

            if ($offset >= $this->plainSize) {
                $tail = ZipAesCrypto::hmacTail(hash_final($hmac, true), $this->authKey);
                if (!hash_equals($this->authCode, $tail)) {
                    $failed = true;
                    throw new BackupException('Intégrité HMAC de l’enveloppe chiffrée invalide.');
                }
                if ($this->crc !== 0) {
                    $crcFinal = hash_final($crc, true);
                    $crcValue = unpack('N', $crcFinal)[1] ?? 0;
                    if ($crcValue !== $this->crc) {
                        $failed = true;
                        throw new BackupException('CRC de l’enveloppe chiffrée invalide.');
                    }
                }
                unset($state['crc'], $state['hmac']);
                $state['offset'] = $this->plainSize;
                $state['done'] = true;
            } else {
                $state['crc'] = ZipAesCrypto::encodeContext($crc);
                $state['hmac'] = ZipAesCrypto::encodeContext($hmac);
                $state['done'] = false;
            }
        } catch (\Throwable $error) {
            if ($failed) {
                @unlink($outputPath);
            }
            throw $error;
        } finally {
            fclose($in);
            fclose($out);
        }

        return (bool) $state['done'];
    }

    /**
     * @param resource $handle
     */
    private static function readFileRange($handle, int $offset, int $length): string
    {
        if ($length === 0) {
            return '';
        }
        if (fseek($handle, $offset) !== 0) {
            throw new BackupException('Lecture de l’archive chiffrée impossible.');
        }
        $buffer = '';
        while (strlen($buffer) < $length && !feof($handle)) {
            $part = fread($handle, $length - strlen($buffer));
            if ($part === false) {
                throw new BackupException('Lecture de l’archive chiffrée impossible.');
            }
            if ($part === '') {
                break;
            }
            $buffer .= $part;
        }
        if (strlen($buffer) !== $length) {
            throw new BackupException('Lecture incomplète de l’archive chiffrée.');
        }
        return $buffer;
    }

    /** @param resource $handle */
    private static function writeAll($handle, string $data): void
    {
        $written = 0;
        $length = strlen($data);
        while ($written < $length) {
            $count = fwrite($handle, substr($data, $written));
            if ($count === false || $count === 0) {
                throw new BackupException('Écriture du ZIP interne déchiffré impossible.');
            }
            $written += $count;
        }
    }
}
