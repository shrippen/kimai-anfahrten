<?php

declare(strict_types=1);

namespace MileageBundle\Migrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Meals provided on a day of a business journey (they cut the meal allowance).
 */
final class Version20261222000000 extends AbstractMigration
{
    private const TABLE = 'kimai2_ext_mileage_provided_meals';

    public function getDescription(): string
    {
        return 'MileageBundle: meals provided on business journeys';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $table = $schema->createTable(self::TABLE);
        $table->addColumn('id', 'integer', ['autoincrement' => true, 'notnull' => true]);
        $table->addColumn('user_id', 'integer', ['notnull' => true]);
        $table->addColumn('date', 'date_immutable', ['notnull' => true]);
        $table->addColumn('breakfast', 'boolean', ['notnull' => true]);
        $table->addColumn('lunch', 'boolean', ['notnull' => true]);
        $table->addColumn('dinner', 'boolean', ['notnull' => true]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['user_id', 'date'], 'uniq_mileage_provided_meals');
        $table->addForeignKeyConstraint('kimai2_users', ['user_id'], ['id'], ['onDelete' => 'CASCADE'], 'FK_MILEAGE_MEALS_USER');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable(self::TABLE)) {
            $schema->dropTable(self::TABLE);
        }
    }
}
