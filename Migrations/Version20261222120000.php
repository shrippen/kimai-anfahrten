<?php

declare(strict_types=1);

namespace MileageBundle\Migrations;

use App\Doctrine\AbstractMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * Place type "assembly" (Sammelpunkt). The column takes it as it is; only the way back needs a step, because an
 * older version does not know the value and fails on every page with such a place.
 */
final class Version20261222120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'MileageBundle: place type Sammelpunkt';
    }

    public function up(Schema $schema): void
    {
        $this->preventEmptyMigrationWarning();
    }

    public function down(Schema $schema): void
    {
        // "work" keeps the trips from home a commute
        $this->addSql("UPDATE kimai2_ext_mileage_place SET type = 'work' WHERE type = 'assembly'");
    }
}
