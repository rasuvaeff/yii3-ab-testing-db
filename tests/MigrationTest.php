<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use Rasuvaeff\Yii3AbTestingDb\AbAssignmentsTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentChangesTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentsTableName;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261229000000CreateAbExperiments;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261229000001CreateAbAssignments;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261231000000CreateAbExperimentChanges;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\Database;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\Migrator;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\Service\MigrationService;
use Yiisoft\Injector\Injector;
use Yiisoft\Test\Support\Container\SimpleContainer;

/**
 * The migrations the way the README registers them: found by their namespace and built
 * by the injector of `yiisoft/db-migration`.
 */
#[Test]
#[Covers(M261229000000CreateAbExperiments::class)]
#[Covers(M261229000001CreateAbAssignments::class)]
#[Covers(M261231000000CreateAbExperimentChanges::class)]
final class MigrationTest
{
    public function theDocumentedRegistrationCreatesAndDropsTheTables(): void
    {
        $db = Database::empty();
        $migrations = $this->apply($db, []);

        Assert::same($migrations, [M261229000000CreateAbExperiments::class, M261229000001CreateAbAssignments::class, M261231000000CreateAbExperimentChanges::class]);
        Assert::same(self::columns($db, 'ab_experiments'), [
            'name', 'state', 'variants', 'fallback_variant', 'salt', 'targeting', 'revision', 'created_at', 'updated_at',
        ]);
        Assert::same(self::columns($db, 'ab_assignments'), [
            'experiment', 'subject_id', 'variant', 'salt_fingerprint', 'allocation_id', 'stored_at',
        ]);
        Assert::same(self::columns($db, 'ab_experiment_changes'), [
            'id', 'experiment', 'action', 'actor', 'changed_at', 'revision', 'state', 'variants', 'fallback_variant', 'salt', 'targeting',
        ]);

        $this->revert($db, []);

        Assert::same(
            array_map(static fn(string $table): ?array => self::columns($db, $table), ['ab_experiments', 'ab_assignments', 'ab_experiment_changes']),
            [null, null, null],
        );
    }

    public function theNamesComeFromTheContainer(): void
    {
        $db = Database::empty();
        $names = [
            AbExperimentsTableName::class => new AbExperimentsTableName('shop_experiments'),
            AbAssignmentsTableName::class => new AbAssignmentsTableName('shop_assignments'),
            AbExperimentChangesTableName::class => new AbExperimentChangesTableName('shop_changes'),
        ];
        $this->apply($db, $names);

        Assert::notNull(self::columns($db, 'shop_experiments'));
        Assert::notNull(self::columns($db, 'shop_assignments'));
        Assert::notNull(self::columns($db, 'shop_changes'));
        Assert::null(self::columns($db, 'ab_experiments'));

        $this->revert($db, $names);

        Assert::null(self::columns($db, 'shop_assignments'));
    }

    /**
     * One row per subject is what `put()` and `transfer()` rely on. It is the primary key
     * and not a unique index: a table in a logical replication of PostgreSQL cannot be
     * written without one, and MySQL with `sql_require_primary_key` does not create it. The
     * index is for erasing a subject without reading the table.
     */
    #[DataProvider('schemasProvider')]
    public function assignmentsHaveAPrimaryKeyAndAnIndexOfTheSubject(string $schema): void
    {
        $db = Database::empty();
        $table = $schema === '' ? 'shop_assignments' : self::schemaOf($db) . '.shop_assignments';
        $this->apply($db, [AbAssignmentsTableName::class => new AbAssignmentsTableName($table)]);
        // the schema reader of SQLite knows no schemas
        $name = str_replace('main.', '', $table);
        $indexes = [];

        foreach ($db->getSchema()->getTableIndexes($name) as $index) {
            // a server names the index of the key itself
            $indexes[$index->isPrimaryKey ? 0 : $index->name] = [$index->columnNames, $index->isUnique];
        }

        ksort($indexes);

        Assert::same($indexes, [
            0 => [['experiment', 'subject_id'], true],
            str_replace('.', '_', $table) . '_subject' => [['subject_id'], false],
        ]);
        Assert::same($db->getTableSchema($name, refresh: true)?->getPrimaryKey(), ['experiment', 'subject_id']);
    }

    #[DataProvider('schemasProvider')]
    public function changesHaveAKeyAndAnIndexOfTheExperiment(string $schema): void
    {
        $db = Database::empty();
        $table = $schema === '' ? 'shop_changes' : self::schemaOf($db) . '.shop_changes';
        $this->apply($db, [AbExperimentChangesTableName::class => new AbExperimentChangesTableName($table)]);
        $name = str_replace('main.', '', $table);
        $indexes = [];

        foreach ($db->getSchema()->getTableIndexes($name) as $index) {
            if (!$index->isPrimaryKey) {
                $indexes[$index->name] = [$index->columnNames, $index->isUnique];
            }
        }

        Assert::same($indexes, [str_replace('.', '_', $table) . '_experiment' => [['experiment'], false]]);
        Assert::same($db->getTableSchema($name, refresh: true)?->getPrimaryKey(), ['id']);
    }

    public function experimentsHaveAPrimaryKey(): void
    {
        $db = Database::empty();
        $this->apply($db, []);

        Assert::same($db->getTableSchema('ab_experiments', refresh: true)?->getPrimaryKey(), ['name']);
    }

    public static function schemasProvider(): iterable
    {
        yield 'plain name' => [''];
        yield 'name with a schema' => ['schema'];
    }

    public function theSubjectIsComparedByBytesOnEveryServer(): void
    {
        $db = Database::empty();
        $this->apply($db, []);
        $subject = $db->getTableSchema('ab_assignments')?->getColumn('subject_id');

        Assert::same($subject?->getDbType(), $db->getDriverName() === 'mysql' ? 'varbinary' : 'varchar');
        Assert::same($subject->getSize(), 190);
        Assert::true($subject->isNotNull());
    }

    /**
     * @param array<class-string, object> $services
     *
     * @return list<string>
     */
    private function apply(ConnectionInterface $db, array $services): array
    {
        [$migrator, $service] = $this->tools($db, $services);
        $service->setSourceNamespaces(['Rasuvaeff\Yii3AbTestingDb\Migration']);
        $names = $service->getNewMigrations();

        foreach ($names as $name) {
            $migrator->up($service->makeMigration($name));
        }

        return $names;
    }

    /**
     * @param array<class-string, object> $services
     */
    private function revert(ConnectionInterface $db, array $services): void
    {
        [$migrator, $service] = $this->tools($db, $services);

        foreach ([M261231000000CreateAbExperimentChanges::class, M261229000001CreateAbAssignments::class, M261229000000CreateAbExperiments::class] as $name) {
            $migration = $service->makeRevertibleMigration($name);
            Assert::instanceOf($migration, RevertibleMigrationInterface::class);
            $migrator->down($migration);
        }
    }

    /**
     * @param array<class-string, object> $services
     *
     * @return array{Migrator, MigrationService}
     */
    private function tools(ConnectionInterface $db, array $services): array
    {
        $migrator = new Migrator($db, new NullMigrationInformer());

        return [$migrator, new MigrationService($db, new Injector(new SimpleContainer($services)), $migrator)];
    }

    private static function schemaOf(ConnectionInterface $db): string
    {
        return match ($db->getDriverName()) {
            'mysql' => (string) $db->createCommand('SELECT DATABASE()')->queryScalar(),
            'pgsql' => 'public',
            default => 'main',
        };
    }

    /**
     * @return list<string>|null
     */
    private static function columns(ConnectionInterface $db, string $table): ?array
    {
        return $db->getTableSchema($table, refresh: true)?->getColumnNames();
    }
}
