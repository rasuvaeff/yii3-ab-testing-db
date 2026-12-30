<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Migration;

use Rasuvaeff\Yii3AbTestingDb\AbAssignmentsTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * @api
 */
final readonly class M261229000001CreateAbAssignments implements RevertibleMigrationInterface, TransactionalMigrationInterface
{
    private string $table;

    public function __construct(?AbAssignmentsTableName $table = null)
    {
        $this->table = ($table ?? new AbAssignmentsTableName())->value;
    }

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        // MySQL and MariaDB compare text by a collation that ignores case and accents: two
        // subjects would share a variant
        $subject = $b->getDb()->getDriverName() === 'mysql' ? 'varbinary(190)' : 'string(190)';

        // the command and not the builder of migrations: that one takes named columns only
        $b->getDb()->createCommand()->createTable($this->table, [
            'experiment' => 'string(64) NOT NULL',
            'subject_id' => $subject . ' NOT NULL',
            'variant' => 'string(64) NOT NULL',
            'salt_fingerprint' => 'string(16) NOT NULL',
            'allocation_id' => 'string(16) NOT NULL',
            // UTC; the package does not read it, it is there to clean up old rows by
            'stored_at' => 'string(26) NOT NULL',
            // one row per subject and experiment, which put() and transfer() rely on. A key and
            // not a unique index: logical replication and `sql_require_primary_key` need one.
            // Declared with the table, because SQLite cannot add it later
            'PRIMARY KEY ([[experiment]], [[subject_id]])',
        ])->execute();

        // for forget() and transfer(), which do not name an experiment
        $b->createIndex($this->table, str_replace('.', '_', $this->table) . '_subject', 'subject_id');
    }

    #[\Override]
    public function down(MigrationBuilder $b): void
    {
        $b->dropTable($this->table);
    }
}
