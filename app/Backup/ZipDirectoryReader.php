<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/**
 * Lecture du répertoire central d'un ZIP via un accès aléatoire.
 *
 * Utilisé pour lire l'enveloppe AES (fichier local) et pour lire le manifeste
 * du ZIP interne sans déchiffrer toute l'enveloppe. Seuls les formats ZIP32 et
 * ZIP64 sont acceptés ; le chiffrement AES de l'enveloppe est traité par
 * ZipAesReader, pas ici.
 */
final class ZipDirectoryReader
{
    /** @param \Closure(int, int): string $readRange */
    public function __construct(
        private readonly \Closure $readRange,
        private readonly int $size,
    ) {
        if ($size < 22) {
            throw new BackupException('ZIP invalide ou tronqué.');
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $name): ?array
    {
        $end = $this->endOfCentralDirectory();
        $directory = $this->bytes($end['offset'], $end['size']);
        $position = 0;
        $length = strlen($directory);

        while ($position + 46 <= $length) {
            if ($this->u32($directory, $position) !== 0x02014b50) {
                throw new BackupException('Répertoire central ZIP invalide.');
            }
            $fixed = unpack(
                'vversionMade/vversionNeeded/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vuncompressed'
                . '/vnameLength/vextraLength/vcommentLength/vdiskStart/vinternal/Vexternal/VlocalOffset',
                substr($directory, $position + 4, 42),
            );
            if ($fixed === false) {
                throw new BackupException('Entrée du répertoire central ZIP invalide.');
            }

            $nameLength = (int) $fixed['nameLength'];
            $extraLength = (int) $fixed['extraLength'];
            $commentLength = (int) $fixed['commentLength'];
            $entryName = substr($directory, $position + 46, $nameLength);

            if ($entryName === $name) {
                $extra = substr($directory, $position + 46 + $nameLength, $extraLength);
                $e = self::parseExtra($extra);
                $uncompressed = (int) $fixed['uncompressed'];
                $compressed = (int) $fixed['compressed'];
                $localOffset = (int) $fixed['localOffset'];

                if ($e['zip64'] !== null) {
                    $data = $e['zip64'];
                    $cursor = 0;
                    if ((int) $fixed['uncompressed'] === 0xFFFFFFFF) {
                        $uncompressed = $this->u64($data, $cursor);
                        $cursor += 8;
                    }
                    if ((int) $fixed['compressed'] === 0xFFFFFFFF) {
                        $compressed = $this->u64($data, $cursor);
                        $cursor += 8;
                    }
                    if ((int) $fixed['localOffset'] === 0xFFFFFFFF) {
                        $localOffset = $this->u64($data, $cursor);
                        $cursor += 8;
                    }
                }

                return [
                    'name' => $entryName,
                    'flags' => (int) $fixed['flags'],
                    'method' => (int) $fixed['method'],
                    'crc' => (int) $fixed['crc'],
                    'compressed' => $compressed,
                    'uncompressed' => $uncompressed,
                    'localOffset' => $localOffset,
                    'extra' => $extra,
                    'aes' => $e['aes'],
                ];
            }

            $position += 46 + $nameLength + $extraLength + $commentLength;
        }
        return null;
    }

    /**
     * Lit et décompresse une entrée du ZIP (hors AES).
     */
    public function readEntry(string $name): ?string
    {
        $entry = $this->find($name);
        if ($entry === null) {
            return null;
        }
        $dataOffset = $this->localDataOffset((int) $entry['localOffset']);
        $compressed = $this->bytes($dataOffset, (int) $entry['compressed']);
        $method = (int) $entry['method'];
        if ($method === 0) {
            $plain = $compressed;
        } elseif ($method === 8) {
            $plain = @gzinflate($compressed);
            if (!is_string($plain)) {
                throw new BackupException('Entrée ZIP interne illisible.');
            }
        } else {
            throw new BackupException('Méthode de compression ZIP non prise en charge : ' . $method . '.');
        }
        $expected = (int) $entry['uncompressed'];
        if ($expected >= 0 && strlen($plain) !== $expected) {
            throw new BackupException('Taille décompressée ZIP incohérente.');
        }
        return $plain;
    }

    public function localDataOffset(int $localOffset): int
    {
        $header = $this->bytes($localOffset, 30);
        if ($this->u32($header, 0) !== 0x04034b50) {
            throw new BackupException('En-tête local ZIP invalide.');
        }
        return $localOffset + 30 + $this->u16($header, 26) + $this->u16($header, 28);
    }

    /**
     * @return array{offset:int,size:int,entries:int}
     */
    private function endOfCentralDirectory(): array
    {
        $tailLength = min($this->size, 22 + 65535);
        $tailOffset = $this->size - $tailLength;
        $tail = $this->bytes($tailOffset, $tailLength);

        $position = strrpos($tail, "PK\x05\x06");
        $eocd = null;
        while ($position !== false) {
            if ($position + 22 <= strlen($tail)) {
                $commentLength = $this->u16($tail, $position + 20);
                if ($position + 22 + $commentLength === strlen($tail)) {
                    $parsed = unpack(
                        'vdisk/vdirectoryDisk/ventriesDisk/ventries/VdirectorySize/VdirectoryOffset/vcommentLength',
                        substr($tail, $position + 4, 18),
                    );
                    if ($parsed !== false) {
                        $eocd = $parsed;
                        break;
                    }
                }
            }
            $position = $position > 0 ? strrpos(substr($tail, 0, $position), "PK\x05\x06") : false;
        }
        if ($eocd === null) {
            throw new BackupException('Fin de répertoire central ZIP introuvable.');
        }

        if ((int) $eocd['disk'] !== 0 || (int) $eocd['directoryDisk'] !== 0) {
            throw new BackupException('ZIP multi-disques non pris en charge.');
        }

        $entries = (int) $eocd['entries'];
        $size = (int) $eocd['directorySize'];
        $offset = (int) $eocd['directoryOffset'];
        $needsZip64 = $entries === 0xFFFF || $size === 0xFFFFFFFF || $offset === 0xFFFFFFFF;
        if (!$needsZip64) {
            return ['offset' => $offset, 'size' => $size, 'entries' => $entries];
        }

        $eocdAbsolute = $tailOffset + $position;
        $locator = $this->bytes($eocdAbsolute - 20, 20);
        if ($this->u32($locator, 0) !== 0x07064b50) {
            throw new BackupException('Localisateur ZIP64 introuvable.');
        }
        $zip64Offset = $this->u64($locator, 8);
        $record = $this->bytes($zip64Offset, 56);
        if ($this->u32($record, 0) !== 0x06064b50) {
            throw new BackupException('Enregistrement ZIP64 invalide.');
        }
        return [
            'offset' => $this->u64($record, 48),
            'size' => $this->u64($record, 40),
            'entries' => $this->u64($record, 32),
        ];
    }

    /**
     * @return array{zip64:?string,aes:?array<string,int|string>}
     */
    private static function parseExtra(string $extra): array
    {
        $zip64 = null;
        $aes = null;
        $offset = 0;
        $length = strlen($extra);
        while ($offset + 4 <= $length) {
            $id = unpack('v', substr($extra, $offset, 2));
            $size = unpack('v', substr($extra, $offset + 2, 2));
            if ($id === false || $size === false) {
                break;
            }
            $data = substr($extra, $offset + 4, (int) $size[1]);
            if ((int) $id[1] === 0x0001) {
                $zip64 = $data;
            } elseif ((int) $id[1] === 0x9901 && strlen($data) >= 7) {
                $aes = [
                    'version' => unpack('v', substr($data, 0, 2))[1] ?? 0,
                    'vendor' => substr($data, 2, 2),
                    'strength' => ord($data[4]),
                    'method' => unpack('v', substr($data, 5, 2))[1] ?? 0,
                ];
            }
            $offset += 4 + (int) $size[1];
        }
        return ['zip64' => $zip64, 'aes' => $aes];
    }

    private function bytes(int $offset, int $length): string
    {
        if ($length === 0) {
            return '';
        }
        if ($offset < 0 || $length < 0 || $offset + $length > $this->size) {
            throw new BackupException('Lecture ZIP hors limites.');
        }
        $data = ($this->readRange)($offset, $length);
        if (strlen($data) !== $length) {
            throw new BackupException('Lecture ZIP incomplète.');
        }
        return $data;
    }

    private function u16(string $data, int $offset): int
    {
        $value = unpack('v', substr($data, $offset, 2));
        if ($value === false) {
            throw new BackupException('Données ZIP invalides.');
        }
        return (int) $value[1];
    }

    private function u32(string $data, int $offset): int
    {
        $value = unpack('V', substr($data, $offset, 4));
        if ($value === false) {
            throw new BackupException('Données ZIP invalides.');
        }
        return (int) $value[1];
    }

    private function u64(string $data, int $offset): int
    {
        $value = unpack('P', substr($data, $offset, 8));
        if ($value === false) {
            throw new BackupException('Données ZIP64 invalides.');
        }
        return (int) $value[1];
    }
}
