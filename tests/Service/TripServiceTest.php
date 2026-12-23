<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Configuration\SystemConfiguration;
use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Attachment;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\VehicleType;
use KimaiPlugin\MileageBundle\Repository\AttachmentRepository;
use KimaiPlugin\MileageBundle\Repository\RentalRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Repository\VehicleRepository;
use KimaiPlugin\MileageBundle\Service\AttachmentStorage;
use KimaiPlugin\MileageBundle\Service\ClosedAmountService;
use KimaiPlugin\MileageBundle\Service\LogbookService;
use KimaiPlugin\MileageBundle\Service\MileageConfiguration;
use KimaiPlugin\MileageBundle\Service\MonthLockService;
use KimaiPlugin\MileageBundle\Service\TripService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class TripServiceTest extends TestCase
{
    private TripRepository&MockObject $trips;
    private RentalRepository&MockObject $rentals;
    private AttachmentRepository&MockObject $receipts;
    private AttachmentStorage&MockObject $files;
    private ClosedAmountService&MockObject $closed;
    private MonthLockService&MockObject $locks;
    private TripService $service;

    protected function setUp(): void
    {
        $this->trips = $this->createMock(TripRepository::class);
        $this->rentals = $this->createMock(RentalRepository::class);
        $this->receipts = $this->createMock(AttachmentRepository::class);
        $this->files = $this->createMock(AttachmentStorage::class);
        $this->closed = $this->createMock(ClosedAmountService::class);
        $this->locks = $this->createMock(MonthLockService::class);
        $this->service = new TripService(
            $this->createMock(VehicleRepository::class),
            $this->rentals,
            $this->trips,
            $this->createMock(LogbookService::class),
            new MileageConfiguration(new SystemConfiguration()),
            $this->locks,
            $this->closed,
            $this->receipts,
            $this->files,
        );
    }

    public function testCommuteGoesFromHomeToWork(): void
    {
        $user = new User(1);
        $user->setPreferenceValue(MileageConfiguration::PREF_HOME_ADDRESS, 'Home');
        $user->setPreferenceValue(MileageConfiguration::PREF_WORK_ADDRESS, 'Work');
        $user->setPreferenceValue(MileageConfiguration::PREF_COMMUTE_KM, '12,5');

        $trip = $this->service->createCommute($user, new \DateTimeImmutable('2026-07-01'));

        self::assertSame(TripPurpose::COMMUTE, $trip->getPurpose());
        self::assertSame('Home', $trip->getStartLocation());
        self::assertSame('Work', $trip->getDestination());
        self::assertSame(12.5, $trip->getDistanceKm());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function joining(): array
    {
        return ['open rental' => [true], 'rental with trips of a closed month' => [false]];
    }

    /**
     * @dataProvider joining
     */
    public function testAForgottenTripJoinsOnlyAnOpenRental(bool $mayJoin): void
    {
        $rental = (new Rental())->setUser(new User(1))->setStartDate(new \DateTimeImmutable('2026-07-30'))->setEndDate(new \DateTimeImmutable('2026-08-02'));
        $trip = (new Trip())->setUser(new User(1))->setDate(new \DateTimeImmutable('2026-08-01'))->setVehicle(VehicleType::RENTAL_CAR);
        $this->rentals->method('findCovering')->willReturn($rental);
        $this->trips->method('findUnlinkedRentalTrips')->willReturn([$trip]);
        $this->closed->method('mayJoin')->with($rental)->willReturn($mayJoin);
        $this->locks->method('mayChange')->willReturn(true);

        $this->service->prepare($trip);
        self::assertSame($mayJoin ? $rental : null, $trip->getRental());
        self::assertSame($mayJoin ? 1 : 0, $this->service->linkRentalTrips($rental));
    }

    public function testTripsOfClosedMonthsAreLinkedWithThePermission(): void
    {
        $rental = (new Rental())->setUser(new User(1))->setStartDate(new \DateTimeImmutable('2026-07-30'))->setEndDate(new \DateTimeImmutable('2026-08-02'));
        $closedTrip = (new Trip())->setUser(new User(1))->setDate(new \DateTimeImmutable('2026-07-31'))->setVehicle(VehicleType::RENTAL_CAR);
        $this->trips->method('findUnlinkedRentalTrips')->willReturn([$closedTrip]);
        $this->closed->method('mayJoin')->willReturn(true);
        $this->locks->method('isTripLocked')->willReturn(true);
        $this->locks->method('mayChange')->with($closedTrip)->willReturnOnConsecutiveCalls(false, true);

        self::assertSame(0, $this->service->linkRentalTrips($rental));
        self::assertSame(1, $this->service->linkRentalTrips($rental));
        self::assertSame($rental, $closedTrip->getRental());
    }

    public function testDeletingATripRemovesItsReceiptFiles(): void
    {
        $trip = new Trip();
        $receipt = new Attachment('a.pdf', 'a.pdf', 'application/pdf', 1);
        $this->receipts->method('findByTrip')->with($trip)->willReturn([$receipt]);

        $this->trips->expects(self::once())->method('remove')->with($trip);
        $this->files->expects(self::once())->method('delete')->with($receipt);

        $this->service->delete($trip);
    }

    public function testDeletingARentalRemovesItsReceiptFiles(): void
    {
        $rental = new Rental();
        $receipt = new Attachment('a.pdf', 'a.pdf', 'application/pdf', 1);
        $this->receipts->method('findByRental')->with($rental)->willReturn([$receipt]);

        $this->rentals->expects(self::once())->method('remove')->with($rental);
        $this->files->expects(self::once())->method('delete')->with($receipt);

        $this->service->deleteRental($rental);
    }

    public function testARefusedDeleteKeepsTheFiles(): void
    {
        $this->receipts->method('findByTrip')->willReturn([new Attachment('a.pdf', 'a.pdf', 'application/pdf', 1)]);
        $this->trips->method('remove')->willThrowException(new AccessDeniedException());

        $this->files->expects(self::never())->method('delete');
        $this->expectException(AccessDeniedException::class);

        $this->service->delete(new Trip());
    }
}
