<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Attachment;
use KimaiPlugin\MileageBundle\Entity\MonthLock;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Service\MonthLockService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class MonthLockServiceTest extends TestCase
{
    /**
     * July 2026 is closed.
     *
     * @param Trip[] $trips linked to every rental and vehicle
     * @param ?bool $mayEditLocked permission of the current user, null = nobody is logged in (console)
     */
    private function service(array $trips = [], ?bool $mayEditLocked = null): MonthLockService
    {
        $locks = $this->createMock(MonthLockRepository::class);
        $locks->method('findLock')->willReturnCallback(
            static fn (User $user, int $year, int $month) => [$year, $month] === [2026, 7] ? new MonthLock($user, $year, $month, $user) : null
        );
        $repository = $this->createMock(TripRepository::class);
        $repository->method('findByRental')->willReturn($trips);
        $repository->method('findByVehicle')->willReturn($trips);

        $tokens = $this->createMock(TokenStorageInterface::class);
        $tokens->method('getToken')->willReturn($mayEditLocked === null ? null : $this->createMock(TokenInterface::class));
        $authorization = $this->createMock(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->with('edit_locked_mileage')->willReturn($mayEditLocked ?? true);

        return new MonthLockService($locks, $repository, $tokens, $authorization);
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

    private function receipt(): Attachment
    {
        return new Attachment('stored.pdf', 'receipt.pdf', 'application/pdf', 1);
    }

    /**
     * @return iterable<string, array{?bool, bool}>
     */
    public static function permissions(): iterable
    {
        yield 'without the permission' => [false, false];
        yield 'with the permission' => [true, true];
        yield 'nobody logged in' => [null, false];
    }

    /**
     * @dataProvider permissions
     */
    public function testWhatMayBeChangedInAClosedMonth(?bool $permission, bool $expected): void
    {
        $user = new User(1);
        $service = $this->service([], $permission);
        $day = new \DateTimeImmutable('2026-07-15');
        $trip = (new Trip())->setUser($user)->setDate($day);

        self::assertSame($expected, $service->mayChange($trip));
        self::assertSame($expected, $service->mayChange($this->rental($user, '2026-07-10', '2026-07-12')));
        self::assertSame($expected, $service->mayChange($this->receipt()->setTrip($trip)));
        self::assertSame($expected, $service->mayChangeDay($user, $day));
        self::assertSame($expected, $service->mayEditLocked());
    }

    public function testOpenMonthsMayBeChangedByEverybody(): void
    {
        $user = new User(1);
        $service = $this->service();
        $day = new \DateTimeImmutable('2026-08-15');
        $trip = (new Trip())->setUser($user)->setDate($day);

        self::assertTrue($service->mayChange($trip));
        self::assertTrue($service->mayChange($this->rental($user, '2026-08-10', '2026-08-12')));
        self::assertTrue($service->mayChange($this->receipt()->setTrip($trip)));
        self::assertTrue($service->mayChangeDay($user, $day));
    }
}
