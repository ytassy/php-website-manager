<?php

declare(strict_types=1);

namespace WebsiteManager\Support;

/** Mot de passe temporaire lisible, généré cryptographiquement. */
final class PasswordGenerator
{
    private const ALPHABET = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function generate(int $length = 20): string
    {
        if ($length < 16 || $length > 128) {
            $length = 20;
        }
        $value = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < $length; ++$i) {
            $value .= self::ALPHABET[random_int(0, $max)];
        }
        return $value;
    }
}
