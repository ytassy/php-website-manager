<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupJobStore;
use WebsiteManager\Tests\Support\TempDir;

final class BackupJobStoreTest extends TestCase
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

    public function testStaleRunningJobBecomesInterruptedWithoutLock(): void
    {
        $store = new BackupJobStore($this->temp->path());
        $job = $store->create('site', 'ui');
        $job['status'] = 'running';
        $job['heartbeat_at'] = gmdate('c', time() - 600);
        $store->write($job);

        self::assertSame('interrupted', $store->get((string) $job['id'])['status']);
    }

    public function testVerifyTokenDoesNotRefreshTheJob(): void
    {
        $store = new BackupJobStore($this->temp->path());
        $job = $store->create('site', 'ui');
        $job['status'] = 'running';
        $job['heartbeat_at'] = gmdate('c', time() - 600);
        $store->write($job);

        self::assertFalse($store->verifyToken((string) $job['id'], 'mauvais-jeton'));
        $raw = json_decode(
            (string) file_get_contents($this->temp->path('jobs/' . $job['id'] . '.json')),
            true,
        );
        self::assertIsArray($raw);
        self::assertSame('running', $raw['status']);

        // get(), lui, applique normalement la transition.
        self::assertSame('interrupted', $store->get((string) $job['id'])['status']);
    }

    public function testFindPendingCanBeScopedToGroup(): void
    {
        $store = new BackupJobStore($this->temp->path());
        $store->create('site-a', 'ui');
        $store->create('site-b', 'ui');

        self::assertSame('site-a', $store->findPending('site-a')['group'] ?? null);
        self::assertSame('site-b', $store->findPending('site-b')['group'] ?? null);
        self::assertNull($store->findPending('site-c'));
        self::assertNotNull($store->findPending());
    }

    public function testStaleRunningJobStaysRunningWhileLockIsHeld(): void
    {
        $store = new BackupJobStore($this->temp->path());
        $job = $store->create('site', 'ui');
        $job['status'] = 'running';
        $job['heartbeat_at'] = gmdate('c', time() - 600);
        $store->write($job);

        $locks = $store->acquireLocks('site');
        try {
            self::assertSame('running', $store->get((string) $job['id'])['status']);
        } finally {
            $store->releaseLocks($locks);
        }

        self::assertSame('interrupted', $store->get((string) $job['id'])['status']);
    }

    public function testPruneRemovesOldTerminalJobsAndTheirFilesButKeepsActiveOnes(): void
    {
        $store = new BackupJobStore($this->temp->path());
        $old = $store->create('site', 'ui');
        $old['status'] = 'succeeded';
        $old['created_at'] = gmdate('c', time() - 8 * 86400);
        $old['finished_at'] = gmdate('c', time() - 8 * 86400);
        $store->write($old);
        $store->appendLog((string) $old['id'], 'info', 'ancien journal');
        $store->requestCancel((string) $old['id']);

        $fresh = $store->create('site', 'ui');
        $fresh['status'] = 'failed';
        $fresh['finished_at'] = gmdate('c', time() - 60);
        $store->write($fresh);

        $running = $store->create('site', 'ui');
        $running['status'] = 'running';
        $running['heartbeat_at'] = gmdate('c');
        $store->write($running);
        $pending = $store->create('site', 'ui');

        $result = $store->prune(7, 0);

        self::assertSame([(string) $old['id']], $result['ids']);
        self::assertSame(1, $result['logs']);
        self::assertFileDoesNotExist($this->temp->path('jobs/' . $old['id'] . '.json'));
        self::assertFileDoesNotExist($this->temp->path('jobs/logs/' . $old['id'] . '.jsonl'));
        self::assertFileDoesNotExist($this->temp->path('jobs/' . $old['id'] . '.json.cancel'));
        self::assertFileExists($this->temp->path('jobs/' . $fresh['id'] . '.json'));
        self::assertFileExists($this->temp->path('jobs/' . $running['id'] . '.json'));
        self::assertFileExists($this->temp->path('jobs/' . $pending['id'] . '.json'));
    }

    public function testPruneKeepsOnlyTheNewestTerminalJobs(): void
    {
        $store = new BackupJobStore($this->temp->path());
        $jobs = [];
        foreach ([30, 20, 10] as $ageSeconds) {
            $job = $store->create('site', 'ui');
            $job['status'] = 'succeeded';
            $job['created_at'] = gmdate('c', time() - $ageSeconds);
            $job['finished_at'] = gmdate('c', time() - $ageSeconds);
            $store->write($job);
            $jobs[] = (string) $job['id'];
        }
        $pending = $store->create('site', 'ui');

        $result = $store->prune(0, 2);

        self::assertSame([$jobs[0]], $result['ids']);
        self::assertFileDoesNotExist($this->temp->path('jobs/' . $jobs[0] . '.json'));
        self::assertFileExists($this->temp->path('jobs/' . $jobs[1] . '.json'));
        self::assertFileExists($this->temp->path('jobs/' . $jobs[2] . '.json'));
        self::assertFileExists($this->temp->path('jobs/' . $pending['id'] . '.json'));
    }

    public function testPurgeTerminalKeepsPendingAndRunningJobs(): void
    {
        $store = new BackupJobStore($this->temp->path());
        $completed = $store->create('site', 'ui');
        $completed['status'] = 'cancelled';
        $completed['finished_at'] = gmdate('c');
        $store->write($completed);
        $running = $store->create('site', 'ui');
        $running['status'] = 'running';
        $running['heartbeat_at'] = gmdate('c');
        $store->write($running);
        $pending = $store->create('site', 'ui');

        $result = $store->purgeTerminal();

        self::assertSame([(string) $completed['id']], $result['ids']);
        self::assertFileDoesNotExist($this->temp->path('jobs/' . $completed['id'] . '.json'));
        self::assertFileExists($this->temp->path('jobs/' . $running['id'] . '.json'));
        self::assertFileExists($this->temp->path('jobs/' . $pending['id'] . '.json'));
    }

    public function testPruneRemovesOrphanLogs(): void
    {
        $store = new BackupJobStore($this->temp->path());
        $store->appendLog('00000000-0000-4000-8000-000000000000', 'info', 'orphelin');
        $log = $this->temp->path('jobs/logs/00000000-0000-4000-8000-000000000000.jsonl');
        self::assertFileExists($log);

        $result = $store->prune(0, 0);

        self::assertSame(1, $result['logs']);
        self::assertFileDoesNotExist($log);
    }

    public function testJobLogIsCappedToTheConfiguredSize(): void
    {
        $store = new BackupJobStore($this->temp->path(), 400);
        $job = $store->create('site', 'ui');
        $id = (string) $job['id'];
        for ($index = 0; $index < 30; ++$index) {
            $store->appendLog($id, 'info', str_repeat('x', 50) . ' ' . $index);
        }

        $path = $this->temp->path('jobs/logs/' . $id . '.jsonl');
        self::assertFileExists($path);
        self::assertLessThanOrEqual(400, (int) filesize($path));
        $logs = $store->logs($id, 100);
        self::assertNotEmpty($logs);
        self::assertStringEndsWith('29', (string) ($logs[count($logs) - 1]['message'] ?? ''));
    }
}
