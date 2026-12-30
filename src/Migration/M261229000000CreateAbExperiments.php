<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Migration;

use Rasuvaeff\Yii3AbTestingDb\AbExperimentsTableName;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Migration\RevertibleMigrationInterface;
use Yiisoft\Db\Migration\TransactionalMigrationInterface;

/**
 * @api
 */
final readonly class M261229000000CreateAbExperiments implements RevertibleMigrationInterface, TransactionalMigrationInterface
{
    private string $table;

    public function __construct(?AbExperimentsTableName $table = null)
    {
        $this->table = ($table ?? new AbExperimentsTableName())->value;
    }

    #[\Override]
    public function up(MigrationBuilder $b): void
    {
        $b->createTable($this->table, [
            'name' => 'string(64) NOT NULL PRIMARY KEY',
            'state' => 'string(16) NOT NULL',
            // JSON as text: a JSON column would reorder keys on one server and turn 1.0 into 1 on another
            'variants' => 'text NOT NULL',
            'fallback_variant' => 'string(64) NOT NULL',
            'salt' => 'string(128) NOT NULL',
            'targeting' => 'text NULL',
            'revision' => 'integer NOT NULL',
            // UTC, as text: the same form and precision on every server
            'created_at' => 'string(26) NOT NULL',
            'updated_at' => 'string(26) NOT NULL',
        ]);
    }

    #[\Override]
    public function down(MigrationBuilder $b): void
    {
        $b->dropTable($this->table);
    }
}
