<?php

declare(strict_types=1);

namespace Agovena\Extensions\PaymenterImporter;

use PDO;
use Pdo\Mysql;
use PDOException;
use PDOStatement;
use RuntimeException;

/**
 * A read-only session on a Paymenter database. Every query is a SELECT inside a read-only
 * transaction, so the source cannot be changed even by a user that has more rights than it
 * should. Database errors are replaced by fixed messages: a driver message can contain the
 * host, the user or a query.
 */
final class PaymenterDatabase
{
    /** Seconds before a connection attempt gives up. */
    private const CONNECT_TIMEOUT = 8;

    private bool $open = true;

    private function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

        try {
            if ($this->driver() === 'mysql') {
                $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                $this->pdo->exec('SET SESSION TRANSACTION READ ONLY');
                $this->pdo->exec('START TRANSACTION READ ONLY');
            } elseif ($this->driver() === 'sqlite') {
                $this->pdo->exec('PRAGMA query_only = ON');
            } else {
                throw new RuntimeException(__('paymenter-importer::messages.errors.driver'));
            }
        } catch (PDOException) {
            throw new RuntimeException(__('paymenter-importer::messages.errors.read_only'));
        }
    }

    /**
     * Connect to MySQL or MariaDB with the details the merchant entered.
     *
     * @param  array<string, string>  $connection
     */
    public static function connect(#[\SensitiveParameter] array $connection): self
    {
        if (! extension_loaded('pdo_mysql')) {
            throw new RuntimeException(__('paymenter-importer::messages.errors.driver'));
        }
        $host = trim($connection['host'] ?? '');
        $port = (int) ($connection['port'] ?? '3306');
        $database = trim($connection['database'] ?? '');
        if ($host === '' || $database === '' || $port < 1 || $port > 65535
            || preg_match('/\A[A-Za-z0-9._:-]{1,255}\z/', $host) !== 1
            || preg_match('/\A[A-Za-z0-9_$-]{1,64}\z/', $database) !== 1) {
            throw new RuntimeException(__('paymenter-importer::messages.errors.details'));
        }

        try {
            $pdo = new PDO(
                'mysql:host='.$host.';port='.$port.';dbname='.$database.';charset=utf8mb4',
                $connection['username'] ?? '',
                $connection['password'] ?? '',
                [
                    PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT,
                    PDO::ATTR_PERSISTENT => false,
                    self::mysqlAttribute('MULTI_STATEMENTS') => false,
                    self::mysqlAttribute('LOCAL_INFILE') => false,
                ],
            );
        } catch (PDOException) {
            throw new RuntimeException(__('paymenter-importer::messages.errors.connect'));
        }

        return new self($pdo);
    }

    /** A MySQL driver attribute; PHP 8.4 moved them to Pdo\Mysql and deprecates the old names later. */
    private static function mysqlAttribute(string $name): int
    {
        $constant = class_exists(Mysql::class) ? Mysql::class.'::ATTR_'.$name : 'PDO::MYSQL_ATTR_'.$name;

        return (int) constant($constant);
    }

    /** A session on a PDO the caller opened (tests use SQLite copies of the source schema). */
    public static function fromPdo(PDO $pdo): self
    {
        return new self($pdo);
    }

    public function driver(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /**
     * @param  array<int|string, scalar|null>  $bindings
     * @return list<array<string, string|null>>
     */
    public function select(string $sql, array $bindings = []): array
    {
        /** @var list<array<string, string|null>> $rows */
        $rows = $this->statement($sql, $bindings)->fetchAll();

        return $rows;
    }

    /**
     * @param  array<int|string, scalar|null>  $bindings
     * @return array<string, string|null>|null
     */
    public function first(string $sql, array $bindings = []): ?array
    {
        $row = $this->statement($sql, $bindings)->fetch();

        return is_array($row) ? $row : null;
    }

    /** @param  array<int|string, scalar|null>  $bindings */
    public function value(string $sql, array $bindings = []): ?string
    {
        $value = $this->statement($sql, $bindings)->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }

    public function hasTable(string $table): bool
    {
        try {
            $this->statement('SELECT 1 FROM '.$this->identifier($table).' WHERE 1 = 0');

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** @return list<string> */
    public function columns(string $table): array
    {
        $statement = $this->statement('SELECT * FROM '.$this->identifier($table).' WHERE 1 = 0');
        $columns = [];
        for ($index = 0; $index < $statement->columnCount(); $index++) {
            $meta = $statement->getColumnMeta($index);
            if (is_array($meta) && isset($meta['name'])) {
                $columns[] = (string) $meta['name'];
            }
        }

        return $columns;
    }

    /**
     * The privileges the connected user has beyond reading, for a warning. Only known for
     * MySQL and MariaDB; an empty list when the grants cannot be read.
     *
     * @return list<string>
     */
    public function writePrivileges(): array
    {
        if ($this->driver() !== 'mysql') {
            return [];
        }
        try {
            $grants = $this->pdo->query('SHOW GRANTS FOR CURRENT_USER()')?->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (PDOException) {
            return [];
        }

        $found = [];
        foreach ($grants as $grant) {
            if (preg_match('/\AGRANT\s+(.+?)\s+ON\s/i', (string) $grant, $match) !== 1) {
                continue;
            }
            foreach (explode(',', strtoupper($match[1])) as $privilege) {
                $privilege = trim($privilege);
                if ($privilege === 'ALL PRIVILEGES' || in_array($privilege, ['INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER', 'INDEX', 'TRUNCATE'], true)) {
                    $found[] = $privilege;
                }
            }
        }

        return array_values(array_unique($found));
    }

    public function close(): void
    {
        if (! $this->open) {
            return;
        }
        $this->open = false;
        try {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            } elseif ($this->driver() === 'mysql') {
                $this->pdo->exec('ROLLBACK');
            }
        } catch (PDOException) {
            // The session ends with the connection either way.
        }
    }

    /** @param  array<int|string, scalar|null>  $bindings */
    private function statement(string $sql, array $bindings = []): PDOStatement
    {
        if (! $this->open) {
            throw new RuntimeException(__('paymenter-importer::messages.errors.closed'));
        }
        if (preg_match('/\A\s*SELECT\s/i', $sql) !== 1) {
            throw new RuntimeException(__('paymenter-importer::messages.errors.read_only'));
        }

        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute($bindings);
        } catch (PDOException) {
            throw new RuntimeException(__('paymenter-importer::messages.errors.query'));
        }

        return $statement;
    }

    private function identifier(string $name): string
    {
        if (preg_match('/\A[a-z_]{1,64}\z/', $name) !== 1) {
            throw new RuntimeException(__('paymenter-importer::messages.errors.query'));
        }

        return '`'.$name.'`';
    }
}
