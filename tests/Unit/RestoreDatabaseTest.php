<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\RestoreArchive;
use WebsiteManager\Backup\RestoreDatabase;
use WebsiteManager\Backup\RestoreSessionStore;
use WebsiteManager\Backup\RestoreTargets;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\ConfigurationFixture;
use WebsiteManager\Tests\Support\TempDir;

final class RestoreDatabaseTest extends TestCase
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

    public function testPrepareReadsTablesRowsAndObjects(): void
    {
        [$config, $restore, $sessions] = $this->service();
        $archiveDir = $config->archiveDir();
        if (!is_dir($archiveDir)) {
            mkdir($archiveDir, 0700, true);
        }
        $archiveName = 'demo_2026-12-29__00-00-00.zip';
        $jsonl = $this->jsonl();
        $index = [
            'format' => 'wm-db-restore-index',
            'jsonl_sha256' => hash('sha256', $jsonl),
        ];
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archiveDir . DIRECTORY_SEPARATOR . $archiveName, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        self::assertTrue($zip->addFromString('db/base/database.jsonl', $jsonl));
        self::assertTrue($zip->addFromString('db/base/restore-index.json', json_encode($index, JSON_THROW_ON_ERROR)));
        self::assertTrue($zip->addFromString('db/base/info.json', json_encode(['complete' => true], JSON_THROW_ON_ERROR)));
        $zip->close();

        $id = '00000000-0000-4000-8000-000000000010';
        $session = [
            'id' => $id,
            'workdir' => $sessions->workdir($id),
            'archive' => [
                'name' => $archiveName,
                'encrypted' => false,
                'manifest' => [
                    'complete' => true,
                    'sources' => [[
                        'id' => 'base',
                        'type' => 'database',
                        'label' => 'Base',
                        'archive_path' => 'db/base',
                    ]],
                ],
            ],
            'scope' => ['database' => ['sources' => [['source_id' => 'base', 'mode' => 'mirror']]]],
            'progress' => [
                'tables_done' => 0, 'tables_total' => 0,
                'rows_done' => 0, 'rows_total' => 0,
                'objects_done' => 0, 'objects_total' => 0,
            ],
        ];
        $prepare = \Closure::bind(function (array &$session): void {
            $this->prepare($session);
        }, $restore, RestoreDatabase::class);
        $prepare($session);

        $source = $session['db']['sources'][0];
        self::assertSame('base', $source['source_id']);
        self::assertCount(1, $source['tables']);
        self::assertSame('users', $source['tables'][0]['name']);
        self::assertSame(2, $source['tables'][0]['row_count']);
        self::assertSame(0, $source['tables'][0]['rows_done']);
        self::assertGreaterThan(0, $source['tables'][0]['rows_offset']);
        self::assertCount(1, $source['objects']);
        self::assertSame('mirror', $source['mode']);
        self::assertSame('pending', $source['cleanup']['state']);
        self::assertSame(0, $source['cleanup']['total']);
        self::assertSame(1, $session['progress']['tables_total']);
        self::assertSame(2, $session['progress']['rows_total']);
        self::assertSame(1, $session['progress']['objects_total']);
        self::assertFileExists($session['workdir'] . '/database/base/database.jsonl');
        self::assertFileExists($session['workdir'] . '/database/base/restore-index.json');
    }

    public function testTableRestoreInsertsRowsAndTracksProgress(): void
    {
        [$config, $restore, $sessions] = $this->service();
        $id = '00000000-0000-4000-8000-000000000011';
        $session = $this->tableSession($id, 'pending', 0);
        $pdo = new FakeRestorePdo();
        $dbSource = &$session['db']['sources'][0];
        $restoreTable = \Closure::bind(function (array &$session, \PDO $pdo, array &$dbSource, int $index, float $deadline): void {
            $this->restoreTable($session, $pdo, $dbSource, $index, $deadline);
        }, $restore, RestoreDatabase::class);
        $restoreTable($session, $pdo, $dbSource, 0, microtime(true) + 10);

        self::assertSame('done', $dbSource['tables'][0]['state']);
        self::assertSame(2, $dbSource['tables'][0]['rows_done']);
        self::assertSame(2, $session['progress']['rows_done']);
        self::assertSame([[1, 'Alice'], [2, 'Bob']], $pdo->rows['users']);
        self::assertSame(2, $sessions->load($id)['progress']['rows_done']);
    }

    public function testMirrorCleanupDropsAllViewsThenAllTablesBeforeRestore(): void
    {
        [$config, $restore, $sessions] = $this->service();
        $id = '00000000-0000-4000-8000-000000000013';
        $session = $this->tableSession($id, 'pending', 0);
        $session['db']['sources'][0]['mode'] = 'mirror';
        $session['db']['sources'][0]['cleanup'] = [
            'state' => 'pending',
            'total' => 0,
            'done' => 0,
            'items' => [],
        ];
        $pdo = new FakeRestorePdo();
        $pdo->tableList = [
            ['users', 'BASE TABLE'],
            ['extra', 'BASE TABLE'],
            ['v_users', 'VIEW'],
        ];
        $dbSource = &$session['db']['sources'][0];
        $empty = \Closure::bind(function (array &$session, \PDO $pdo, array &$dbSource, float $deadline): void {
            $this->emptyDatabase($session, $pdo, $dbSource, $deadline);
        }, $restore, RestoreDatabase::class);
        $empty($session, $pdo, $dbSource, microtime(true) + 10);

        self::assertSame([
            'DROP VIEW IF EXISTS `v_users`',
            'DROP TABLE IF EXISTS `users`',
            'DROP TABLE IF EXISTS `extra`',
        ], $pdo->executed);
        self::assertSame('done', $dbSource['cleanup']['state']);
        self::assertSame(3, $dbSource['cleanup']['total']);
        self::assertSame(3, $dbSource['cleanup']['done']);
        self::assertSame('done', $sessions->load($id)['db']['sources'][0]['cleanup']['state']);
    }

    public function testMirrorCleanupResumesAfterAnExpiredStep(): void
    {
        [$config, $restore] = $this->service();
        $id = '00000000-0000-4000-8000-000000000014';
        $session = $this->tableSession($id, 'pending', 0);
        $session['db']['sources'][0]['mode'] = 'mirror';
        $session['db']['sources'][0]['cleanup'] = [
            'state' => 'pending',
            'total' => 0,
            'done' => 0,
            'items' => [],
        ];
        $pdo = new FakeRestorePdo();
        $pdo->tableList = [['users', 'BASE TABLE'], ['extra', 'BASE TABLE']];
        $dbSource = &$session['db']['sources'][0];
        $empty = \Closure::bind(function (array &$session, \PDO $pdo, array &$dbSource, float $deadline): void {
            $this->emptyDatabase($session, $pdo, $dbSource, $deadline);
        }, $restore, RestoreDatabase::class);

        $empty($session, $pdo, $dbSource, microtime(true) - 1);
        self::assertSame('running', $dbSource['cleanup']['state']);
        self::assertSame(2, $dbSource['cleanup']['total']);
        self::assertSame(0, $dbSource['cleanup']['done']);
        self::assertSame([], $pdo->executed);

        $empty($session, $pdo, $dbSource, microtime(true) + 10);
        self::assertSame('done', $dbSource['cleanup']['state']);
        self::assertSame(2, $dbSource['cleanup']['done']);
        self::assertCount(2, $pdo->executed);
    }

    public function testTableResumeDoesNotDuplicateRows(): void
    {
        [$config, $restore, $sessions] = $this->service();
        $id = '00000000-0000-4000-8000-000000000012';
        $session = $this->tableSession($id, 'loading', 1);
        $pdo = new FakeRestorePdo();
        $pdo->rows['users'] = [[1, 'Alice']];
        $dbSource = &$session['db']['sources'][0];
        $restoreTable = \Closure::bind(function (array &$session, \PDO $pdo, array &$dbSource, int $index, float $deadline): void {
            $this->restoreTable($session, $pdo, $dbSource, $index, $deadline);
        }, $restore, RestoreDatabase::class);
        $restoreTable($session, $pdo, $dbSource, 0, microtime(true) + 10);

        self::assertSame('done', $dbSource['tables'][0]['state']);
        self::assertSame([[1, 'Alice'], [2, 'Bob']], $pdo->rows['users']);
        self::assertSame(2, $session['progress']['rows_done']);
    }

    /** @return array{0:Configuration,1:RestoreDatabase,2:RestoreSessionStore} */
    private function service(): array
    {
        $config = ConfigurationFixture::make($this->temp->path());
        $backups = new BackupConfiguration($config);
        $sessions = new RestoreSessionStore($config);
        $targets = new RestoreTargets($config, $backups);
        $archive = new RestoreArchive($config, $backups, $targets);

        return [$config, new RestoreDatabase($config, $archive, $targets, $sessions), $sessions];
    }

    /**
     * @return array<string, mixed>
     */
    private function tableSession(string $id, string $state, int $rowsDone): array
    {
        $header = json_encode([
            'type' => 'table',
            'name' => 'users',
            'columns' => ['id', 'name'],
            'sql' => base64_encode('CREATE TABLE `users` (`id` INTEGER PRIMARY KEY, `name` TEXT)'),
        ], JSON_THROW_ON_ERROR) . "\n";
        $jsonlPath = $this->temp->path('database-' . $id . '.jsonl');
        file_put_contents($jsonlPath, $header
            . json_encode(['type' => 'row', 'values' => [1, 'Alice']], JSON_THROW_ON_ERROR) . "\n"
            . json_encode(['type' => 'row', 'values' => [2, 'Bob']], JSON_THROW_ON_ERROR) . "\n"
            . json_encode(['type' => 'end'], JSON_THROW_ON_ERROR) . "\n");

        return [
            'id' => $id,
            'progress' => ['rows_done' => $rowsDone],
            'db' => ['index' => 0, 'sources' => [[
                'source_id' => 'base',
                'jsonl' => $jsonlPath,
                'tables' => [[
                    'name' => 'users',
                    'columns' => ['id', 'name'],
                    'sql' => base64_encode('CREATE TABLE `users` (`id` INTEGER PRIMARY KEY, `name` TEXT)'),
                    'header_offset' => 0,
                    'rows_offset' => strlen($header),
                    'row_count' => 2,
                    'rows_done' => $rowsDone,
                    'state' => $state,
                ]],
                'objects' => [],
                'table_index' => 0,
                'object_index' => 0,
            ]]],
        ];
    }

    private function jsonl(): string
    {
        return json_encode([
            'type' => 'table',
            'name' => 'users',
            'columns' => ['id', 'name'],
            'sql' => base64_encode('CREATE TABLE `users` (`id` INTEGER PRIMARY KEY, `name` TEXT)'),
        ], JSON_THROW_ON_ERROR) . "\n"
            . json_encode(['type' => 'row', 'values' => [1, 'Alice']], JSON_THROW_ON_ERROR) . "\n"
            . json_encode(['type' => 'row', 'values' => [2, 'Bob']], JSON_THROW_ON_ERROR) . "\n"
            . json_encode(['type' => 'object', 'sql' => base64_encode('CREATE VIEW v AS SELECT 1')], JSON_THROW_ON_ERROR) . "\n"
            . json_encode(['type' => 'end'], JSON_THROW_ON_ERROR) . "\n";
    }
}

/** PDO en mémoire minimal pour tester la restauration de tables sans MySQL. */
final class FakeRestorePdo extends \PDO
{
    /** @var array<string, list<list<mixed>>> */
    public array $rows = [];
    /** @var list<array{0:string,1:string}> */
    public array $tableList = [];
    /** @var list<string> */
    public array $executed = [];

    public function __construct()
    {
    }

    public function exec(string $statement): int|false
    {
        $this->executed[] = $statement;
        if (preg_match('/DROP TABLE IF EXISTS `([^`]+)`/', $statement, $match) === 1) {
            $this->rows[$match[1]] = [];
        }
        return 0;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        if (str_contains($query, 'SHOW FULL TABLES')) {
            return new FakeRestoreStatement(null, null, $this->tableList);
        }
        if (preg_match('/SELECT COUNT\(\*\) FROM `([^`]+)`/', $query, $match) === 1) {
            return new FakeRestoreStatement(count($this->rows[$match[1]] ?? []));
        }
        return new FakeRestoreStatement(0);
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if (preg_match('/INSERT INTO `([^`]+)`/', $query, $match) !== 1) {
            return new FakeRestoreStatement();
        }
        $table = $match[1];
        $pdo = $this;
        return new FakeRestoreStatement(null, static function (array $values) use ($pdo, $table): bool {
            $pdo->rows[$table][] = $values;
            return true;
        });
    }

    public function beginTransaction(): bool
    {
        return true;
    }

    public function commit(): bool
    {
        return true;
    }

    public function rollBack(): bool
    {
        return true;
    }
}

/** @internal */
final class FakeRestoreStatement extends \PDOStatement
{
    /** @param \Closure(list<mixed>): bool|null $onExecute
     *  @param list<array<mixed>>|null $rows
     */
    public function __construct(
        private readonly mixed $count = null,
        private readonly ?\Closure $onExecute = null,
        private readonly ?array $rows = null,
    ) {
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->count;
    }

    public function fetchAll(int $mode = \PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows ?? [];
    }

    public function execute(?array $params = null): bool
    {
        return $this->onExecute === null ? true : ($this->onExecute)($params ?? []);
    }
}
