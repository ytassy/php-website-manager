<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\RestoreProgress;

final class RestoreProgressTest extends TestCase
{
    public function testProgressIsDividedBetweenTasksAndFollowsRows(): void
    {
        $session = $this->sessionWithRows(50);
        $result = (new RestoreProgress())->attach($session);

        self::assertSame(76, $result['progress']['percent']);
        self::assertSame(2, $result['progress']['tasks_total']);
        self::assertSame(1, $result['progress']['tasks_done']);
        self::assertSame('done', $result['tasks'][0]['status']);
        self::assertSame('running', $result['tasks'][1]['status']);
        self::assertSame('Table users', $result['tasks'][1]['detail']);
        self::assertSame('Fichiers', $result['tasks'][0]['label']);
        self::assertSame('Base', $result['tasks'][1]['label']);
    }

    public function testProgressNeverReaches100BeforeDone(): void
    {
        $session = $this->sessionWithRows(100);
        $result = (new RestoreProgress())->attach($session);

        self::assertSame(99, $result['progress']['percent']);
        self::assertSame(0.99, $result['tasks'][1]['progress']);
        self::assertSame('running', $result['tasks'][1]['status']);
        self::assertSame('Table users', $result['tasks'][1]['detail']);

        $session['phase'] = 'done';
        $result = (new RestoreProgress())->attach($session);
        self::assertSame(100, $result['progress']['percent']);
        self::assertSame(2, $result['progress']['tasks_done']);
        self::assertSame(['done', 'done'], array_column($result['tasks'], 'status'));
    }

    public function testDatabaseTaskProgressFollowsSqlObjects(): void
    {
        $session = $this->sessionWithRows(100);
        $session['db']['sources'][0]['tables'][0]['state'] = 'done';
        $session['db']['sources'][0]['table_index'] = 1;
        $session['db']['sources'][0]['objects'] = [
            ['sql' => 'view'],
            ['sql' => 'trigger'],
        ];
        $session['db']['sources'][0]['object_index'] = 1;

        $result = (new RestoreProgress())->attach($session);
        self::assertSame(0.975, $result['tasks'][1]['progress']);
        self::assertSame('running', $result['tasks'][1]['status']);
        self::assertSame('Objets SQL (1/2)', $result['tasks'][1]['detail']);
        self::assertSame(99, $result['progress']['percent']);
    }

    public function testEmptyTaskListIsZeroUnlessFinished(): void
    {
        $progress = new RestoreProgress();
        $result = $progress->attach(['phase' => 'prepared', 'scope' => [], 'progress' => []]);
        self::assertSame(0, $result['progress']['percent']);
        self::assertSame(0, $result['progress']['tasks_total']);

        $result = $progress->attach(['phase' => 'done', 'scope' => [], 'progress' => []]);
        self::assertSame(100, $result['progress']['percent']);
    }

    public function testEncryptedSessionAddsDecryptTaskAndShowsItsProgress(): void
    {
        $session = $this->sessionWithRows(0);
        $session['phase'] = 'decrypt';
        $session['archive']['encrypted'] = true;
        $session['archive']['inner_size'] = 1024;
        $session['decrypt'] = ['offset' => 512, 'size' => 1024, 'done' => false];
        $session['files_index'] = 0;
        $session['db']['index'] = 0;

        $result = (new RestoreProgress())->attach($session);

        self::assertSame(3, $result['progress']['tasks_total']);
        self::assertSame('decrypt', $result['tasks'][0]['kind']);
        self::assertSame('running', $result['tasks'][0]['status']);
        self::assertSame(0.5, $result['tasks'][0]['progress']);
        self::assertStringContainsString('512 o / 1,0 Ko', (string) $result['tasks'][0]['detail']);
        self::assertSame(17, $result['progress']['percent']);
    }

    public function testDecryptTaskIsDoneAfterDecryptionPhase(): void
    {
        $session = $this->sessionWithRows(0);
        $session['phase'] = 'files';
        $session['archive']['encrypted'] = true;
        $session['archive']['inner_size'] = 1024;
        $session['decrypt'] = ['offset' => 1024, 'size' => 1024, 'done' => true];
        $session['files_index'] = 0;

        $result = (new RestoreProgress())->attach($session);

        self::assertSame('done', $result['tasks'][0]['status']);
        self::assertSame(1.0, $result['tasks'][0]['progress']);
        self::assertSame(3, $result['progress']['tasks_total']);
    }

    public function testDatabaseMirrorShowsDedicatedCleanupTask(): void
    {
        $session = $this->sessionWithRows(0);
        $session['scope']['database']['sources'][0]['mode'] = 'mirror';
        $session['db']['sources'][0]['mode'] = 'mirror';
        $session['db']['sources'][0]['cleanup'] = [
            'state' => 'running',
            'total' => 4,
            'done' => 2,
            'items' => [],
        ];

        $result = (new RestoreProgress())->attach($session);

        self::assertSame(3, $result['progress']['tasks_total']);
        self::assertSame('database-cleanup', $result['tasks'][1]['kind']);
        self::assertSame('Vidage — Base', $result['tasks'][1]['label']);
        self::assertSame('2 / 4 objets supprimés', $result['tasks'][1]['detail']);
        self::assertSame('running', $result['tasks'][1]['status']);
        self::assertSame(0.5, $result['tasks'][1]['progress']);
        self::assertSame('En attente du vidage de la base', $result['tasks'][2]['detail']);
        self::assertSame('pending', $result['tasks'][2]['status']);
        self::assertSame(50, $result['progress']['percent']);
    }

    public function testDatabaseMirrorTaskContinuesAfterCleanup(): void
    {
        $session = $this->sessionWithRows(50);
        $session['scope']['database']['sources'][0]['mode'] = 'mirror';
        $session['db']['sources'][0]['mode'] = 'mirror';
        $session['db']['sources'][0]['cleanup'] = [
            'state' => 'done',
            'total' => 4,
            'done' => 4,
            'items' => [],
        ];

        $result = (new RestoreProgress())->attach($session);

        self::assertSame('done', $result['tasks'][1]['status']);
        self::assertSame(1.0, $result['tasks'][1]['progress']);
        self::assertSame('running', $result['tasks'][2]['status']);
        self::assertSame('Table users', $result['tasks'][2]['detail']);
        self::assertSame(0.52, $result['tasks'][2]['progress']);
    }

    /** @return array<string, mixed> */
    private function sessionWithRows(int $rowsDone): array
    {
        return [
            'phase' => 'database',
            'archive' => ['manifest' => ['sources' => [
                ['id' => 'fichiers', 'type' => 'dir', 'label' => 'Fichiers'],
                ['id' => 'base', 'type' => 'database', 'label' => 'Base'],
            ]]],
            'scope' => [
                'files' => ['sources' => [
                    ['source_id' => 'fichiers', 'mode' => 'overwrite', 'total' => 10, 'done' => 10],
                ]],
                'database' => ['sources' => [['source_id' => 'base']]],
            ],
            'files_index' => 1,
            'db' => ['index' => 0, 'sources' => [[
                'source_id' => 'base',
                'tables' => [[
                    'name' => 'users',
                    'row_count' => 100,
                    'rows_done' => $rowsDone,
                    'state' => $rowsDone >= 100 ? 'done' : 'loading',
                ]],
                'objects' => [],
                'table_index' => 0,
                'object_index' => 0,
            ]]],
            'progress' => [],
        ];
    }
}
