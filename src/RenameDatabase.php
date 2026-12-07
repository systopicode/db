<?php

declare(strict_types=1);

namespace Systopic\Db;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Gives a MySQL/MariaDB database a new name. The server has no RENAME DATABASE,
 * so the tables move: one `RENAME TABLE a.x TO b.x, a.y TO b.y …`. Nothing is
 * copied, and the statement is atomic: either every table moves or none.
 *
 * What RENAME TABLE cannot take along stops the move before it starts: views
 * (they cannot change their database), triggers (a table with triggers cannot
 * either), stored routines and events (they are no tables). `problems()` names
 * them.
 *
 * The connection is one to the server, no database chosen. The user needs
 * ALTER and DROP on the old database, CREATE and INSERT on the new one, and
 * CREATE on the server when the new one does not exist yet. A hosting panel
 * (Plesk) usually gives none of that last one: create() fails, and the
 * database has to be made in the panel first.
 *
 * Used by `bin/database.php --rename` of systopic/system.
 */
final class RenameDatabase
{
    public function __construct(private readonly PDO $pdo) {}

    /** A server connection without a database, from the `db.connections.main` settings. */
    public static function connect(array $db): self
    {
        $dsn = 'mysql:host=' . ($db['host'] ?? 'localhost')
            . (isset($db['port']) && $db['port'] !== '' ? ';port=' . (int) $db['port'] : '')
            . ';charset=utf8mb4';
        return new self(new PDO($dsn, (string) ($db['user'] ?? 'root'), (string) ($db['pass'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]));
    }

    /** what MySQL allows as a database name, minus what invites trouble */
    public static function validName(string $name): bool
    {
        return preg_match('~^.{1,64}$~u', $name) === 1
            && strpbrk($name, "/\\`") === false
            && trim($name) === $name
            && !str_ends_with($name, '.');
    }

    public function exists(string $database): bool
    {
        return $this->value('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$database]) > 0;
    }

    /** @return list<string> the base tables, no views */
    public function tables(string $database): array
    {
        $statement = $this->pdo->prepare(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
        );
        $statement->execute([$database]);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * What lives in the database besides its tables and would not move along.
     *
     * @return array<string, list<string>> 'views' / 'triggers' / 'routines' / 'events' => names
     */
    public function others(string $database): array
    {
        $found = [
            'views'    => $this->names("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE <> 'BASE TABLE'", $database),
            'triggers' => $this->names('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ?', $database),
            'routines' => $this->names('SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ?', $database),
            'events'   => $this->names('SELECT EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ?', $database),
        ];
        return array_filter($found);
    }

    /** nothing in it at all: no table, no view, no routine … */
    public function isEmpty(string $database): bool
    {
        return $this->tables($database) === [] && $this->others($database) === [];
    }

    /**
     * Why `$from` cannot become `$to`, empty when it can.
     *
     * @return list<string>
     */
    public function problems(string $from, string $to): array
    {
        if (!self::validName($to)) {
            return ["'$to' is no usable database name (1 to 64 characters, no / \\ ` and no space or dot at the end)"];
        }
        if (strcasecmp($from, $to) === 0) {
            return ["the database is called '$from' already"];
        }
        if (!$this->exists($from)) {
            return ["there is no database '$from'"];
        }
        $problems = [];
        foreach ($this->others($from) as $kind => $names) {
            $problems[] = "'$from' has $kind, which do not move with the tables: " . implode(', ', $names);
        }
        if ($this->exists($to) && !$this->isEmpty($to)) {
            $problems[] = "'$to' exists and is not empty (" . count($this->tables($to)) . ' tables)';
        }
        return $problems;
    }

    /**
     * Creates `$database` with the character set and collation of `$like`.
     * Throws with the server's message when the user may not.
     */
    public function create(string $database, string $like): void
    {
        $row = $this->pdo->prepare('SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $row->execute([$like]);
        [$charset, $collation] = $row->fetch(PDO::FETCH_NUM) ?: ['utf8mb4', 'utf8mb4_unicode_ci'];
        $this->pdo->exec('CREATE DATABASE ' . $this->quote($database)
            . ' CHARACTER SET ' . $this->word((string) $charset)
            . ' COLLATE ' . $this->word((string) $collation));
    }

    /**
     * Moves every table of `$from` into `$to`, in one statement. Returns how
     * many. `$to` must exist; check problems() first.
     */
    public function move(string $from, string $to): int
    {
        $tables = $this->tables($from);
        if ($tables === []) {
            return 0;
        }
        $pairs = array_map(
            fn(string $table): string => $this->quote($from) . '.' . $this->quote($table) . ' TO ' . $this->quote($to) . '.' . $this->quote($table),
            $tables,
        );
        $this->pdo->exec('RENAME TABLE ' . implode(', ', $pairs));
        return count($tables);
    }

    /** Drops a database, only when nothing is in it. */
    public function dropEmpty(string $database): void
    {
        if (!$this->exists($database)) {
            throw new RuntimeException("there is no database '$database'");
        }
        if (!$this->isEmpty($database)) {
            throw new RuntimeException("'$database' is not empty, it is not dropped");
        }
        $this->pdo->exec('DROP DATABASE ' . $this->quote($database));
    }

    /** the user the server sees, for a message (`oj@localhost`) */
    public function user(): string
    {
        try {
            return (string) $this->pdo->query('SELECT CURRENT_USER()')->fetchColumn();
        } catch (PDOException) {
            return '';
        }
    }

    private function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    /** a charset or collation name — only letters, digits and _ */
    private function word(string $name): string
    {
        return preg_match('~^\w+$~', $name) === 1 ? $name : throw new RuntimeException("odd name: $name");
    }

    /** @return list<string> */
    private function names(string $sql, string $database): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute([$database]);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function value(string $sql, array $params): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return (int) $statement->fetchColumn();
    }
}
