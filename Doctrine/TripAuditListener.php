<?php

namespace KimaiPlugin\MileageBundle\Doctrine;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use KimaiPlugin\MileageBundle\Entity\Attachment;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\ProvidedMeals;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\TripAudit;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Enum\AuditSubject;
use KimaiPlugin\MileageBundle\Service\ClosedAmountService;
use KimaiPlugin\MileageBundle\Service\MonthLockService;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Central guard for every way a trip is written (UI, API, import, suggestions):
 * - closed months can only be changed with "edit_locked_mileage"
 * - each change is written to the audit log (electronic logbook requirement)
 *
 * Receipts: adding one to a closed month is allowed (handing in later), changing or deleting needs
 * "edit_locked_mileage". Receipts of trips are listed in the trip's audit log.
 *
 * Rentals, places, vehicles: amounts of closed months are calculated from them, so a change that alters one needs
 * "edit_locked_mileage" and is logged, too; the same for a trip of an open month that shares a rental with a closed
 * one ({@see ClosedAmountService}).
 *
 * Provided meals: they cut the meal allowance of their day, so in a closed month they need "edit_locked_mileage".
 *
 * Vehicles: one that a trip of a closed month has cannot be deleted, whatever the permission. The database
 * would clear it from the trip without an entry in the audit log. Trips of open months get that entry.
 */
#[AsDoctrineListener(event: Events::onFlush, priority: 50)]
#[AsDoctrineListener(event: Events::postFlush)]
class TripAuditListener
{
    private const IGNORED = ['createdAt'];

    /** @var list<Trip|Place> */
    private array $inserted = [];
    private bool $flushing = false;

    public function __construct(
        private readonly MonthLockService $lockService,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly ClosedAmountService $closedAmounts,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        if ($this->flushing) {
            return;
        }

        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $auditMeta = $em->getClassMetadata(TripAudit::class);

        $this->guardVehicles($args);
        $this->guardAmounts($args);
        $this->guardProvidedMeals($uow);

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Trip) {
                $this->assertMayChange($entity);
                $this->inserted[] = $entity;
            } elseif ($entity instanceof Attachment && $entity->getTrip()?->getId() !== null) {
                $this->auditReceipt($args, $entity, TripAudit::RECEIPT_ADD);
            }
        }

        foreach ([...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions()] as $entity) {
            if (!$entity instanceof Attachment) {
                continue;
            }
            $this->assertMayChange($entity);
            if ($uow->isScheduledForDelete($entity) && $entity->getTrip()?->getId() !== null && !$uow->isScheduledForDelete($entity->getTrip())) {
                $this->auditReceipt($args, $entity, TripAudit::RECEIPT_DELETE);
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Trip) {
                continue;
            }
            $changes = [];
            foreach ($uow->getEntityChangeSet($entity) as $field => $change) {
                if (\in_array($field, self::IGNORED, true) || !\is_array($change)) {
                    continue;
                }
                $old = self::normalize($change[0] ?? null);
                $new = self::normalize($change[1] ?? null);
                if ($old !== $new) {
                    $changes[$field] = [$old, $new];
                }
            }
            if ($changes === []) {
                continue;
            }

            $locked = $this->tripTouchesClosed($uow, $entity, $changes['date'][0] ?? null);
            if ($locked) {
                $this->assertMayEditLocked();
            }

            $audit = new TripAudit((int) $entity->getId(), $entity->getUser(), $this->currentUser(), TripAudit::UPDATE, $changes, $locked);
            $em->persist($audit);
            $uow->computeChangeSet($auditMeta, $audit);
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if (!$entity instanceof Trip) {
                continue;
            }
            $locked = $this->closedAmounts->deleteTouchesClosed($entity);
            if ($locked) {
                $this->assertMayEditLocked();
            }
            $audit = new TripAudit((int) $entity->getId(), $entity->getUser(), $this->currentUser(), TripAudit::DELETE, self::snapshot($entity), $locked);
            $em->persist($audit);
            $uow->computeChangeSet($auditMeta, $audit);
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        if ($this->flushing || $this->inserted === []) {
            return;
        }

        $em = $args->getObjectManager();
        $inserted = $this->inserted;
        $this->inserted = [];

        foreach ($inserted as $record) {
            if ($record instanceof Place) {
                $em->persist($this->subjectAudit($record, TripAudit::CREATE, $this->values($record)));
            } elseif ($record->getId() !== null) {
                $em->persist(new TripAudit($record->getId(), $record->getUser(), $this->currentUser(), TripAudit::CREATE, self::snapshot($record), $this->lockService->isTripLocked($record)));
            }
        }

        $this->flushing = true;
        try {
            $em->flush();
        } finally {
            $this->flushing = false;
        }
    }

    private function tripTouchesClosed(UnitOfWork $uow, Trip $trip, mixed $oldDate): bool
    {
        // Moving a trip out of a closed month is a change of that month, too.
        $user = $trip->getUser();
        if ($user !== null && \is_string($oldDate) && $this->lockService->isLocked($user, new \DateTimeImmutable($oldDate))) {
            return true;
        }

        return $this->lockService->isTripLocked($trip) || $this->closedAmounts->touchesClosed($trip, $this->before($uow, $trip));
    }

    private function guardVehicles(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if (!$entity instanceof Vehicle) {
                continue;
            }
            if ($this->lockService->isVehicleLocked($entity)) {
                throw new AccessDeniedException('A closed month of the logbook has this vehicle.');
            }

            // the database clears it from these trips
            foreach ($this->closedAmounts->tripsWith($entity) as $trip) {
                $audit = new TripAudit((int) $trip->getId(), $trip->getUser(), $this->currentUser(), TripAudit::UPDATE, ['assignedVehicle' => [self::normalize($entity), null]], false);
                $em->persist($audit);
                $uow->computeChangeSet($em->getClassMetadata(TripAudit::class), $audit);
            }
        }
    }

    private function guardProvidedMeals(UnitOfWork $uow): void
    {
        foreach ([...$uow->getScheduledEntityInsertions(), ...$uow->getScheduledEntityUpdates(), ...$uow->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof ProvidedMeals && !$this->lockService->mayChangeDay($entity->getUser(), $entity->getDate())) {
                $this->refuse();
            }
        }
    }

    /**
     * Vehicles, places and rentals: a change of amounts of a closed month is refused or logged.
     */
    private function guardAmounts(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();
        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Place && $this->closedAmounts->addTouchesClosed($entity)) {
                $this->assertMayEditLocked();
                $this->inserted[] = $entity;
            }
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof Vehicle && !$entity instanceof Place && !$entity instanceof Rental) {
                continue;
            }
            $before = $this->before($uow, $entity);
            if (!$this->closedAmounts->touchesClosed($entity, $before)) {
                continue;
            }
            $this->assertMayEditLocked();

            $changes = [];
            foreach ($this->closedAmounts->amounts($entity) as $field => $value) {
                $change = [self::normalize($before[$field]), self::normalize($value)];
                if ($change[0] !== $change[1]) {
                    $changes[$field] = $change;
                }
            }
            $this->auditSubject($args, $entity, TripAudit::UPDATE, $changes);
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ((!$entity instanceof Place && !$entity instanceof Rental) || !$this->closedAmounts->deleteTouchesClosed($entity)) {
                continue;
            }
            $this->assertMayEditLocked();
            $this->auditSubject($args, $entity, TripAudit::DELETE, $this->values($entity));
        }
    }

    /**
     * @return array<string, array{null, mixed}>
     */
    private function values(Place|Rental $record): array
    {
        $values = array_filter(array_map(self::normalize(...), $this->closedAmounts->amounts($record)), static fn (mixed $value) => $value !== null);

        return array_map(static fn (mixed $value) => [null, $value], $values);
    }

    /**
     * @return array<string, mixed> the amounts before the change
     */
    private function before(UnitOfWork $uow, Vehicle|Place|Rental|Trip $entity): array
    {
        $before = $this->closedAmounts->amounts($entity);
        foreach ($uow->getEntityChangeSet($entity) as $field => $change) {
            if (\array_key_exists($field, $before) && \is_array($change)) {
                // Doctrine gives the old value of an enum as its text
                $before[$field] = $before[$field] instanceof \BackedEnum && \is_scalar($change[0]) ? $before[$field]::from($change[0]) : $change[0];
            }
        }

        return $before;
    }

    /**
     * @param array<string, array{0: mixed, 1: mixed}> $changes
     */
    private function auditSubject(OnFlushEventArgs $args, Vehicle|Place|Rental $record, string $action, array $changes): void
    {
        $em = $args->getObjectManager();
        $audit = $this->subjectAudit($record, $action, $changes);
        $em->persist($audit);
        $em->getUnitOfWork()->computeChangeSet($em->getClassMetadata(TripAudit::class), $audit);
    }

    /**
     * @param array<string, array{0: mixed, 1: mixed}> $changes
     */
    private function subjectAudit(Vehicle|Place|Rental $record, string $action, array $changes): TripAudit
    {
        [$subject, $name] = match (true) {
            $record instanceof Vehicle => [AuditSubject::VEHICLE, $record->getLabel()],
            $record instanceof Place => [AuditSubject::PLACE, $record->getName()],
            $record instanceof Rental => [AuditSubject::RENTAL, $record->getProvider()],
        };

        return new TripAudit((int) $record->getId(), $record->getUser(), $this->currentUser(), $action, $changes, true, $subject, $name);
    }

    private function auditReceipt(OnFlushEventArgs $args, Attachment $attachment, string $action): void
    {
        $em = $args->getObjectManager();
        /** @var Trip $trip */
        $trip = $attachment->getTrip();
        $audit = new TripAudit((int) $trip->getId(), $trip->getUser(), $this->currentUser(), $action, ['receipt' => [null, $attachment->getOriginalName()]], $this->lockService->isTripLocked($trip));
        $em->persist($audit);
        $em->getUnitOfWork()->computeChangeSet($em->getClassMetadata(TripAudit::class), $audit);
    }

    private function assertMayChange(Trip|Attachment $record): void
    {
        $rental = $record instanceof Trip ? $record->getRental() : null;
        if (!$this->lockService->mayChange($record) || ($rental !== null && !$this->closedAmounts->mayJoin($rental))) {
            $this->refuse();
        }
    }

    private function assertMayEditLocked(): void
    {
        if (!$this->lockService->mayEditLocked()) {
            $this->refuse();
        }
    }

    private function refuse(): never
    {
        throw new AccessDeniedException('This month of the logbook is closed.');
    }

    private function currentUser(): ?User
    {
        $user = $this->tokenStorage->getToken()?->getUser();

        return $user instanceof User ? $user : null;
    }

    /**
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private static function snapshot(Trip $trip): array
    {
        $values = [
            'date' => $trip->getDate(),
            'departureAt' => $trip->getDepartureAt(),
            'arrivalAt' => $trip->getArrivalAt(),
            'purpose' => $trip->getPurpose(),
            'vehicle' => $trip->getVehicle(),
            'licensePlate' => $trip->getLicensePlate(),
            'startLocation' => $trip->getStartLocation(),
            'destination' => $trip->getDestination(),
            'distanceKm' => $trip->getDistanceKm(),
            'roundTrip' => $trip->isRoundTrip(),
            'odometerStart' => $trip->getOdometerStart(),
            'odometerEnd' => $trip->getOdometerEnd(),
            'costs' => $trip->getCosts(),
            'comment' => $trip->getComment(),
        ];

        $result = [];
        foreach ($values as $field => $value) {
            $value = self::normalize($value);
            if ($value !== null) {
                $result[$field] = [null, $value];
            }
        }

        return $result;
    }

    private static function normalize(mixed $value): string|int|float|bool|null
    {
        return match (true) {
            $value === null, \is_scalar($value) => $value,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::ATOM),
            $value instanceof \BackedEnum => $value->value,
            // with the name: it may be gone later
            $value instanceof Vehicle => \sprintf('%s (#%d)', $value->getLabel(), $value->getId()),
            $value instanceof Place => \sprintf('%s (#%d)', $value->getName(), $value->getId()),
            \is_object($value) && method_exists($value, 'getId') => $value->getId(),
            default => get_debug_type($value),
        };
    }
}
