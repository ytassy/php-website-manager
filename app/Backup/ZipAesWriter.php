<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/**
 * Écrit une enveloppe ZIP AES-256 standard (WinZip AES, AE-2) à une entrée.
 *
 * L'archive ZIP interne est déjà construite : cette classe la recopie chiffrée
 * dans un ZIP externe contenant une seule entrée stockée. Contrairement à
 * ZipArchive::close(), qui réalise tout le chiffrement d'un bloc, elle écrit
 * l'enveloppe par morceaux et conserve son état entre deux étapes : offset,
 * contexte CRC et contexte HMAC. La finalisation peut ainsi être bornée et
 * reprise sans repartir de zéro, y compris dans une requête HTTP limitée.
 *
 * Le format produit est un ZIP AES-256 lisible par 7-Zip, WinZip et libzip.
 * Il n'y a qu'une dérivation PBKDF2 pour toute l'archive, quel que soit le
 * nombre de fichiers internes.
 */
final class ZipAesWriter
{
    public const SCHEMA = 1;

    private const SALT_BYTES = 16;
    private const CHUNK_BYTES = 8 * 1024 * 1024;
    private const AES_EXTRA_ID = 0x9901;
    private const ZIP64_LIMIT = 0xFFFFFFFF;
    private const PBKDF2_ITERATIONS = 1000;
    private const ENTRY_NAME = ArchivePackage::PAYLOAD_ENTRY;

    /**
     * @return array<string, mixed>
     */
    public static function initialState(string $plainPath, string $password): array
    {
        $size = @filesize($plainPath);
        if ($size === false) {
            throw new BackupException('Archive interne à chiffrer introuvable.');
        }
        if ($password === '') {
            throw new BackupException('Mot de passe d’archive vide.');
        }

        $salt = random_bytes(self::SALT_BYTES);
        $material = self::derive($password, $salt);
        $compressed = self::compressedSize($size);
        $zip64Sizes = $size >= self::ZIP64_LIMIT || $compressed >= self::ZIP64_LIMIT;
        [$dosTime, $dosDate] = self::dosTimestamp();

        return [
            'schema' => self::SCHEMA,
            'size' => $size,
            'compressed_size' => $compressed,
            'salt' => base64_encode($salt),
            'verifier' => base64_encode($material['verifier']),
            'offset' => 0,
            'crc' => self::encodeContext(hash_init('crc32b')),
            'hmac' => self::encodeContext(self::hmacContext($material['auth'])),
            'dos_time' => $dosTime,
            'dos_date' => $dosDate,
            'zip64_sizes' => $zip64Sizes,
            'done' => false,
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    public function __construct(
        private readonly string $plainPath,
        private readonly string $outputPath,
        private readonly string $password,
        private array $state,
    ) {
        if (($state['schema'] ?? 0) !== self::SCHEMA) {
            throw new BackupException('État de chiffrement incompatible.');
        }
        if ($password === '') {
            throw new BackupException('Mot de passe d’archive vide.');
        }
        $current = @filesize($plainPath);
        if ($current === false || $current !== (int) ($state['size'] ?? -1)) {
            throw new BackupException('L’archive interne a changé pendant le chiffrement.');
        }
    }

    public function done(): bool
    {
        return (bool) ($this->state['done'] ?? false);
    }

    /**
     * Chiffre au plus $maxBytes octets supplémentaires (ou jusqu'à l'échéance).
     * Retourne true quand l'enveloppe complète, répertoire central et EOCD
     * inclus, est écrite.
     *
     * @param callable(int):void|null $onProgress reçoit l'offset de clair traité
     */
    public function advance(int $maxBytes, ?float $deadline, ?callable $onProgress = null): bool
    {
        if ($this->done()) {
            return true;
        }

        $size = (int) $this->state['size'];
        $offset = (int) ($this->state['offset'] ?? 0);
        $salt = $this->salt();
        $material = self::derive($this->password, $salt);
        if (!hash_equals((string) ($this->state['verifier'] ?? ''), base64_encode($material['verifier']))) {
            throw new BackupException('Clé de chiffrement incohérente avec l’état de la tâche.');
        }

        $crc = self::decodeContext((string) ($this->state['crc'] ?? ''), 'CRC32');
        $hmac = self::decodeContext((string) ($this->state['hmac'] ?? ''), 'HMAC');

        $out = @fopen($this->outputPath, 'c+b');
        if ($out === false) {
            throw new BackupException('Création de l’enveloppe chiffrée impossible.');
        }
        $in = @fopen($this->plainPath, 'rb');
        if ($in === false) {
            fclose($out);
            throw new BackupException('Archive interne illisible.');
        }

        try {
            $local = $this->localHeader(0);
            $dataOffset = strlen($local) + self::SALT_BYTES + 2;
            if ($offset === 0) {
                if (!ftruncate($out, 0)) {
                    throw new BackupException('Préparation de l’enveloppe chiffrée impossible.');
                }
                self::writeAll($out, $local . $salt . $material['verifier']);
            } else {
                $expected = $dataOffset + $offset;
                $actual = @filesize($this->outputPath);
                if ($actual === false || $actual < $expected) {
                    throw new BackupException('Enveloppe chiffrée incomplète : reprise impossible.');
                }
                if (!ftruncate($out, $expected) || fseek($out, $expected) !== 0) {
                    throw new BackupException('Reprise de l’enveloppe chiffrée impossible.');
                }
            }

            $budget = max(0, $maxBytes);
            while ($offset < $size) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    break;
                }
                if ($budget <= 0) {
                    break;
                }

                $chunk = min(self::CHUNK_BYTES, $size - $offset, $budget);
                $last = $offset + $chunk >= $size;
                if (!$last && ($chunk % 16) !== 0) {
                    // On ne coupe jamais au milieu d'un bloc AES : l'état
                    // reprenable conserve un offset aligné sur 16 octets.
                    $chunk -= $chunk % 16;
                    if ($chunk <= 0) {
                        // Budget trop petit pour un bloc : on en lit un complet.
                        $chunk = min(16, $size - $offset);
                        $last = $offset + $chunk >= $size;
                    }
                }

                if (fseek($in, $offset) !== 0) {
                    throw new BackupException('Lecture de l’archive interne impossible.');
                }
                $plain = self::readExact($in, $chunk);
                if (strlen($plain) !== $chunk) {
                    throw new BackupException('Lecture incomplète de l’archive interne.');
                }

                $blocks = intdiv($chunk + 15, 16);
                $startBlock = intdiv($offset, 16) + 1;
                $counters = self::counterBlocks($startBlock, $blocks);
                $keystream = openssl_encrypt(
                    $counters,
                    'aes-256-ecb',
                    $material['key'],
                    OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
                );
                if (!is_string($keystream) || strlen($keystream) !== $blocks * 16) {
                    throw new BackupException('Chiffrement AES-256 impossible.');
                }

                $cipher = substr($plain ^ $keystream, 0, $chunk);
                self::writeAll($out, $cipher);
                hash_update($crc, $plain);
                hash_update($hmac, $cipher);
                $offset += $chunk;
                $budget -= $chunk;
                $this->state['offset'] = $offset;
                if ($onProgress !== null) {
                    $onProgress($offset);
                }
            }

            if ($offset >= $size) {
                $this->finish($out, $crc, $hmac, $material['auth']);
                $this->state['done'] = true;
                $this->state['offset'] = $size;
            } else {
                $this->state['crc'] = self::encodeContext($crc);
                $this->state['hmac'] = self::encodeContext($hmac);
            }
        } finally {
            fclose($in);
            fclose($out);
        }

        return (bool) $this->state['done'];
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        return $this->state;
    }

    /** @param resource $out */
    private function finish($out, \HashContext $crc, \HashContext $hmac, string $authKey): void
    {
        $crcRaw = hash_final($crc, true);
        $crcValue = unpack('N', $crcRaw)[1] ?? 0;
        $crcLe = pack('V', $crcValue);
        $auth = self::hmacTail(hash_final($hmac, true), $authKey);

        $cdOffset = self::centralDirectoryOffset($this->state);
        if (!ftruncate($out, $cdOffset - 10) || fseek($out, 14) !== 0) {
            throw new BackupException('Finalisation de l’enveloppe chiffrée impossible.');
        }
        self::writeAll($out, $crcLe);
        if (fseek($out, $cdOffset - 10) !== 0) {
            throw new BackupException('Finalisation de l’enveloppe chiffrée impossible.');
        }
        self::writeAll($out, $auth);

        $central = $this->centralHeader($crcValue);
        self::writeAll($out, $central);
        $this->writeEndOfCentralDirectory($out, $cdOffset, strlen($central));
    }

    private function localHeader(int $crc): string
    {
        $zip64 = (bool) $this->state['zip64_sizes'];
        $plain = (int) $this->state['size'];
        $compressed = (int) $this->state['compressed_size'];
        $extra = self::extraField($zip64, $plain, $compressed);
        $name = self::ENTRY_NAME;

        return pack(
            'VvvvvvVVVvv',
            0x04034b50,
            51,
            1,
            99,
            (int) $this->state['dos_time'],
            (int) $this->state['dos_date'],
            $crc,
            $zip64 ? self::ZIP64_LIMIT : $compressed,
            $zip64 ? self::ZIP64_LIMIT : $plain,
            strlen($name),
            strlen($extra),
        ) . $name . $extra;
    }

    private function centralHeader(int $crc): string
    {
        $zip64 = (bool) $this->state['zip64_sizes'];
        $plain = (int) $this->state['size'];
        $compressed = (int) $this->state['compressed_size'];
        $extra = self::extraField($zip64, $plain, $compressed);
        $name = self::ENTRY_NAME;

        return pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            0x033f,
            51,
            1,
            99,
            (int) $this->state['dos_time'],
            (int) $this->state['dos_date'],
            $crc,
            $zip64 ? self::ZIP64_LIMIT : $compressed,
            $zip64 ? self::ZIP64_LIMIT : $plain,
            strlen($name),
            strlen($extra),
            0,
            0,
            0,
            0,
            0,
        ) . $name . $extra;
    }

    private static function extraField(bool $zip64, int $plain, int $compressed): string
    {
        $extra = '';
        if ($zip64) {
            $extra .= pack('vv', 0x0001, 16) . pack('P', $plain) . pack('P', $compressed);
        }
        // WinZip AES AE-2 : version 2, fournisseur « AE », force 3 (AES-256),
        // méthode de compression réelle 0 (stored).
        $extra .= pack('vv', self::AES_EXTRA_ID, 7) . pack('v', 2) . 'AE' . chr(3) . pack('v', 0);
        return $extra;
    }

    /**
     * @param resource $out
     */
    private function writeEndOfCentralDirectory($out, int $cdOffset, int $cdSize): void
    {
        $zip64 = $cdOffset >= self::ZIP64_LIMIT || $cdSize >= self::ZIP64_LIMIT;
        if ($zip64) {
            $zip64Offset = $cdOffset + $cdSize;
            $record = pack('V', 0x06064b50)
                . pack('P', 44)
                . pack('v', 0x033f)
                . pack('v', 45)
                . pack('V', 0)
                . pack('V', 0)
                . pack('P', 1)
                . pack('P', 1)
                . pack('P', $cdSize)
                . pack('P', $cdOffset);
            $locator = pack('V', 0x07064b50) . pack('V', 0) . pack('P', $zip64Offset) . pack('V', 1);
            self::writeAll($out, $record . $locator);
        }

        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            1,
            1,
            $cdSize >= self::ZIP64_LIMIT ? self::ZIP64_LIMIT : $cdSize,
            $cdOffset >= self::ZIP64_LIMIT ? self::ZIP64_LIMIT : $cdOffset,
            0,
        );
        self::writeAll($out, $eocd);
    }

    /** @param array<string, mixed> $state */
    private static function centralDirectoryOffset(array $state): int
    {
        $extraLength = (bool) ($state['zip64_sizes'] ?? false) ? 31 : 11;
        $headerLength = 30 + strlen(self::ENTRY_NAME) + $extraLength;
        return $headerLength + (int) $state['compressed_size'];
    }

    private static function compressedSize(int $plainSize): int
    {
        return $plainSize + self::SALT_BYTES + 2 + 10;
    }

    /** @return array{key:string,auth:string,verifier:string} */
    private static function derive(string $password, string $salt): array
    {
        $material = hash_pbkdf2('sha1', $password, $salt, self::PBKDF2_ITERATIONS, 66, true);
        if (strlen($material) !== 66) {
            throw new BackupException('Dérivation de la clé d’archive impossible.');
        }
        return [
            'key' => substr($material, 0, 32),
            'auth' => substr($material, 32, 32),
            'verifier' => substr($material, 64, 2),
        ];
    }

    private function salt(): string
    {
        $salt = base64_decode((string) ($this->state['salt'] ?? ''), true);
        if (!is_string($salt) || strlen($salt) !== self::SALT_BYTES) {
            throw new BackupException('Sel de chiffrement invalide.');
        }
        return $salt;
    }

    private static function hmacContext(string $authKey): \HashContext
    {
        $key = self::hmacKey($authKey);
        $context = hash_init('sha1');
        hash_update($context, str_repeat("\x36", 64) ^ $key);
        return $context;
    }

    private static function hmacTail(string $innerDigest, string $authKey): string
    {
        $key = self::hmacKey($authKey);
        return substr(hash('sha1', (str_repeat("\x5c", 64) ^ $key) . $innerDigest, true), 0, 10);
    }

    private static function hmacKey(string $authKey): string
    {
        $key = strlen($authKey) > 64 ? hash('sha1', $authKey, true) : $authKey;
        return str_pad($key, 64, "\0");
    }

    private static function encodeContext(\HashContext $context): string
    {
        return base64_encode(serialize($context));
    }

    private static function decodeContext(string $encoded, string $label): \HashContext
    {
        $raw = base64_decode($encoded, true);
        $context = $raw === false ? false : @unserialize($raw, ['allowed_classes' => [\HashContext::class]]);
        if (!$context instanceof \HashContext) {
            throw new BackupException('Contexte ' . $label . ' de l’enveloppe chiffrée invalide.');
        }
        return $context;
    }

    /** @return array{0:int,1:int} */
    private static function dosTimestamp(): array
    {
        $now = getdate();
        $year = max(1980, min(2107, (int) $now['year']));
        $time = ((int) $now['hours'] << 11) | ((int) $now['minutes'] << 5) | intdiv((int) $now['seconds'], 2);
        $date = (($year - 1980) << 9) | ((int) $now['mon'] << 5) | (int) $now['mday'];
        return [$time, $date];
    }

    /**
     * Blocs compteurs AES-CTR du format WinZip AES : compteur 128 bits
     * little-endian démarrant à 1. OpenSSL ne propose pas ce sens de
     * comptage ; on génère les blocs et on utilise AES-ECB en mode CTR.
     */
    private static function counterBlocks(int $startBlock, int $blocks): string
    {
        $buffer = '';
        $zero12 = str_repeat("\0", 12);
        $zero8 = str_repeat("\0", 8);
        if ($startBlock + $blocks <= 0x100000000) {
            for ($index = 0; $index < $blocks; ++$index) {
                $buffer .= pack('V', $startBlock + $index) . $zero12;
            }
            return $buffer;
        }
        for ($index = 0; $index < $blocks; ++$index) {
            $value = $startBlock + $index;
            if ($value < 0x100000000) {
                $buffer .= pack('V', $value) . $zero12;
            } else {
                $buffer .= pack('V', $value & 0xFFFFFFFF)
                    . pack('V', intdiv($value, 0x100000000))
                    . $zero8;
            }
        }
        return $buffer;
    }

    /** @param resource $handle */
    private static function readExact($handle, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length && !feof($handle)) {
            $part = fread($handle, $length - strlen($buffer));
            if ($part === false) {
                throw new BackupException('Lecture de l’archive interne impossible.');
            }
            if ($part === '') {
                break;
            }
            $buffer .= $part;
        }
        return $buffer;
    }

    /** @param resource $handle */
    private static function writeAll($handle, string $data): void
    {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $count = fwrite($handle, substr($data, $written));
            if ($count === false || $count === 0) {
                throw new BackupException('Écriture de l’enveloppe chiffrée impossible.');
            }
            $written += $count;
        }
    }
}
