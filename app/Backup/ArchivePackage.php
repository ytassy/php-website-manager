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
 */
final class ArchivePackage
{
    public const PAYLOAD_ENTRY = 'archive.zip';
    public const CIPHER = 'zip-aes-256';

    public static function available(): bool
    {
        return class_exists(\ZipArchive::class) && defined('ZipArchive::EM_AES_256');
    }

    public static function wrap(string $innerZipPath, string $outputPath, string $password): void
    {
        if (!self::available()) {
            throw new BackupException('Chiffrement ZIP AES-256 indisponible.');
        }
        if ($password === '') {
            throw new BackupException('Mot de passe d’archive vide.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($outputPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new BackupException('Création de l’enveloppe chiffrée impossible.');
        }
        try {
            if (!$zip->addFile($innerZipPath, self::PAYLOAD_ENTRY)) {
                throw new BackupException('Ajout de l’archive dans l’enveloppe impossible.');
            }
            // L'archive interne est déjà compressée : aucune double compression.
            if (!$zip->setCompressionName(self::PAYLOAD_ENTRY, \ZipArchive::CM_STORE)) {
                throw new BackupException('Configuration de compression de l’enveloppe impossible.');
            }
            if (!$zip->setEncryptionName(self::PAYLOAD_ENTRY, \ZipArchive::EM_AES_256, $password)) {
                throw new BackupException('Chiffrement ZIP AES-256 impossible.');
            }
            if (!$zip->close()) {
                throw new BackupException('Fermeture de l’enveloppe chiffrée impossible.');
            }
        } catch (\Throwable $error) {
            @$zip->close();
            @unlink($outputPath);
            throw $error;
        }
    }

    public static function verify(string $outerPath, string $password): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($outerPath) !== true) {
            throw new BackupException('Enveloppe chiffrée illisible.');
        }
        try {
            if (!$zip->setPassword($password)) {
                throw new BackupException('Mot de passe d’archive refusé.');
            }
            $stream = $zip->getStream(self::PAYLOAD_ENTRY);
            if ($stream === false) {
                throw new BackupException('Archive chiffrée illisible ou clé incorrecte.');
            }
            $head = fread($stream, 4);
            fclose($stream);
            if ($head !== "PK\x03\x04") {
                throw new BackupException('Archive chiffrée invalide.');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Extrait l'archive ZIP interne vers un fichier temporaire, en flux.
     */
    public static function extractPayload(string $outerPath, string $outputZipPath, string $password): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($outerPath) !== true) {
            throw new BackupException('Archive chiffrée illisible.');
        }
        $out = null;
        $stream = null;
        try {
            if ($password === '' || !$zip->setPassword($password)) {
                throw new BackupException('Archive chiffrée illisible ou clé incorrecte.');
            }
            $stream = $zip->getStream(self::PAYLOAD_ENTRY);
            if ($stream === false) {
                throw new BackupException('Archive chiffrée illisible ou clé incorrecte.');
            }
            $out = @fopen($outputZipPath, 'wb');
            if ($out === false) {
                throw new BackupException('Extraction de l’archive impossible.');
            }
            while (!feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false) {
                    throw new BackupException('Lecture de l’archive chiffrée impossible.');
                }
                if ($chunk === '') {
                    continue;
                }
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new BackupException('Extraction de l’archive impossible.');
                }
            }
        } catch (\Throwable $error) {
            @unlink($outputZipPath);
            throw $error;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            $zip->close();
        }
    }
}
