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
}
