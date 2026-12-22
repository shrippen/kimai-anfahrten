<?php

declare(strict_types=1);

namespace MileageBundle\Migrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Trip purpose "family" (Familienheimfahrt). The columns take it as it is; only the way back needs a step, because an
 * older version does not know the value and fails on every page with such a trip.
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
        // private: older versions deduct nothing for it; there and back as before
        $this->addSql("UPDATE kimai2_ext_mileage_trip SET purpose = 'private', round_trip = 1 WHERE purpose = 'family'");
        $this->addSql("UPDATE kimai2_ext_mileage_suggestion SET purpose = 'private' WHERE purpose = 'family'");
    }
}
