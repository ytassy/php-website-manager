<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use PDO;
use PDOException;
use RuntimeException;

/** Export MariaDB en JSONL canonique + SQL dérivé du même instantané. */
final class DatabaseDumper
{
    /** @var array<string, mixed> */
    private array $source;

    /** @param array<string, mixed> $source */
    public function __construct(array $source, private readonly string $destination, private readonly string $definerPolicy = 'strip')
    {
        $this->source = $source;
    }

    /**
     * @param callable(int,int,int,?string):void|null $heartbeat
     *        reçoit les tables terminées, le total, les lignes exportées et la
     *        table en cours.
     * @return array<string, mixed>
     */
    public function dump(?callable $heartbeat = null): array
    {
        $host = (string) ($this->source['host'] ?? '127.0.0.1');
        $port = (int) ($this->source['port'] ?? 3306);
        $database = (string) ($this->source['database'] ?? '');
        $username = (string) ($this->source['username'] ?? '');
        $password = (string) ($this->source['password'] ?? '');
        $charset = (string) ($this->source['charset'] ?? 'utf8mb4');
        if ($database === '' || $username === '') {
            throw new BackupException('Configuration de base incomplète.');
        }
        if (!extension_loaded('pdo_mysql')) {
            throw new BackupException('pdo_mysql est indisponible.');
        }
        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset),
                $username,
                $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false],
            );
        } catch (PDOException) {
            throw new BackupException('Connexion à la base impossible.');
        }
        if (!is_dir($this->destination) && !@mkdir($this->destination, 0700, true) && !is_dir($this->destination)) {
            throw new BackupException('Dossier d’export de base impossible.');
        }
        $jsonlPath = $this->destination . DIRECTORY_SEPARATOR . 'database.jsonl';
        $sqlPath = $this->destination . DIRECTORY_SEPARATOR . 'database.sql';
        $jsonl = @fopen($jsonlPath, 'wb');
        $sql = @fopen($sqlPath, 'wb');
        if ($jsonl === false || $sql === false) {
            throw new BackupException('Fichiers d’export de base impossibles.');
        }
        $tables = [];
        $views = [];
        $objects = [];
        $warnings = [];
        $totalRows = 0;
        $complete = true;
        try {
            $pdo->exec('SET NAMES ' . $charset);
            $pdo->exec("SET SESSION sql_mode=''");
            $pdo->exec("SET time_zone='+00:00'");
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $server = (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
            $this->writeJson($jsonl, [
                'type' => 'header', 'format' => 'wm-db-backup', 'version' => 1,
                'database' => $database, 'server' => 'MariaDB', 'server_version' => $server,
                'charset' => $charset, 'complete' => true, 'created_at' => gmdate('c'),
            ]);
            $sqlHeader = "-- PHP Website Manager - export base {$database}\n-- Généré le " . gmdate('c') . "\n\nSET NAMES {$charset};\nSET SESSION sql_mode='';\nSET time_zone='+00:00';\nSET FOREIGN_KEY_CHECKS=0;\n\n";
            fwrite($sql, $sqlHeader);

            $all = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
            $includes = $this->source['include_tables'] ?? null;
            $excludes = $this->source['exclude_tables'] ?? [];
            $excludes = is_array($excludes) ? $excludes : [];

            // Filtre les tables avant l'export pour connaître le total et
            // annoncer une progression par table.
            $pendingTables = [];
            foreach ($all as $row) {
                $name = (string) $row[0];
                $kind = strtoupper((string) ($row[1] ?? 'BASE TABLE'));
                if (is_array($includes) && $includes !== [] && !$this->matches($name, $includes)) continue;
                if ($this->matches($name, $excludes)) continue;
                if ($kind === 'VIEW') {
                    $views[] = $name;
                    continue;
                }
                $pendingTables[] = $row;
            }

            $tablesTotal = count($pendingTables);
            $tablesDone = 0;
            if ($heartbeat !== null) {
                $heartbeat(0, $tablesTotal, $totalRows, isset($pendingTables[0][0]) ? (string) $pendingTables[0][0] : null);
            }

            foreach ($pendingTables as $row) {
                $name = (string) $row[0];
                if ($heartbeat !== null) {
                    $heartbeat($tablesDone, $tablesTotal, $totalRows, $name);
                }
                $quoted = $this->quoteIdentifier($pdo, $name);
                $status = $pdo->query('SHOW TABLE STATUS LIKE ' . $pdo->quote($name))->fetch();
                $engine = strtoupper((string) ($status['Engine'] ?? ''));
                $allowNonTx = (bool) ($this->source['allow_non_transactional'] ?? false);
                if ($engine !== '' && $engine !== 'INNODB' && !$allowNonTx) {
                    throw new BackupException('Table non transactionnelle refusée : ' . $name . '.');
                }
                $create = $pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_NUM);
                if (!is_array($create) || !isset($create[1])) {
                    throw new BackupException('SHOW CREATE TABLE impossible : ' . $name . '.');
                }
                $createSql = $this->stripDefiner((string) $create[1]);
                $columns = [];
                foreach ($pdo->query('SHOW COLUMNS FROM ' . $quoted)->fetchAll() as $col) {
                    $columns[] = (string) $col['Field'];
                }
                $startOffset = ftell($jsonl);
                $tableRecord = [
                    'type' => 'table', 'name' => $name, 'columns' => $columns,
                    'sql' => base64_encode($createSql), 'engine' => $engine,
                ];
                $this->writeJson($jsonl, $tableRecord);
                $rowsOffset = ftell($jsonl);
                fwrite($sql, "\n-- Table {$name}\n" . $createSql . ";\n");
                $select = $pdo->query('SELECT * FROM ' . $quoted);
                $rowCount = 0;
                $batch = [];
                while (($data = $select->fetch(PDO::FETCH_ASSOC)) !== false) {
                    $values = [];
                    $sqlValues = [];
                    foreach ($columns as $column) {
                        $value = $data[$column] ?? null;
                        if ($value === null) {
                            $values[] = null;
                            $sqlValues[] = 'NULL';
                        } elseif (is_int($value) || is_float($value)) {
                            $values[] = $value;
                            $sqlValues[] = (string) $value;
                        } elseif (is_string($value) && mb_check_encoding($value, 'UTF-8')) {
                            $values[] = $value;
                            $sqlValues[] = $pdo->quote($value);
                        } else {
                            $raw = (string) $value;
                            $values[] = ['base64' => base64_encode($raw)];
                            $sqlValues[] = "X'" . bin2hex($raw) . "'";
                        }
                    }
                    $this->writeJson($jsonl, ['type' => 'row', 'values' => $values]);
                    $batch[] = '(' . implode(',', $sqlValues) . ')';
                    ++$rowCount;
                    ++$totalRows;
                    if ($heartbeat !== null && $totalRows % 100 === 0) {
                        $heartbeat($tablesDone, $tablesTotal, $totalRows, $name);
                    }
                    if (count($batch) >= 100) {
                        fwrite($sql, 'INSERT INTO ' . $quoted . ' (' . implode(',', array_map(static fn (string $c): string => '`' . str_replace('`', '``', $c) . '`', $columns)) . ') VALUES ' . implode(',', $batch) . ";\n");
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    fwrite($sql, 'INSERT INTO ' . $quoted . ' (' . implode(',', array_map(static fn (string $c): string => '`' . str_replace('`', '``', $c) . '`', $columns)) . ') VALUES ' . implode(',', $batch) . ";\n");
                }
                $endOffset = ftell($jsonl);
                $tables[] = ['name' => $name, 'columns' => $columns, 'row_count' => $rowCount, 'header_offset' => $startOffset, 'rows_offset' => $rowsOffset, 'end_offset' => $endOffset];
                ++$tablesDone;
                if ($heartbeat !== null) {
                    $heartbeat($tablesDone, $tablesTotal, $totalRows, null);
                }
            }
            foreach ($views as $view) {
                $quoted = $this->quoteIdentifier($pdo, $view);
                $create = $pdo->query('SHOW CREATE VIEW ' . $quoted)->fetch(PDO::FETCH_NUM);
                if (!is_array($create) || !isset($create[1])) continue;
                $createSql = $this->stripDefiner((string) $create[1]);
                $this->writeJson($jsonl, ['type' => 'object', 'kind' => 'VIEW', 'name' => $view, 'sql' => base64_encode($createSql)]);
                fwrite($sql, "\n-- Vue {$view}\n" . $createSql . ";\n");
                $objects[] = ['kind' => 'VIEW', 'name' => $view];
            }
            $this->writeJson($jsonl, ['type' => 'end']);
            fwrite($sql, "\nSET FOREIGN_KEY_CHECKS=1;\n-- Fin de l'export\n");
            $pdo->commit();
            $complete = true;
        } catch (\Throwable $error) {
            @$pdo->rollBack();
            $complete = false;
            $warnings[] = $error->getMessage();
            $this->writeJson($jsonl, ['type' => 'end']);
        } finally {
            fclose($jsonl);
            fclose($sql);
        }
        $jsonlHash = hash_file('sha256', $jsonlPath) ?: '';
        $index = [
            'format' => 'wm-db-restore-index', 'version' => 1, 'jsonl_sha256' => $jsonlHash,
            'total_rows' => $totalRows, 'tables' => $tables, 'objects' => $objects, 'constraints' => [],
        ];
        $indexPath = $this->destination . DIRECTORY_SEPARATOR . 'restore-index.json';
        file_put_contents($indexPath, json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $info = [
            'database' => $database, 'server' => $server ?? 'MariaDB', 'charset' => $charset,
            'tables' => count($tables), 'rows' => $totalRows, 'complete' => $complete,
            'warnings' => $warnings, 'files' => ['jsonl' => 'database.jsonl', 'sql' => 'database.sql', 'index' => 'restore-index.json'],
        ];
        file_put_contents($this->destination . DIRECTORY_SEPARATOR . 'info.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        return $info;
    }

    /**
     * @param resource $handle
     * @param array<string, mixed> $data
     */
    private function writeJson($handle, array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        fwrite($handle, $json . "\n");
    }

    private function quoteIdentifier(PDO $pdo, string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /** @param list<string> $patterns */
    private function matches(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $name)) return true;
        }
        return false;
    }

    private function stripDefiner(string $sql): string
    {
        if ($this->definerPolicy !== 'strip') return $sql;
        return preg_replace('/\s+DEFINER\s*=\s*[^\s]+/i', '', $sql, 1) ?? $sql;
    }
}
