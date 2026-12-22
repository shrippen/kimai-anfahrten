<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Attachment;
use KimaiPlugin\MileageBundle\Entity\MonthLock;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Enum\MonthStatus;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Which months are closed, and what the current user may change in them. Pages, API, import and the guard on
 * every write ask here.
 */
class MonthLockService
{
    /** @var array<string, bool> */
    private array $cache = [];

    public function __construct(
        private readonly MonthLockRepository $repository,
        private readonly TripRepository $tripRepository,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * May the current user change or delete this? Yes in open months, in closed ones only with "edit_locked_mileage".
     */
    public function mayChange(Trip|Rental|Attachment $record): bool
    {
        $locked = match (true) {
            $record instanceof Trip => $this->isTripLocked($record),
            $record instanceof Rental => $this->isRentalLocked($record),
            $record instanceof Attachment => $this->isAttachmentLocked($record),
        };

        return !$locked || $this->mayEditLocked();
    }

    /**
     * The same for a day of a user without a trip yet, e.g. a suggestion or a commute to create.
     */
    public function mayChangeDay(User $user, \DateTimeInterface $day): bool
    {
        return !$this->isLocked($user, $day) || $this->mayEditLocked();
    }

    public function mayEditLocked(): bool
    {
        // Without a logged-in user (console) there is nobody who could have the permission.
        return $this->tokenStorage->getToken() !== null && $this->authorizationChecker->isGranted('edit_locked_mileage');
    }

    public function isLocked(User $user, \DateTimeInterface $date): bool
    {
        $key = $user->getId() . '-' . $date->format('Y-n');

        return $this->cache[$key] ??= $this->repository->findLock($user, (int) $date->format('Y'), (int) $date->format('n'))?->isLocked() === true;
    }

    public function isTripLocked(Trip $trip): bool
    {
        $user = $trip->getUser();
        $date = $trip->getDate();

        return $user !== null && $date !== null && $this->isLocked($user, $date);
    }

    /**
     * A rental belongs to every month of its period and of its trips (its costs are spread over them).
     */
    public function isRentalLocked(Rental $rental): bool
    {
        $user = $rental->getUser();
        $start = $rental->getStartDate();
        if ($user !== null && $start !== null && $this->isPeriodLocked($user, $start, $rental->getEndDate() ?? $start)) {
            return true;
        }
        if ($rental->getId() === null) {
            return false;
        }

        // a trip can be linked by hand to a rental outside its period
        foreach ($this->tripRepository->findByRental($rental) as $trip) {
            if ($this->isTripLocked($trip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Has a trip of a closed month this vehicle?
     */
    public function isVehicleLocked(Vehicle $vehicle): bool
    {
        foreach ($this->tripRepository->findByVehicle($vehicle) as $trip) {
            if ($this->isTripLocked($trip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is any month from $start to $end closed?
     */
    public function isPeriodLocked(User $user, \DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        for ($month = $start->modify('first day of this month'); $month <= $end; $month = $month->modify('+1 month')) {
            if ($this->isLocked($user, $month)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Receipts of a closed month can be added (handed in later), but not changed or deleted.
     */
    public function isAttachmentLocked(Attachment $attachment): bool
    {
        $trip = $attachment->getTrip();
        $rental = $attachment->getRental();

        return ($trip !== null && $this->isTripLocked($trip)) || ($rental !== null && $this->isRentalLocked($rental));
    }

    /**
     * Closes a month (status CLOSED) or hands it in for approval (status SUBMITTED).
     */
    public function lock(User $user, int $year, int $month, ?User $by, MonthStatus $status = MonthStatus::CLOSED): void
    {
        $lock = $this->repository->findLock($user, $year, $month);
        if ($lock === null) {
            $this->repository->save(new MonthLock($user, $year, $month, $by, $status));
        } elseif (!$lock->isLocked()) {
            $this->repository->save($lock->resubmit($status, $by));
        }
        $this->cache = [];
    }

    public function review(MonthLock $lock, bool $approve, ?User $by, ?string $comment = null): void
    {
        $lock->review($approve ? MonthStatus::APPROVED : MonthStatus::REJECTED, $by, $comment);
        $this->repository->save($lock);
        $this->cache = [];
    }

    /**
     * State of a lock for an undo (MonthLockService::restore()).
     *
     * @return array{status: string, locked_by: ?int, locked_at: string, reviewed_by: ?int, reviewed_at: ?string, comment: ?string}
     */
    public static function snapshot(MonthLock $lock): array
    {
        return [
            'status' => $lock->getStatus()->value,
            'locked_by' => $lock->getLockedBy()?->getId(),
            'locked_at' => $lock->getLockedAt()->format(\DateTimeInterface::ATOM),
            'reviewed_by' => $lock->getReviewedBy()?->getId(),
            'reviewed_at' => $lock->getReviewedAt()?->format(\DateTimeInterface::ATOM),
            'comment' => $lock->getComment(),
        ];
    }

    /**
     * Puts back a snapshot (undo of unlock or review). $lock null = the month has no lock (any more) and gets one.
     *
     * @param array{status: string, locked_by: ?int, locked_at: string, reviewed_by: ?int, reviewed_at: ?string, comment: ?string} $snapshot
     * @param callable(int): ?User $findUser
     */
    public function restore(User $user, int $year, int $month, ?MonthLock $lock, array $snapshot, callable $findUser): MonthLock
    {
        $lockedBy = $snapshot['locked_by'] !== null ? $findUser($snapshot['locked_by']) : null;
        $lock ??= new MonthLock($user, $year, $month, $lockedBy);
        $lock->restore(
            MonthStatus::from($snapshot['status']),
            $lockedBy,
            new \DateTimeImmutable($snapshot['locked_at']),
            $snapshot['reviewed_by'] !== null ? $findUser($snapshot['reviewed_by']) : null,
            $snapshot['reviewed_at'] !== null ? new \DateTimeImmutable($snapshot['reviewed_at']) : null,
            $snapshot['comment'],
        );
        $this->repository->save($lock);
        $this->cache = [];

        return $lock;
    }

    public function unlock(User $user, int $year, int $month): void
    {
        $lock = $this->repository->findLock($user, $year, $month);
        if ($lock !== null) {
            $this->repository->remove($lock);
        }
        $this->cache = [];
    }
}
