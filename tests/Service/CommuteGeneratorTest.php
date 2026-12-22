<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Configuration\SystemConfiguration;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Service\CommuteGenerator;
use KimaiPlugin\MileageBundle\Service\MileageConfiguration;
use KimaiPlugin\MileageBundle\Service\MonthLockService;
use KimaiPlugin\MileageBundle\Service\TripService;
use PHPUnit\Framework\TestCase;

class CommuteGeneratorTest extends TestCase
{
    public function testDaysOfAClosedMonthAreSkipped(): void
    {
        $locks = $this->createMock(MonthLockService::class);
        $locks->method('mayChangeDay')->willReturnCallback(static fn (User $user, \DateTimeInterface $day) => $day->format('Y-m-d') !== '2026-07-02');
        $trips = $this->createMock(TripRepository::class);
        $trips->expects(self::once())->method('save');
        $service = $this->createMock(TripService::class);
        $service->method('createTrip')->willReturn(new Trip());

        $generator = new CommuteGenerator($this->createMock(EntityManagerInterface::class), $trips, new MileageConfiguration(new SystemConfiguration()), $service, $locks);

        self::assertSame(['created' => 1, 'locked' => 1], $generator->create(new User(1), ['2026-07-01', '2026-07-02'], 12.5, 2026, 7));
    }
}
