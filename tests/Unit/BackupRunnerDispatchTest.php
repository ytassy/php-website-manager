<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\BackupRunner;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\TempDir;

final class BackupRunnerDispatchTest extends TestCase
{
    private TempDir $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    private function runner(): BackupRunner
    {
        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
        $values['security']['app_key'] = str_repeat('a', 64);
        $values['app']['data_dir'] = $this->temp->path('var');
        $values['app']['archive_dir'] = $this->temp->path('archives');
        $values['security']['users_file'] = $this->temp->path('users.json');
        $config = Configuration::fromArray($values, $this->temp->path());

        return new BackupRunner($config, new BackupConfiguration($config));
    }

    public function testSignedUrlIsScopedAndExpires(): void
    {
        $runner = $this->runner();
        $id = str_repeat('a', 36);
        $url = $runner->signedRunUrl($id);
        self::assertStringContainsString('/runjobs.php?job=', $url);

        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame($id, $query['job'] ?? null);
        self::assertIsString($query['sig'] ?? null);
        $expires = (int) ($query['exp'] ?? 0);
        self::assertTrue($runner->verifyDispatch($id, (string) $query['sig'], $expires));
        self::assertFalse($runner->verifyDispatch($id, str_repeat('0', 64), $expires));
        self::assertFalse($runner->verifyDispatch($id, (string) $query['sig'], $expires - 1));
        self::assertFalse($runner->verifyDispatch(str_repeat('b', 36), (string) $query['sig'], $expires));
    }

    public function testPendingAndFailedJobsExposeALaunchUrl(): void
    {
        $runner = $this->runner();
        $base = ['id' => str_repeat('a', 36), 'token_hash' => 'secret', 'status' => 'pending'];
        $pending = $runner->publicJob($base);
        self::assertArrayNotHasKey('token_hash', $pending);
        self::assertArrayHasKey('run_url', $pending);
        self::assertArrayHasKey('worker_url', $pending);

        $failed = $runner->publicJob(['status' => 'failed'] + $base);
        self::assertArrayHasKey('run_url', $failed);

        $done = $runner->publicJob(['status' => 'succeeded'] + $base);
        self::assertArrayNotHasKey('run_url', $done);
    }

    public function testPublicJobExposesPhasesApplicableToItsGroup(): void
    {
        $runner = $this->runner();
        $base = [
            'id' => str_repeat('a', 36),
            'group' => 'site-principal',
            'progress' => ['percent' => 45],
        ];

        $running = $runner->publicJob([
            'status' => 'running',
            'phase' => 'collect',
        ] + $base);
        self::assertIsArray($running['phases'] ?? null);
        $byId = array_column($running['phases'], null, 'id');
        self::assertArrayHasKey('encrypt', $byId, 'Le groupe de test chiffre ses archives.');
        self::assertArrayHasKey('upload', $byId, 'Le groupe de test envoie vers S3.');
        self::assertSame('running', $byId['collect']['status']);
        self::assertSame(0.5, $byId['collect']['progress']);
        self::assertSame('done', $byId['plan']['status']);

        // Une tâche terminée sans archive chiffrée ni envoi S3 ne doit pas
        // afficher ces phases, même si la configuration du groupe a changé.
        $done = $runner->publicJob([
            'status' => 'succeeded',
            'phase' => 'done',
            'progress' => ['percent' => 100],
            'archive' => ['encrypted' => false],
        ] + $base);
        $doneById = array_column($done['phases'], null, 'id');
        self::assertArrayNotHasKey('encrypt', $doneById);
        self::assertArrayNotHasKey('upload', $doneById);
    }
}
