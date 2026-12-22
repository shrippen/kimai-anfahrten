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
use KimaiPlugin\MileageBundle\Entity\ProvidedMeals;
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
     */
    private function flush(array $scheduled, array $changes = [], bool $mayEditLocked = false): void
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
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getClassMetadata')->willReturnCallback(static fn (string $class) => new ClassMetadata($class));

        // every vehicle has a trip of the closed month
        $trips = $this->createMock(TripRepository::class);
        $trips->method('findByVehicle')->willReturn([(new Trip())->setUser(new User(1))->setDate(new \DateTimeImmutable('2026-07-01'))]);
        $service = new MonthLockService($locks, $trips, $tokens, $authorization);
        (new TripAuditListener($service, $tokens))->onFlush(new OnFlushEventArgs($entityManager));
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
}
