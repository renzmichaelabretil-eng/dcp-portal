<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
$sqlitePath = $argv[1] ?? ($root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'dcp_monitor.sqlite');
$outputPath = $argv[2] ?? ($root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'dcp_monitor_hostinger.sql');

if (!is_file($sqlitePath)) {
    fwrite(STDERR, "SQLite database not found: {$sqlitePath}\n");
    exit(1);
}

$pdo = new PDO('sqlite:' . $sqlitePath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function qi(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function sqlString(string $value): string
{
    return "'" . str_replace(
        ["\\", "\0", "\n", "\r", "\x1a", "'"],
        ["\\\\", "\\0", "\\n", "\\r", "\\Z", "''"],
        $value
    ) . "'";
}

function tableNames(PDO $pdo): array
{
    return $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
}

function pragmaRows(PDO $pdo, string $pragma, string $table): array
{
    return $pdo->query($pragma . '(' . qi($table) . ')')->fetchAll(PDO::FETCH_ASSOC);
}

function topologicalTables(PDO $pdo, array $tables): array
{
    $remaining = array_fill_keys($tables, true);
    $ordered = [];

    while ($remaining) {
        $moved = false;
        foreach (array_keys($remaining) as $table) {
            $deps = [];
            foreach (pragmaRows($pdo, 'PRAGMA foreign_key_list', $table) as $fk) {
                if (isset($remaining[$fk['table']])) {
                    $deps[] = $fk['table'];
                }
            }
            if (!$deps) {
                $ordered[] = $table;
                unset($remaining[$table]);
                $moved = true;
            }
        }
        if (!$moved) {
            foreach (array_keys($remaining) as $table) {
                $ordered[] = $table;
                unset($remaining[$table]);
            }
        }
    }

    return $ordered;
}

function maxTextLength(PDO $pdo, string $table, string $column): int
{
    $stmt = $pdo->query('SELECT MAX(LENGTH(' . qi($column) . ')) FROM ' . qi($table));
    return (int) ($stmt->fetchColumn() ?: 0);
}

function mysqlType(PDO $pdo, string $table, array $column): string
{
    $type = strtoupper((string) $column['type']);
    $name = (string) $column['name'];
    $default = trim((string) ($column['dflt_value'] ?? ''));

    if (strcasecmp($default, 'CURRENT_TIMESTAMP') === 0) {
        return 'DATETIME';
    }

    if (str_contains($type, 'INT')) {
        return 'INT';
    }
    if (str_contains($type, 'REAL') || str_contains($type, 'FLOA') || str_contains($type, 'DOUB')) {
        return 'DOUBLE';
    }
    if (str_contains($type, 'BLOB')) {
        return 'LONGBLOB';
    }
    if (str_contains($type, 'CHAR')) {
        return 'VARCHAR(255)';
    }

    $max = maxTextLength($pdo, $table, $name);
    if ($max <= 255 && !str_contains(strtolower($name), 'json') && !str_contains(strtolower($name), 'remarks')) {
        return 'VARCHAR(255)';
    }

    return 'TEXT';
}

function mysqlDefault(?string $default, string $mysqlType): string
{
    if ($default === null || str_starts_with($mysqlType, 'TEXT') || $mysqlType === 'LONGBLOB') {
        return '';
    }

    $default = trim($default);
    if ($default === '') {
        return '';
    }
    if (strcasecmp($default, 'CURRENT_TIMESTAMP') === 0) {
        return ' DEFAULT CURRENT_TIMESTAMP';
    }
    if (preg_match('/^-?\d+(?:\.\d+)?$/', $default)) {
        return ' DEFAULT ' . $default;
    }
    if (($default[0] === '"' && substr($default, -1) === '"') || ($default[0] === "'" && substr($default, -1) === "'")) {
        $default = substr($default, 1, -1);
    }

    return ' DEFAULT ' . sqlString($default);
}

function indexColumns(PDO $pdo, string $index): array
{
    $columns = [];
    foreach ($pdo->query('PRAGMA index_info(' . qi($index) . ')')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $columns[] = (string) $row['name'];
    }
    return $columns;
}

function createTableSql(PDO $pdo, string $table): string
{
    $columns = pragmaRows($pdo, 'PRAGMA table_info', $table);
    $lines = [];
    $primaryColumns = [];

    foreach ($columns as $column) {
        $name = (string) $column['name'];
        $mysqlType = mysqlType($pdo, $table, $column);
        $isSingleAutoId = $name === 'id' && (int) $column['pk'] === 1 && count(array_filter($columns, static fn(array $c): bool => (int) $c['pk'] > 0)) === 1 && $mysqlType === 'INT';
        $line = '  ' . qi($name) . ' ' . $mysqlType;
        if ($isSingleAutoId) {
            $line .= ' NOT NULL AUTO_INCREMENT';
        } elseif ((int) $column['notnull'] === 1 || (int) $column['pk'] > 0) {
            $line .= ' NOT NULL';
        } else {
            $line .= ' NULL';
        }
        if (!$isSingleAutoId) {
            $line .= mysqlDefault($column['dflt_value'], $mysqlType);
        }
        $lines[] = $line;
        if ((int) $column['pk'] > 0) {
            $primaryColumns[(int) $column['pk']] = $name;
        }
    }

    if ($primaryColumns) {
        ksort($primaryColumns);
        $lines[] = '  PRIMARY KEY (' . implode(', ', array_map('qi', $primaryColumns)) . ')';
    }

    foreach (pragmaRows($pdo, 'PRAGMA index_list', $table) as $index) {
        if ((int) $index['unique'] !== 1 || (string) $index['origin'] === 'pk' || (int) ($index['partial'] ?? 0) === 1) {
            continue;
        }
        $columns = indexColumns($pdo, (string) $index['name']);
        if ($columns) {
            $lines[] = '  UNIQUE KEY ' . qi((string) $index['name']) . ' (' . implode(', ', array_map('qi', $columns)) . ')';
        }
    }

    foreach (pragmaRows($pdo, 'PRAGMA foreign_key_list', $table) as $fk) {
        $onDelete = strtoupper((string) $fk['on_delete']);
        $clause = '  CONSTRAINT ' . qi('fk_' . $table . '_' . $fk['id'] . '_' . $fk['seq']) .
            ' FOREIGN KEY (' . qi((string) $fk['from']) . ') REFERENCES ' . qi((string) $fk['table']) .
            ' (' . qi((string) $fk['to']) . ')';
        if ($onDelete !== '' && $onDelete !== 'NO ACTION') {
            $clause .= ' ON DELETE ' . $onDelete;
        }
        $lines[] = $clause;
    }

    return 'CREATE TABLE ' . qi($table) . " (\n" . implode(",\n", $lines) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
}

function createIndexSql(PDO $pdo, string $table): array
{
    $statements = [];
    foreach (pragmaRows($pdo, 'PRAGMA index_list', $table) as $index) {
        if ((int) $index['unique'] === 1 || (int) ($index['partial'] ?? 0) === 1) {
            continue;
        }
        $columns = indexColumns($pdo, (string) $index['name']);
        if ($columns) {
            $statements[] = 'CREATE INDEX ' . qi((string) $index['name']) . ' ON ' . qi($table) . ' (' . implode(', ', array_map('qi', $columns)) . ');';
        }
    }
    return $statements;
}

function valueSql(mixed $value): string
{
    if ($value === null) {
        return 'NULL';
    }
    return sqlString((string) $value);
}

$tables = topologicalTables($pdo, tableNames($pdo));
$out = fopen($outputPath, 'wb');
if (!$out) {
    fwrite(STDERR, "Cannot write SQL file: {$outputPath}\n");
    exit(1);
}

fwrite($out, "-- School ICT Monitoring database export for Hostinger MySQL/MariaDB\n");
fwrite($out, "-- Source: data/dcp_monitor.sqlite\n");
fwrite($out, "-- Generated: " . date('Y-m-d H:i:s') . "\n\n");
fwrite($out, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

foreach (array_reverse($tables) as $table) {
    fwrite($out, 'DROP TABLE IF EXISTS ' . qi($table) . ";\n");
}
fwrite($out, "\n");

foreach ($tables as $table) {
    fwrite($out, createTableSql($pdo, $table) . "\n\n");
}

fwrite($out, "START TRANSACTION;\n\n");
foreach ($tables as $table) {
    $columns = pragmaRows($pdo, 'PRAGMA table_info', $table);
    $columnNames = array_map(static fn(array $column): string => (string) $column['name'], $columns);
    $select = $pdo->query('SELECT * FROM ' . qi($table));
    $count = 0;
    while ($row = $select->fetch(PDO::FETCH_ASSOC)) {
        $values = [];
        foreach ($columnNames as $column) {
            $values[] = valueSql($row[$column] ?? null);
        }
        fwrite($out, 'INSERT INTO ' . qi($table) . ' (' . implode(', ', array_map('qi', $columnNames)) . ') VALUES (' . implode(', ', $values) . ");\n");
        $count++;
    }
    if ($count > 0) {
        fwrite($out, "\n");
    }
}
fwrite($out, "COMMIT;\n\n");

foreach ($tables as $table) {
    foreach (createIndexSql($pdo, $table) as $indexSql) {
        fwrite($out, $indexSql . "\n");
    }
}

fwrite($out, "\nSET FOREIGN_KEY_CHECKS=1;\n");
fclose($out);

echo $outputPath . PHP_EOL;
echo number_format(filesize($outputPath)) . " bytes\n";
