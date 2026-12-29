<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Backup\BackupJobStore;
use WebsiteManager\Backup\BackupRunner;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\TempDir;

final class BackupRunnerJobTest extends TestCase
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

    /** @param array<string, mixed> $backupOverrides */
    private function runner(string $site, array $backupOverrides = []): BackupRunner
    {
        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
        $values['security']['app_key'] = str_repeat('a', 64);
        $values['app']['data_dir'] = $this->temp->path('var');
        $values['app']['archive_dir'] = $this->temp->path('archives');
        $values['security']['users_file'] = $this->temp->path('users.json');
        $values['backups']['encryption']['enabled'] = false;
        $values['backups']['tmp_min_free_bytes'] = 0;
        $values['backups']['files_per_step'] = 3;
        // La majorité des tests CLI attendent une construction complète ;
        // le mode par étapes par défaut est couvert séparément.
        $values['backups']['single_step'] = true;
        if ($backupOverrides !== []) {
            $values['backups'] = array_replace($values['backups'], $backupOverrides);
        }
        $values['backups']['groups'] = [
            'site-test' => [
                'label' => 'Site test',
                'enabled' => true,
                'sources' => [[
                    'type' => 'dir',
                    'id' => 'fichiers',
                    'label' => 'Fichiers',
                    'path' => $site,
                    'archive_path' => 'files/site',
                ]],
            ],
        ];
        $config = Configuration::fromArray($values, $this->temp->path());

        return new BackupRunner($config, new BackupConfiguration($config));
    }

    public function testCliRunBuildsAndPublishesTheArchive(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        for ($index = 0; $index < 7; ++$index) {
            file_put_contents($site . '/f' . $index . '.txt', 'contenu ' . $index);
        }

        $job = $this->runner($site)->runGroup('site-test', 'cli');
        self::assertSame('succeeded', $job['status']);
        self::assertIsArray($job['archive']);
        self::assertFileExists($this->temp->path('archives/' . (string) $job['archive']['archive']));
        self::assertSame(7, $job['archive']['files']);
        self::assertNull($job['build'] ?? null);
    }

    public function testCompletedJobStillRequiresAuthorization(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        file_put_contents($site . '/f.txt', 'contenu');
        $runner = $this->runner($site);
        $job = $runner->runGroup('site-test', 'cli');
        self::assertSame('succeeded', $job['status']);

        $this->expectException(BackupException::class);
        $runner->runJob((string) $job['id']);
    }

    public function testCancelPendingJobMarksItCancelledAndRemovesTemporaryFiles(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        file_put_contents($site . '/f.txt', 'contenu');
        $runner = $this->runner($site);
        $store = new BackupJobStore($this->temp->path('var'));
        $created = $store->create('site-test', 'ui');
        $id = (string) $created['id'];
        $tmp = $this->temp->path('var/tmp/backup-' . $id . '/archive.zip');
        self::assertTrue(mkdir(dirname($tmp), 0700, true));
        file_put_contents($tmp, 'temporaire');

        $job = $runner->cancel($id);

        self::assertSame('cancelled', $job['status']);
        self::assertFileDoesNotExist($tmp);
        self::assertFalse($store->isCancelRequested($id));
        self::assertSame('cancelled', $store->get($id)['status']);
    }

    public function testResumingAStepKeepsItsPhaseAndLogsPreflightOnce(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        for ($index = 0; $index < 25; ++$index) {
            file_put_contents($site . '/f' . $index . '.txt', 'contenu ' . $index);
        }
        $runner = $this->runner($site, [
            'single_step' => false,
            'files_per_step' => 10,
        ]);

        $job = $runner->runGroup('site-test', 'cli');
        self::assertSame('pending', $job['status']);
        self::assertNotSame('preflight', $job['phase']);

        $id = (string) $job['id'];
        // Deuxième étape bornée : la construction reprend sans repasser par
        // le préflight ni afficher « Préparation ».
        $resumed = $runner->runJob($id, null, true);
        self::assertNotSame('preflight', $resumed['phase']);

        $messages = array_map(
            static fn (array $line): string => (string) ($line['message'] ?? ''),
            $runner->job($id)['logs'],
        );
        self::assertSame(1, count(array_filter(
            $messages,
            static fn (string $message): bool => $message === 'Préflight de la sauvegarde.',
        )));
    }

    public function testCancelPendingJobRespectsRequestedMarkerBeforeWork(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        file_put_contents($site . '/f.txt', 'contenu');
        $runner = $this->runner($site);
        $store = new BackupJobStore($this->temp->path('var'));
        $created = $store->create('site-test', 'ui');
        $id = (string) $created['id'];
        $store->requestCancel($id);

        $job = $runner->runJob($id, null, true);

        self::assertSame('cancelled', $job['status']);
        self::assertFalse($store->isCancelRequested($id));
    }

    public function testCancelTerminalJobLeavesItUnchanged(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        file_put_contents($site . '/f.txt', 'contenu');
        $runner = $this->runner($site);
        $job = $runner->runGroup('site-test', 'cli');
        self::assertSame('succeeded', $job['status']);
        $store = new BackupJobStore($this->temp->path('var'));

        $cancelled = $runner->cancel((string) $job['id']);

        self::assertSame('succeeded', $cancelled['status']);
        self::assertFalse($store->isCancelRequested((string) $job['id']));
    }

    public function testPurgeJobsRemovesTerminalJobsAndTemporaryFilesButKeepsActiveOnes(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        file_put_contents($site . '/f.txt', 'contenu');
        $runner = $this->runner($site);
        $store = new BackupJobStore($this->temp->path('var'));
        $done = $runner->runGroup('site-test', 'cli');
        self::assertSame('succeeded', $done['status']);
        $doneTemp = $this->temp->path('var/tmp/backup-' . $done['id'] . '/archive.zip');
        self::assertTrue(mkdir(dirname($doneTemp), 0700, true));
        file_put_contents($doneTemp, 'temporaire');

        $running = $store->create('site-test', 'ui');
        $running['status'] = 'running';
        $running['heartbeat_at'] = gmdate('c');
        $store->write($running);
        $pending = $store->create('site-test', 'ui');

        $result = $runner->purgeJobs();

        self::assertSame(1, $result['purged']);
        self::assertFileDoesNotExist($this->temp->path('var/jobs/' . $done['id'] . '.json'));
        self::assertFileDoesNotExist($this->temp->path('var/jobs/logs/' . $done['id'] . '.jsonl'));
        self::assertFileDoesNotExist($doneTemp);
        self::assertFileExists($this->temp->path('var/jobs/' . $running['id'] . '.json'));
        self::assertFileExists($this->temp->path('var/jobs/' . $pending['id'] . '.json'));
        self::assertSame('running', $store->get((string) $running['id'])['status']);
        self::assertSame('pending', $store->get((string) $pending['id'])['status']);
    }

    public function testJobListingAppliesRetentionLimits(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        file_put_contents($site . '/f.txt', 'contenu');
        $runner = $this->runner($site, [
            'job_retention' => ['days' => 7, 'max_jobs' => 2, 'max_log_bytes' => 1048576],
        ]);
        $store = new BackupJobStore($this->temp->path('var'));
        $ids = [];
        foreach ([30, 20, 10] as $ageSeconds) {
            $job = $store->create('site-test', 'ui');
            $job['status'] = 'succeeded';
            $job['created_at'] = gmdate('c', time() - $ageSeconds);
            $job['finished_at'] = gmdate('c', time() - $ageSeconds);
            $store->write($job);
            $ids[] = (string) $job['id'];
        }

        $jobs = $runner->jobs();

        self::assertCount(2, $jobs);
        self::assertFileDoesNotExist($this->temp->path('var/jobs/' . $ids[0] . '.json'));
        self::assertFileExists($this->temp->path('var/jobs/' . $ids[1] . '.json'));
        self::assertFileExists($this->temp->path('var/jobs/' . $ids[2] . '.json'));
    }
}
