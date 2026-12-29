<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/**
 * Primitives cryptographiques du format WinZip AES (AE-2).
 *
 * Le format utilise PBKDF2-HMAC-SHA1 avec 1 000 itérations, AES-256 en mode
 * CTR avec un compteur 128 bits little-endian, et HMAC-SHA1 sur le texte
 * chiffré. Ces fonctions sont partagées par l'écrivain et le lecteur de
 * l'enveloppe : aucune ne dépend de libzip.
 */
final class ZipAesCrypto
{
    public const SALT_BYTES = 16;
    public const PBKDF2_ITERATIONS = 1000;

    public static function available(): bool
    {
        if (!extension_loaded('openssl')) {
            return false;
        }
        $methods = array_map('strtolower', openssl_get_cipher_methods());
        return in_array('aes-256-ecb', $methods, true);
    }

    /**
     * @return array{key:string,auth:string,verifier:string}
     */
    public static function derive(string $password, string $salt): array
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

    /**
     * Chiffre ou déchiffre un morceau AES-CTR. Le compteur WinZip est un
     * entier 128 bits little-endian commençant à 1 ; OpenSSL ne propose pas ce
     * sens de comptage, on lui fournit donc les blocs compteurs et on utilise
     * AES-ECB sur ces blocs.
     */
    public static function streamXor(string $data, int $startBlock, string $key): string
    {
        if ($data === '') {
            return '';
        }
        $blocks = intdiv(strlen($data) + 15, 16);
        $counters = self::counterBlocks($startBlock, $blocks);
        $keystream = openssl_encrypt(
            $counters,
            'aes-256-ecb',
            $key,
            OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING,
        );
        if (!is_string($keystream) || strlen($keystream) !== $blocks * 16) {
            throw new BackupException('Chiffrement AES-256 impossible.');
        }
        return substr($data ^ $keystream, 0, strlen($data));
    }

    public static function counterBlocks(int $startBlock, int $blocks): string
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

    public static function hmacInit(string $authKey): \HashContext
    {
        $key = self::hmacKey($authKey);
        $context = hash_init('sha1');
        hash_update($context, str_repeat("\x36", 64) ^ $key);
        return $context;
    }

    public static function hmacTail(string $innerDigest, string $authKey): string
    {
        $key = self::hmacKey($authKey);
        return substr(hash('sha1', (str_repeat("\x5c", 64) ^ $key) . $innerDigest, true), 0, 10);
    }

    public static function encodeContext(\HashContext $context): string
    {
        return base64_encode(serialize($context));
    }

    public static function decodeContext(string $encoded, string $label): \HashContext
    {
        $raw = base64_decode($encoded, true);
        $context = $raw === false ? false : @unserialize($raw, ['allowed_classes' => [\HashContext::class]]);
        if (!$context instanceof \HashContext) {
            throw new BackupException('Contexte ' . $label . ' invalide.');
        }
        return $context;
    }

    private static function hmacKey(string $authKey): string
    {
        $key = strlen($authKey) > 64 ? hash('sha1', $authKey, true) : $authKey;
        return str_pad($key, 64, "\0");
    }
}
