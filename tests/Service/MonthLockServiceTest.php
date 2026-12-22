<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\MonthLock;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Service\MonthLockService;
use PHPUnit\Framework\TestCase;

class MonthLockServiceTest extends TestCase
{
    /**
     * July 2026 is closed.
     *
     * @param Trip[] $trips linked to every rental and vehicle
     */
    private function service(array $trips = []): MonthLockService
    {
        $locks = $this->createMock(MonthLockRepository::class);
        $locks->method('findLock')->willReturnCallback(
            static fn (User $user, int $year, int $month) => [$year, $month] === [2026, 7] ? new MonthLock($user, $year, $month, $user) : null
        );
        $repository = $this->createMock(TripRepository::class);
        $repository->method('findByRental')->willReturn($trips);
        $repository->method('findByVehicle')->willReturn($trips);

        return new MonthLockService($locks, $repository);
    }

    private function rental(User $user, string $start, string $end): Rental
    {
        $rental = (new Rental())->setUser($user)->setStartDate(new \DateTimeImmutable($start))->setEndDate(new \DateTimeImmutable($end));
        (new \ReflectionProperty(Rental::class, 'id'))->setValue($rental, 1);

        return $rental;
    }

    public function testRentalIsLockedByAnyMonthOfItsPeriod(): void
    {
        $user = new User(1);
        $service = $this->service();

        self::assertTrue($service->isRentalLocked($this->rental($user, '2026-06-30', '2026-07-01')));
        self::assertTrue($service->isRentalLocked($this->rental($user, '2026-07-31', '2026-08-02')));
        self::assertTrue($service->isRentalLocked($this->rental($user, '2026-06-15', '2026-08-15')));
        self::assertFalse($service->isRentalLocked($this->rental($user, '2026-06-01', '2026-06-30')));
        self::assertFalse($service->isRentalLocked($this->rental($user, '2026-08-01', '2026-08-31')));
    }

    public function testRentalIsLockedByALinkedTripOutsideItsPeriod(): void
    {
        $user = new User(1);
        $trip = (new Trip())->setUser($user)->setDate(new \DateTimeImmutable('2026-07-01'));

        self::assertTrue($this->service([$trip])->isRentalLocked($this->rental($user, '2026-06-28', '2026-06-30')));
    }

    public function testVehicleIsLockedByATripOfAClosedMonth(): void
    {
        $user = new User(1);
        $open = (new Trip())->setUser($user)->setDate(new \DateTimeImmutable('2026-06-30'));
        $closed = (new Trip())->setUser($user)->setDate(new \DateTimeImmutable('2026-07-01'));

        self::assertFalse($this->service([$open])->isVehicleLocked(new Vehicle()));
        self::assertTrue($this->service([$open, $closed])->isVehicleLocked(new Vehicle()));
    }
}
