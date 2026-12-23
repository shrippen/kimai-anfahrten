<?php

declare(strict_types=1);

namespace MileageBundle\Migrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Trip purposes "family" and "family_back" (Familienheimfahrt). The columns take it as it is; only the way back needs a step, because an
 * older version does not know the values and fails on every page with such a trip.
 */
final class Version20261222140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MileageBundle: trip purpose Familienheimfahrt';
    }

    public function up(Schema $schema): void
    {
        $this->preventEmptyMigrationWarning();
    }

    public function down(Schema $schema): void
    {
        // private: older versions deduct nothing for it
        $this->addSql("UPDATE kimai2_ext_mileage_trip SET purpose = 'private' WHERE purpose IN ('family', 'family_back')");
        $this->addSql("UPDATE kimai2_ext_mileage_suggestion SET purpose = 'private' WHERE purpose IN ('family', 'family_back')");
    }
}
