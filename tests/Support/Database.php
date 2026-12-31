<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests\Support;

use Rasuvaeff\Yii3AbTestingDb\Migration\M261229000000CreateAbExperiments;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261229000001CreateAbAssignments;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261231000000CreateAbExperimentChanges;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Mysql\Connection as MysqlConnection;
use Yiisoft\Db\Mysql\Driver as MysqlDriver;
use Yiisoft\Db\Pgsql\Connection as PgsqlConnection;
use Yiisoft\Db\Pgsql\Driver as PgsqlDriver;
use Yiisoft\Db\Sqlite\Connection as SqliteConnection;
use Yiisoft\Db\Sqlite\Driver as SqliteDriver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * The database of the tests: `AB_TESTING_DB_DSN` (with `_USER` and `_PASSWORD`)
 * selects a server, without it every test runs on SQLite in memory.
 *
 * The tables are dropped before each test: never point it at a database in use.
 */
final class Database
{
    private const array TABLES = ['ab_experiments', 'ab_assignments', 'ab_experiment_changes', 'shop_experiments', 'shop_assignments', 'shop_changes', 'migration'];

    private static ?ConnectionInterface $current = null;

    public static function empty(): ConnectionInterface
    {
        self::$current?->close();
        $db = self::$current = self::connect();

        foreach (self::TABLES as $table) {
            $db->createCommand('DROP TABLE IF EXISTS ' . $table)->execute();
        }

        return $db;
    }

    public static function migrated(): ConnectionInterface
    {
        $db = self::empty();
        $builder = new MigrationBuilder($db, new NullMigrationInformer());
        (new M261229000000CreateAbExperiments())->up($builder);
        (new M261229000001CreateAbAssignments())->up($builder);
        (new M261231000000CreateAbExperimentChanges())->up($builder);

        return $db;
    }

    private static function connect(): ConnectionInterface
    {
        $dsn = getenv('AB_TESTING_DB_DSN') ?: 'sqlite::memory:';
        $user = getenv('AB_TESTING_DB_USER') ?: '';
        $password = getenv('AB_TESTING_DB_PASSWORD') ?: '';
        $cache = new SchemaCache(new MemorySimpleCache());

        return match (strstr($dsn, ':', before_needle: true)) {
            'mysql' => new MysqlConnection(new MysqlDriver($dsn, $user, $password), $cache),
            'pgsql' => new PgsqlConnection(new PgsqlDriver($dsn, $user, $password), $cache),
            default => new SqliteConnection(new SqliteDriver($dsn), $cache),
        };
    }
}
