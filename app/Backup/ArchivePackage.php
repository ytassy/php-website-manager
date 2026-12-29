<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/**
 * Enveloppe chiffrée d'une archive ZIP.
 *
 * L'archive ZIP est d'abord construite normalement (déflate, rapide), puis
 * placée comme unique entrée d'un ZIP externe chiffré en AES-256. Il n'y a
 * donc qu'une seule dérivation de clé par sauvegarde, au lieu d'une par
 * fichier. Le résultat reste un ZIP AES standard, lisible avec 7-Zip ou tout
 * outil supportant WinZip AES (il contient l'archive ZIP interne).
 *
 * L'écriture et la lecture de l'enveloppe chiffrée passent par ZipAesWriter et
 * ZipAesReader, qui n'utilisent que PHP et OpenSSL : une évolution de libzip
 * ne remet pas en cause le chiffrement AES des sauvegardes. ZipArchive reste
 * nécessaire pour construire et lire le ZIP interne non chiffré.
 */
final class ArchivePackage
{
    public const PAYLOAD_ENTRY = 'archive.zip';
    public const CIPHER = 'zip-aes-256';

    public static function available(): bool
    {
        return class_exists(\ZipArchive::class)
            && function_exists('gzinflate')
            && ZipAesCrypto::available();
    }

    public static function wrap(string $innerZipPath, string $outputPath, string $password): void
    {
        if (!self::available()) {
            throw new BackupException('Chiffrement ZIP AES-256 indisponible.');
        }
        if ($password === '') {
            throw new BackupException('Mot de passe d’archive vide.');
        }
        try {
            $state = ZipAesWriter::initialState($innerZipPath, $password);
            $guard = 0;
            do {
                $writer = new ZipAesWriter($innerZipPath, $outputPath, $password, $state);
                $writer->advance(PHP_INT_MAX, null);
                $state = $writer->state();
            } while (!$writer->done() && ++$guard < 1000);
            if (!$writer->done()) {
                throw new BackupException('Chiffrement de l’enveloppe inachevé.');
            }
        } catch (\Throwable $error) {
            @unlink($outputPath);
            throw $error;
        }
    }

    public static function verify(string $outerPath, string $password): void
    {
        $reader = new ZipAesReader($outerPath, $password);
        if ($reader->readRange(0, 4) !== "PK\x03\x04") {
            throw new BackupException('Archive chiffrée invalide.');
        }
    }

    /**
     * Extrait l'archive ZIP interne vers un fichier temporaire, en flux.
     */
    public static function extractPayload(string $outerPath, string $outputZipPath, string $password): void
    {
        try {
            $reader = new ZipAesReader($outerPath, $password);
            $state = $reader->initialState();
            $guard = 0;
            while (!$reader->extractStep($outputZipPath, $state, PHP_INT_MAX, null)) {
                if (++$guard > 1000) {
                    throw new BackupException('Extraction de l’archive inachevée.');
                }
            }
        } catch (\Throwable $error) {
            @unlink($outputZipPath);
            throw $error;
        }
    }

    /**
     * Lit le manifeste du ZIP interne et la taille de ce dernier sans
     * déchiffrer toute l'enveloppe.
     *
     * @return array{manifest:string,inner_size:int}
     */
    public static function readManifest(string $outerPath, string $password): array
    {
        $reader = new ZipAesReader($outerPath, $password);
        $manifest = $reader->readInnerEntry('manifest.json');
        if (!is_string($manifest)) {
            throw new BackupException('Manifeste absent ou illisible.');
        }
        return ['manifest' => $manifest, 'inner_size' => $reader->plainSize()];
    }
}
