<?php

declare(strict_types=1);

namespace MileageBundle\Migrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * The history also names vehicles, places and rentals whose change altered amounts of a closed month.
 */
final class Version20261222200000 extends AbstractMigration
{
    private const TABLE = 'kimai2_ext_mileage_audit';

    public function getDescription(): string
    {
        return 'MileageBundle: vehicles, places and rentals in the history';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable(self::TABLE);
        if ($table->hasColumn('subject')) {
            return;
        }

        $table->addColumn('subject', 'string', ['length' => 16, 'notnull' => true, 'default' => 'trip']);
        $table->addColumn('subject_name', 'string', ['length' => 100, 'notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        if (!$schema->getTable(self::TABLE)->hasColumn('subject')) {
            return;
        }

        // Older versions take every entry for one of a trip. In one statement each: a change to the schema object runs before them.
        $this->addSql('DELETE FROM ' . self::TABLE . " WHERE subject <> 'trip'");
        $this->addSql('ALTER TABLE ' . self::TABLE . ' DROP subject, DROP subject_name');
    }
}
