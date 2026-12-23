<?php

declare(strict_types=1);

namespace MileageBundle\Migrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * From when until when a place is the home or workplace. Existing places keep counting for every day.
 */
final class Version20261222220000 extends AbstractMigration
{
    private const TABLE = 'kimai2_ext_mileage_place';

    public function getDescription(): string
    {
        return 'MileageBundle: period of a home or workplace';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable(self::TABLE);
        if ($table->hasColumn('valid_from')) {
            return;
        }

        $table->addColumn('valid_from', 'date_immutable', ['notnull' => false]);
        $table->addColumn('valid_to', 'date_immutable', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable(self::TABLE);
        if (!$table->hasColumn('valid_from')) {
            return;
        }

        $table->dropColumn('valid_from');
        $table->dropColumn('valid_to');
    }
}
