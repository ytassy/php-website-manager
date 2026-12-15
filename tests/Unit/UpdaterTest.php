<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WebsiteManager\Updater\Updater;

require_once dirname(__DIR__, 2) . '/updater/Updater.php';

final class UpdaterTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function safePaths(): array
    {
        return [
            'fichier public' => ['public/ancien-fichier.php'],
            'asset public' => ['public/assets/js/ancien-hash.js'],
            'dossier public' => ['public/old-feature/fichier.txt'],
            'cache var' => ['var/cache/ancienne-cle.json'],
            'journal var' => ['var/logs/ancien.jsonl'],
        ];
    }

    #[DataProvider('safePaths')]
    public function testSafePathsAreAccepted(string $path): void
    {
        $result = Updater::validateRemovalPath($path);

        self::assertTrue($result['ok'], $result['reason']);
        self::assertSame($path, $result['path']);
    }

    /** @return array<string, array{string}> */
    public static function protectedPaths(): array
    {
        return [
            'htaccess' => ['public/.htaccess'],
            'htpasswd' => ['public/.htpasswd'],
            'user ini' => ['public/.user.ini'],
            'updater runtime' => ['public/updater_0123456789abcdef'],
            'etat updater' => ['var/updates/0123456789abcdef/state.json'],
        ];
    }

    #[DataProvider('protectedPaths')]
    public function testProtectedPathsAreRejected(string $path): void
    {
        $result = Updater::validateRemovalPath($path);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('protégé', $result['reason']);
    }

    /** @return array<string, array{string}> */
    public static function invalidPaths(): array
    {
        return [
            'config' => ['config/users.json'],
            'racine public' => ['public'],
            'racine var' => ['var'],
            'traversée' => ['../public/x'],
            'traversée interne' => ['public/../var/x'],
            'absolu' => ['/etc/passwd'],
            'antislash' => ['public\\x'],
            'segment vide' => ['public//x'],
            'segment point' => ['public/./x'],
            'vide' => [''],
        ];
    }

    #[DataProvider('invalidPaths')]
    public function testInvalidPathsAreRejected(string $path): void
    {
        $result = Updater::validateRemovalPath($path);

        self::assertFalse($result['ok']);
        self::assertSame('', $result['path']);
    }
}
