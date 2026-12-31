<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Migration;

use Rasuvaeff\Yii3AbTestingDb\AbExperimentChangesTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * @api
 */
final readonly class M261231000000CreateAbExperimentChanges implements RevertibleMigrationInterface, TransactionalMigrationInterface
{
    private string $table;

    public function __construct(?AbExperimentChangesTableName $table = null)
    {
        $this->table = ($table ?? new AbExperimentChangesTableName())->value;
    }

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        $b->createTable($this->table, [
            'id' => 'bigpk',
            'experiment' => 'string(64) NOT NULL',
            'action' => 'string(16) NOT NULL',
            'actor' => 'string(64) NULL',
            // UTC, as text: the same form and precision on every server
            'changed_at' => 'string(26) NOT NULL',
            'revision' => 'integer NOT NULL',
            'state' => 'string(16) NOT NULL',
            'variants' => 'text NOT NULL',
            'fallback_variant' => 'string(64) NOT NULL',
            'salt' => 'string(128) NOT NULL',
            'targeting' => 'text NULL',
        ]);
        $b->createIndex($this->table, str_replace('.', '_', $this->table) . '_experiment', 'experiment');
    }

    #[\Override]
    public function down(MigrationBuilder $b): void
    {
        $b->dropTable($this->table);
    }
}
