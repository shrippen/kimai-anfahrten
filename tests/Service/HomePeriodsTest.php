<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
use KimaiPlugin\MileageBundle\Service\HomePeriods;
use PHPUnit\Framework\TestCase;

class HomePeriodsTest extends TestCase
{
    public function testAHomeWithoutOneBeforeItIsPointedOut(): void
    {
        $place = static fn (PlaceType $type, ?string $from, ?string $to) => (new Place())->setType($type)
            ->setValidFrom($from === null ? null : new \DateTimeImmutable($from))->setValidTo($to === null ? null : new \DateTimeImmutable($to));
        $new = $place(PlaceType::HOME, '2026-08-01', null);

        self::assertTrue(HomePeriods::lacksHomeBefore($new, [$new]));
        self::assertTrue(HomePeriods::lacksHomeBefore($new, [$new, $place(PlaceType::WORK, null, null), $place(PlaceType::HOME, null, '2026-06-30')]));
        self::assertFalse(HomePeriods::lacksHomeBefore($new, [$new, $place(PlaceType::HOME, null, '2026-07-31')]));
        self::assertFalse(HomePeriods::lacksHomeBefore($place(PlaceType::HOME, null, null), []));
        self::assertFalse(HomePeriods::lacksHomeBefore($place(PlaceType::WORK, '2026-08-01', null), []));
    }
}
