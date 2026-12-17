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
}
