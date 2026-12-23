<?php

namespace KimaiPlugin\MileageBundle\Tests\Doctrine;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use KimaiPlugin\MileageBundle\Doctrine\TripAuditListener;
use KimaiPlugin\MileageBundle\Entity\Attachment;
use KimaiPlugin\MileageBundle\Entity\MonthLock;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\ProvidedMeals;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\TripAudit;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Service\ClosedAmountService;
use KimaiPlugin\MileageBundle\Service\MonthLockService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The last line of the lock: what a flush may write. July 2026 is closed.
 */
class TripAuditListenerTest extends TestCase
{
    private const MAY_EDIT_LOCKED = true;

    /**
     * @param array{insert?: list<object>, update?: list<object>, delete?: list<object>} $scheduled
     * @param array<string, array{mixed, mixed}> $changes
     * @param string $linkedTrip date of the trip that every vehicle and every saved rental and place has
     * @return list<object> what was written beside it
     */
    private function flush(array $scheduled, array $changes = [], bool $mayEditLocked = false, string $linkedTrip = '2026-07-01'): array
    {
        $locks = $this->createMock(MonthLockRepository::class);
        $locks->method('findLock')->willReturnCallback(
            static fn (User $user, int $year, int $month) => [$year, $month] === [2026, 7] ? new MonthLock($user, $year, $month, $user) : null
        );
        $authorization = $this->createMock(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->with('edit_locked_mileage')->willReturn($mayEditLocked);
        $tokens = $this->createMock(TokenStorageInterface::class);
        $tokens->method('getToken')->willReturn($this->createMock(TokenInterface::class));

        $unitOfWork = $this->createMock(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn($scheduled['insert'] ?? []);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn($scheduled['update'] ?? []);
        $unitOfWork->method('getScheduledEntityDeletions')->willReturn($scheduled['delete'] ?? []);
        $unitOfWork->method('getEntityChangeSet')->willReturn($changes);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $written = [];
        $entityManager->method('persist')->willReturnCallback(static function (object $record) use (&$written): void {
            $written[] = $record;
        });
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getClassMetadata')->willReturnCallback(static fn (string $class) => new ClassMetadata($class));

        $locks->method('findByUser')->willReturn([new MonthLock(new User(1), 2026, 7, null)]);

        $trips = $this->createMock(TripRepository::class);
        foreach (['findByVehicle', 'findByRental', 'findByPlace'] as $method) {
            $trips->method($method)->willReturn([$this->saved($this->trip($linkedTrip))]);
        }
        $service = new MonthLockService($locks, $trips, $tokens, $authorization);
        $closed = new ClosedAmountService($service, $locks, $trips);
        (new TripAuditListener($service, $tokens, $closed))->onFlush(new OnFlushEventArgs($entityManager));

        return $written;
    }

    private function rental(string $start, string $end): Rental
    {
        return (new Rental())->setUser(new User(1))->setStartDate(new \DateTimeImmutable($start))->setEndDate(new \DateTimeImmutable($end));
    }

    private function trip(string $date): Trip
    {
        return (new Trip())->setUser(new User(1))->setDate(new \DateTimeImmutable($date));
    }

    private function receipt(Trip $trip): Attachment
    {
        return (new Attachment('a.pdf', 'a.pdf', 'application/pdf', 1))->setTrip($trip);
    }

    public function testANewTripInAClosedMonthIsRefused(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->flush(['insert' => [$this->trip('2026-07-15')]]);
    }

    public function testDeletingAReceiptOfAClosedMonthIsRefused(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->flush(['delete' => [$this->receipt($this->trip('2026-07-15'))]]);
    }

    public function testDeletingARentalOfAClosedMonthIsRefused(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->flush(['delete' => [$this->rental('2026-07-10', '2026-07-12')]]);
    }

    public function testChangingTheCostsOfARentalOfAClosedMonthIsRefused(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->flush(['update' => [$this->rental('2026-07-10', '2026-07-12')]], ['rentalCosts' => [100.0, 90.0]]);
    }

    public function testMovingARentalOutOfAClosedMonthIsRefused(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->flush(['update' => [$this->rental('2026-08-10', '2026-08-12')]], [
            'startDate' => [new \DateTimeImmutable('2026-07-10'), new \DateTimeImmutable('2026-08-10')],
            'endDate' => [new \DateTimeImmutable('2026-07-12'), new \DateTimeImmutable('2026-08-12')],
        ]);
    }

    public function testOtherRentalsMayBeWritten(): void
    {
        $this->expectNotToPerformAssertions();

        $this->flush(['update' => [$this->rental('2026-08-10', '2026-08-12')]], ['rentalCosts' => [100.0, 90.0]]);
        $this->flush(['delete' => [$this->rental('2026-08-10', '2026-08-12')]]);
        // a new one changes no trip of the closed month
        $this->flush(['insert' => [$this->rental('2026-07-10', '2026-07-12')]]);
        $this->flush(['delete' => [$this->rental('2026-07-10', '2026-07-12')]], [], self::MAY_EDIT_LOCKED);
    }

    public function testDeletingAVehicleOfAClosedMonthIsRefusedForEverybody(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->flush(['delete' => [new Vehicle()]], [], self::MAY_EDIT_LOCKED);
    }

    public function testTripsOfOpenMonthsSayThatTheirVehicleIsGone(): void
    {
        $vehicle = $this->saved((new Vehicle())->setUser(new User(1))->setName('Kombi')->setLicensePlate('M-AB 1'));
        $written = $this->flush(['delete' => [$vehicle]], linkedTrip: '2026-08-01');

        self::assertCount(1, $written);
        self::assertInstanceOf(TripAudit::class, $written[0]);
        self::assertSame([5, TripAudit::UPDATE, false], [$written[0]->getTripId(), $written[0]->getAction(), $written[0]->isLockedMonth()]);
        self::assertSame(['assignedVehicle' => [$vehicle->getLabel() . ' (#5)', null]], $written[0]->getChanges());
    }

    public function testMealsOfAClosedMonthAreRefused(): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->flush(['delete' => [new ProvidedMeals(new User(1), new \DateTimeImmutable('2026-07-10'))]]);
    }

    public function testMealsOfAnOpenMonthAreWritten(): void
    {
        $this->expectNotToPerformAssertions();

        $this->flush(['insert' => [new ProvidedMeals(new User(1), new \DateTimeImmutable('2026-08-10'))]]);
    }

    /**
     * @template T of object
     * @param T $record
     * @return T
     */
    private function saved(object $record): object
    {
        (new \ReflectionProperty($record, 'id'))->setValue($record, 5);

        return $record;
    }

    /**
     * What changed amounts of the closed July without a word until 0.11.0. Doctrine gives the old value of an enum as
     * its text.
     *
     * @return iterable<string, array{string, string, array<string, array{mixed, mixed}>}>
     */
    public static function amounts(): iterable
    {
        yield 'vehicle becomes a business asset' => ['update', 'vehicle', ['businessAsset' => [false, true]]];
        yield 'list price' => ['update', 'vehicle', ['listPrice' => [30000.0, 40000.0]]];
        yield 'vehicle no longer used in July' => ['update', 'vehicle', ['validFrom' => [null, new \DateTimeImmutable('2026-08-01')]]];
        yield 'smaller radius of the home' => ['update', 'home', ['radius' => [500, 150]]];
        yield 'home becomes another place' => ['update', 'customer', ['type' => ['home', 'customer']]];
        yield 'place of a closed trip moves' => ['update', 'customer', ['latitude' => [52.0, 53.0]]];
        yield 'new home for closed months' => ['insert', 'home', []];
        yield 'home deleted' => ['delete', 'home', []];
        yield 'place of a closed trip deleted' => ['delete', 'customer', []];
        yield 'trip of an open month joins the rental' => ['insert', 'trip', []];
        yield 'trip of an open month leaves the rental' => ['delete', 'trip', []];
        yield 'trip of an open month gets longer' => ['update', 'trip', ['distanceKm' => [100.0, 200.0]]];
    }

    /**
     * The state after the change.
     */
    private function record(string $kind): Vehicle|Place|Trip
    {
        $rental = $this->saved($this->rental('2026-07-30', '2026-08-02'));

        return $this->saved(match ($kind) {
            'vehicle' => (new Vehicle())->setUser(new User(1))->setBusinessAsset(true)->setListPrice(40000)->setValidFrom(new \DateTimeImmutable('2026-08-01')),
            'home' => (new Place())->setUser(new User(1))->setName('Zuhause')->setType(PlaceType::HOME)->setRadius(150),
            'customer' => (new Place())->setUser(new User(1))->setName('Kunde')->setType(PlaceType::CUSTOMER)->setLatitude(53.0),
            default => $this->trip('2026-08-01')->setDistanceKm(200)->setRental($rental),
        });
    }

    /**
     * @dataProvider amounts
     * @param array<string, array{mixed, mixed}> $changes
     */
    public function testAmountsOfAClosedMonthStay(string $action, string $kind, array $changes): void
    {
        $this->flush([$action => [$this->record($kind)]], $changes, self::MAY_EDIT_LOCKED);

        $this->expectException(AccessDeniedException::class);
        $this->flush([$action => [$this->record($kind)]], $changes);
    }

    public function testWhatChangesNoAmountIsWritten(): void
    {
        $this->expectNotToPerformAssertions();

        $rental = $this->saved($this->rental('2026-07-10', '2026-07-12'));
        $this->flush(['update' => [$rental]], ['provider' => ['A', 'B'], 'comment' => [null, 'x']]);
        // sold in August: it was in use in July before and after
        $this->flush(['update' => [(new Vehicle())->setUser(new User(1))->setValidTo(new \DateTimeImmutable('2026-08-20'))]], ['name' => ['A', 'B'], 'validTo' => [null, new \DateTimeImmutable('2026-08-20')]]);
        $this->flush(['update' => [$this->record('home')]], ['name' => ['Zuhause', 'Daheim'], 'customer' => [null, null]]);
        $this->flush(['update' => [$this->record('customer')]], ['radius' => [100, 150], 'name' => ['A', 'B']]);
        $this->flush(['update' => [$this->record('trip')]], ['comment' => [null, 'x'], 'purpose' => ['private', 'business']]);
        $this->flush(['update' => [$this->record('customer')]], ['type' => ['other', 'customer']]);
        $this->flush(['insert' => [$this->trip('2026-08-01')->setRental($this->rental('2026-07-30', '2026-08-02'))]]);
    }
}
