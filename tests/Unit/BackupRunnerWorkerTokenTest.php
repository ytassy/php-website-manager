<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\BackupRunner;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\TempDir;

final class BackupRunnerWorkerTokenTest extends TestCase
{
    private const TOKEN = 'jeton-de-test-tres-long';

    private TempDir $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    /**
     * @param list<array<string, mixed>> $tokens
     */
    private function runner(array $tokens): BackupRunner
    {
        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
        $values['security']['app_key'] = str_repeat('a', 64);
        $values['security']['worker_tokens'] = $tokens;
        $values['security']['users_file'] = $this->temp->path('users.json');
        $values['app']['data_dir'] = $this->temp->path('var');
        $values['app']['archive_dir'] = $this->temp->path('archives');
        $config = Configuration::fromArray($values, $this->temp->path());

        return new BackupRunner($config, new BackupConfiguration($config));
    }

    /** @param array<string, mixed> $extra */
    private function entry(array $extra = []): array
    {
        return array_replace([
            'id' => 'cron-reprise',
            'hash' => hash('sha256', self::TOKEN),
            'groups' => ['*'],
        ], $extra);
    }

    public function testLegacyTokenWithoutActionsCanRunAndResume(): void
    {
        $runner = $this->runner([$this->entry()]);

        self::assertTrue($runner->verifyWorkerToken(self::TOKEN, null, 'run'));
        self::assertTrue($runner->verifyWorkerToken(self::TOKEN, null, 'pending'));
        self::assertTrue($runner->verifyWorkerToken(self::TOKEN, null));
    }

    public function testPendingOnlyTokenCannotStartBackup(): void
    {
        $runner = $this->runner([$this->entry(['actions' => ['pending']])]);

        self::assertTrue($runner->verifyWorkerToken(self::TOKEN, null, 'pending'));
        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, null, 'run'));
        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, null));
    }

    public function testRunOnlyTokenCannotResumePending(): void
    {
        $runner = $this->runner([$this->entry(['actions' => ['run']])]);

        self::assertTrue($runner->verifyWorkerToken(self::TOKEN, null, 'run'));
        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, null, 'pending'));
    }

    public function testWildcardActionAllowsBothActions(): void
    {
        $runner = $this->runner([$this->entry(['actions' => ['*']])]);

        self::assertTrue($runner->verifyWorkerToken(self::TOKEN, null, 'run'));
        self::assertTrue($runner->verifyWorkerToken(self::TOKEN, null, 'pending'));
    }

    public function testMalformedOrEmptyActionsRefuseEverything(): void
    {
        $runner = $this->runner([
            $this->entry(['id' => 'chaine', 'actions' => 'pending']),
            [
                'id' => 'vide',
                'hash' => hash('sha256', 'autre-jeton'),
                'groups' => ['*'],
                'actions' => [],
            ],
        ]);

        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, null, 'pending'));
        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, null, 'run'));
        self::assertFalse($runner->verifyWorkerToken('autre-jeton', null, 'pending'));
    }

    public function testUnknownActionAndDisabledTokenAreRefused(): void
    {
        $runner = $this->runner([
            $this->entry(['id' => 'inconnue', 'actions' => ['export']]),
            [
                'id' => 'desactive',
                'hash' => hash('sha256', 'desactive'),
                'groups' => ['*'],
                'actions' => ['*'],
                'enabled' => false,
            ],
        ]);

        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, null, 'run'));
        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, null, 'pending'));
        self::assertFalse($runner->verifyWorkerToken('desactive', null, 'pending'));
    }

    public function testActionsCombineWithGroupScope(): void
    {
        $runner = $this->runner([
            $this->entry(['groups' => ['site-a'], 'actions' => ['pending']]),
        ]);

        self::assertTrue($runner->verifyWorkerToken(self::TOKEN, 'site-a', 'pending'));
        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, 'site-b', 'pending'));
        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, null, 'pending'));
        self::assertFalse($runner->verifyWorkerToken(self::TOKEN, 'site-a', 'run'));
    }
}
