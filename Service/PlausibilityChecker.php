<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Entity\Timesheet;
use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\VehicleType;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\TripSuggestionRepository;

/**
 * Consistency checks before the data goes into the tax return.
 */
class PlausibilityChecker
{
    /** Optional integration with the HolidayBundle (same author); only used when installed. */
    private const ABSENCE_ENTITY = 'KimaiPlugin\HolidayBundle\Entity\Absence';

    private const MAX_DATES = 31;
    private const BACK_FROM_LAST_YEAR = '01-14';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly MileageConfiguration $configuration,
        private readonly MonthLockRepository $lockRepository,
        private readonly TripSuggestionRepository $suggestionRepository,
    ) {
    }

    /**
     * @param Trip[] $trips trips of the user in that year
     * @return list<array{level: string, key: string, count: int, dates: list<string>}>
     */
    public function check(User $user, int $year, array $trips): array
    {
        $workdays = $this->timesheetDays($user, $year);
        $absences = $this->absenceDays($user, $year);

        return $this->evaluate($user, $year, $trips, $workdays, $absences);
    }

    /**
     * Pure part of the checks (testable without database).
     *
     * @param Trip[] $trips
     * @param array<string, true> $workdays days with recorded working time
     * @param array<string, true>|null $absences approved absence days, null when the HolidayBundle is not installed
     * @return list<array{level: string, key: string, count: int, dates: list<string>}>
     */
    public function evaluate(User $user, int $year, array $trips, array $workdays, ?array $absences): array
    {
        $findings = [];
        $add = static function (string $level, string $key, array $dates = [], ?int $count = null) use (&$findings): void {
            $dates = array_values(array_unique($dates));
            sort($dates);
            $findings[] = ['level' => $level, 'key' => $key, 'count' => $count ?? \count($dates), 'dates' => \array_slice($dates, 0, self::MAX_DATES)];
        };

        $commuteDays = [];
        $withoutTimesheet = [];
        $onAbsence = [];
        $onWeekend = [];
        $multiple = [];
        $businessWithoutPurpose = [];
        $businessWithoutTimes = [];
        $rentalWithoutCosts = [];
        $deviating = [];
        $commuteKm = $this->configuration->getCommuteKm($user);

        foreach ($trips as $trip) {
            $date = $trip->getDate()?->format('Y-m-d');
            if ($date === null) {
                continue;
            }

            if ($trip->getPurpose() === TripPurpose::COMMUTE) {
                if (isset($commuteDays[$date])) {
                    $multiple[] = $date;
                }
                $commuteDays[$date] = true;
                if (!isset($workdays[$date])) {
                    $withoutTimesheet[] = $date;
                }
                if ($absences !== null && isset($absences[$date])) {
                    $onAbsence[] = $date;
                }
                if ((int) $trip->getDate()?->format('N') >= 6) {
                    $onWeekend[] = $date;
                }
                if ($commuteKm !== null && abs($trip->getDistanceKm() - $commuteKm) >= 1) {
                    $deviating[] = $date;
                }
            }

            if ($trip->getPurpose() === TripPurpose::BUSINESS) {
                if (($trip->getComment() === null || trim($trip->getComment()) === '') && $trip->getProject() === null) {
                    $businessWithoutPurpose[] = $date;
                }
                if ($trip->getDepartureAt() === null || $trip->getArrivalAt() === null) {
                    $businessWithoutTimes[] = $date;
                }
            }

            if ($trip->getVehicle() === VehicleType::RENTAL_CAR && $trip->getRental() === null && $trip->getCosts() === null && $trip->getPurpose() !== TripPurpose::PRIVATE) {
                $rentalWithoutCosts[] = $date;
            }
        }

        if (\count($commuteDays) > \count($workdays) && $workdays !== []) {
            $add('warning', 'mileage.plausibility.more_commutes_than_workdays', [], \count($commuteDays) - \count($workdays));
        }
        if ($withoutTimesheet !== []) {
            $add('warning', 'mileage.plausibility.commute_without_timesheet', $withoutTimesheet);
        }
        if ($onAbsence !== []) {
            $add('danger', 'mileage.plausibility.commute_on_absence', $onAbsence);
        }
        if ($rentalWithoutCosts !== []) {
            $add('warning', 'mileage.plausibility.rental_without_costs', $rentalWithoutCosts);
        }
        if ($businessWithoutPurpose !== []) {
            $add('warning', 'mileage.plausibility.business_without_purpose', $businessWithoutPurpose);
        }
        if ($onWeekend !== []) {
            $add('info', 'mileage.plausibility.commute_on_weekend', $onWeekend);
        }
        if ($multiple !== []) {
            $add('info', 'mileage.plausibility.multiple_commutes', $multiple);
        }
        if ($deviating !== []) {
            $add('info', 'mileage.plausibility.commute_distance_deviates', $deviating);
        }
        if ($businessWithoutTimes !== []) {
            $add('info', 'mileage.plausibility.business_without_times', $businessWithoutTimes);
        }
        if ($absences === null) {
            $add('info', 'mileage.plausibility.no_absence_data', [], 0);
        }

        return [...$findings, ...self::missingWaysHome($trips), ...self::rentalsOverNewYear($trips)];
    }

    /**
     * The costs are shared by km if there are trips in both years, also one outside the rental period. For the tax they belong to the year of the payment (§ 11 Abs. 2
     * Satz 1 EStG), which nobody enters here.
     *
     * @param Trip[] $trips
     * @return list<array{level: string, key: string, count: int, dates: list<string>}>
     */
    private static function rentalsOverNewYear(array $trips): array
    {
        $starts = [];
        foreach ($trips as $trip) {
            $rental = $trip->getRental();
            $years = [$rental?->getStartDate()?->format('Y'), $rental?->getEndDate()?->format('Y'), $trip->getDate()?->format('Y')];
            if ($trip->getPurpose() === TripPurpose::BUSINESS && $rental !== null && \count(array_unique($years)) > 1) {
                $starts[spl_object_id($rental)] = (string) $rental->getStartDate()?->format('Y-m-d');
            }
        }
        sort($starts);

        return $starts === [] ? [] : [['level' => 'info', 'key' => 'mileage.plausibility.rental_over_new_year', 'count' => \count($starts), 'dates' => $starts]];
    }

    /**
     * A way back from the family counts nothing, the way home before it has the allowance. Each way back needs one,
     * e.g. home, back, back: the second way home is missing.
     *
     * @param Trip[] $trips
     * @return list<array{level: string, key: string, count: int, dates: list<string>}>
     */
    private static function missingWaysHome(array $trips): array
    {
        $home = $back = [];
        foreach ($trips as $trip) {
            $date = (string) $trip->getDate()?->format('Y-m-d');
            if ($trip->getPurpose() === TripPurpose::FAMILY) {
                $home[] = $date;
            } elseif ($trip->getPurpose() === TripPurpose::FAMILY_BACK) {
                $back[] = $date;
            }
        }
        sort($home);
        sort($back);

        $missing = [];
        foreach ($back as $index => $date) {
            if ($home !== [] && $home[0] <= $date) {
                array_shift($home);
                continue;
            }
            // the first one in January: the way home was before the turn of the year
            if ($index > 0 || substr($date, 5) > self::BACK_FROM_LAST_YEAR) {
                $missing[] = $date;
            }
        }

        return $missing === [] ? [] : [['level' => 'warning', 'key' => 'mileage.plausibility.family_home_missing', 'count' => \count($missing), 'dates' => \array_slice($missing, 0, self::MAX_DATES)]];
    }

    /**
     * Additional findings that need the database (suggestions, month closing).
     *
     * @param Trip[] $trips
     * @return list<array{level: string, key: string, count: int, dates: list<string>}>
     */
    public function checkBookkeeping(User $user, int $year, array $trips): array
    {
        $findings = [];

        $open = 0;
        foreach ($this->suggestionRepository->findOpen($user) as $suggestion) {
            if ((int) $suggestion->getDate()->format('Y') === $year) {
                $open++;
            }
        }
        if ($open > 0) {
            $findings[] = ['level' => 'warning', 'key' => 'mileage.plausibility.open_suggestions', 'count' => $open, 'dates' => []];
        }

        $months = [];
        foreach ($trips as $trip) {
            $months[(int) $trip->getDate()?->format('n')] = true;
        }
        $locks = $this->lockRepository->findByUserAndYear($user, $year);
        $now = new \DateTimeImmutable();
        $unlocked = [];
        foreach (array_keys($months) as $month) {
            $end = (new \DateTimeImmutable(\sprintf('%d-%02d-01', $year, $month)))->modify('last day of this month');
            if (!(isset($locks[$month]) && $locks[$month]->isLocked()) && $end < $now) {
                $unlocked[] = \sprintf('%d-%02d', $year, $month);
            }
        }
        if ($unlocked !== []) {
            sort($unlocked);
            $findings[] = ['level' => 'info', 'key' => 'mileage.plausibility.months_not_closed', 'count' => \count($unlocked), 'dates' => $unlocked];
        }

        return $findings;
    }

    /**
     * @return array<string, true>
     */
    private function timesheetDays(User $user, int $year): array
    {
        $timezone = $user->getDateTimezone();
        $from = new \DateTimeImmutable(\sprintf('%d-01-01 00:00:00', $year), $timezone);
        $to = $from->modify('+1 year');

        $rows = $this->entityManager->createQueryBuilder()
            ->select('t.begin')
            ->from(Timesheet::class, 't')
            ->andWhere('t.user = :user')
            ->andWhere('t.begin >= :from')
            ->andWhere('t.begin < :to')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getArrayResult();

        $days = [];
        foreach ($rows as $row) {
            if ($row['begin'] instanceof \DateTimeInterface) {
                $days[\DateTimeImmutable::createFromInterface($row['begin'])->setTimezone($timezone)->format('Y-m-d')] = true;
            }
        }

        return $days;
    }

    /**
     * Approved absences from the HolidayBundle, if installed.
     *
     * @return array<string, true>|null
     */
    private function absenceDays(User $user, int $year): ?array
    {
        if (!class_exists(self::ABSENCE_ENTITY)) {
            return null;
        }
        $metadata = null;
        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $candidate) {
            if ($candidate->getName() === self::ABSENCE_ENTITY) {
                $metadata = $candidate;
                break;
            }
        }
        if ($metadata === null) {
            return null;
        }

        $absences = $this->entityManager->createQueryBuilder()
            ->select('a.startDate', 'a.endDate')
            ->from($metadata->getName(), 'a')
            ->andWhere('a.user = :user')
            ->andWhere('a.status = :status')
            // on a half day off the commute is still plausible
            ->andWhere('a.halfDay = false')
            ->andWhere('a.startDate <= :end')
            ->andWhere('a.endDate >= :start')
            ->setParameter('user', $user)
            ->setParameter('status', 'approved')
            ->setParameter('start', new \DateTimeImmutable(\sprintf('%d-01-01', $year)), Types::DATE_IMMUTABLE)
            ->setParameter('end', new \DateTimeImmutable(\sprintf('%d-12-31', $year)), Types::DATE_IMMUTABLE)
            ->getQuery()
            ->getArrayResult();

        $days = [];
        foreach ($absences as $absence) {
            for ($day = \DateTimeImmutable::createFromInterface($absence['startDate']); $day <= $absence['endDate']; $day = $day->modify('+1 day')) {
                $days[$day->format('Y-m-d')] = true;
            }
        }

        return $days;
    }
}
