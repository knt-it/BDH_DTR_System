<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/** Thin PDO wrapper. All queries use prepared statements. */
final class Db
{
    private static ?PDO $pdo = null;

    public static function connect(): PDO
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $c = Config::get('db');
        if (($c['driver'] ?? 'mysql') === 'sqlite') {
            $pdo = new PDO('sqlite:' . $c['path']);
            $pdo->exec('PRAGMA foreign_keys = OFF');
        } else {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'], $c['port'], $c['name'], $c['charset'] ?? 'utf8mb4');
            $pdo = new PDO($dsn, $c['user'], $c['password']);
            $pdo->exec("SET time_zone = '+00:00'"); // no TZ conversion is ever needed: we only store naive device times
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        return self::$pdo = $pdo;
    }

    public static function use(PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function isSqlite(): bool
    {
        return self::connect()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    public static function all(string $sql, array $params = []): array
    {
        $st = self::connect()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $st = self::connect()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $st = self::connect()->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        return $v === false ? null : $v;
    }

    /** Executes a write; returns affected rows. */
    public static function run(string $sql, array $params = []): int
    {
        $st = self::connect()->prepare($sql);
        $st->execute($params);
        return $st->rowCount();
    }

    public static function insert(string $table, array $row): int
    {
        $cols = array_keys($row);
        $sql = sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(',', $cols), implode(',', array_fill(0, count($cols), '?')));
        self::run($sql, array_values($row));
        return (int) self::connect()->lastInsertId();
    }

    public static function update(string $table, array $row, string $where, array $whereParams = []): int
    {
        $set = implode(',', array_map(static fn($c) => "$c = ?", array_keys($row)));
        return self::run("UPDATE $table SET $set WHERE $where", array_merge(array_values($row), $whereParams));
    }

    /**
     * Multi-row "insert, silently skip rows violating a UNIQUE key". Returns number of rows actually inserted.
     * This is the heart of duplicate prevention during repeated synchronisation.
     */
    public static function insertIgnoreBatch(string $table, array $columns, array $rows): int
    {
        if (!$rows) {
            return 0;
        }
        $verb = self::isSqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
        $one = '(' . implode(',', array_fill(0, count($columns), '?')) . ')';
        $inserted = 0;
        foreach (array_chunk($rows, 200) as $chunk) {
            $sql = sprintf('%s INTO %s (%s) VALUES %s', $verb, $table, implode(',', $columns), implode(',', array_fill(0, count($chunk), $one)));
            $params = [];
            foreach ($chunk as $r) {
                foreach ($r as $v) {
                    $params[] = $v;
                }
            }
            $inserted += self::run($sql, $params);
        }
        return $inserted;
    }

    public static function transaction(callable $fn): mixed
    {
        $pdo = self::connect();
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
