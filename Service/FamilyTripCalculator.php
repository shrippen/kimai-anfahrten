<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Enum\TaxProfile;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;

/**
 * Familienheimfahrten with a second household (doppelte Haushaltsführung): one a week, with the Entfernungspauschale
 * on the one-way distance and without the annual cap of the commute (§ 9 Abs. 1 Satz 3 Nr. 5 Satz 5 to 7 EStG; for
 * the self-employed by § 4 Abs. 5 Satz 1 Nr. 6 Satz 2 EStG). The allowance covers the way there and back, whether
 * they are one entry or two.
 *
 * Higher costs of public transport (§ 9 Abs. 2 Satz 2 EStG) are not counted: the law compares them with all
 * Entfernungspauschalen of the year together.
 */
class FamilyTripCalculator
{
    /** The rate is only proven from here on: read in § 9 EStG as applied from 2026 (§ 52 Abs. 1 EStG), on 2026-12-22. */
    public const FIRST_YEAR = 2026;

    /**
     * @param Trip[] $trips all trips of one user in one year
     * @return array{trips: int, weeks: int, km: float, amount: float, extra: list<string>, back: int, provided: int, business_asset: int, proven: bool}
     *     weeks = trips that count, km = their distance, extra = days of further trips in the same week,
     *     back = ways back that belong to a way home, provided = trips with the employer's car,
     *     business_asset = counted trips with a car of the business: their allowance is not in amount
     */
    public function summarize(array $trips, TaxRates $rates, TaxProfile $profile): array
    {
        $family = self::familyTrips($trips);
        $visits = $this->visits($trips);
        $own = array_filter($visits, static fn (Trip $trip) => !self::isProvided($trip, $profile));
        $counted = $this->counted($trips, $rates, $profile);

        $km = 0.0;
        $amount = 0.0;
        $assets = 0;
        foreach ($counted as $trip) {
            $km += floor($trip->getDistanceKm());
            if ($profile === TaxProfile::SELF_EMPLOYED && $trip->getAssignedVehicle()?->isBusinessAsset() === true) {
                $assets++; // all costs of the car are in the bookkeeping, see nonDeductible()
                continue;
            }
            $amount += $rates->commuteAmount($trip->getDistanceKm());
        }

        $proven = $rates->year >= self::FIRST_YEAR;
        $extra = $proven ? array_filter($own, static fn (Trip $trip) => !\in_array($trip, $counted, true)) : [];

        return [
            'trips' => \count($family),
            'weeks' => \count($counted),
            'km' => $km,
            'amount' => round($amount, 2),
            'extra' => array_values(array_map(static fn (Trip $trip) => (string) $trip->getDate()?->format('Y-m-d'), $extra)),
            'back' => \count($family) - \count($visits),
            'provided' => \count($visits) - \count($own),
            'business_asset' => $assets,
            'proven' => $proven,
        ];
    }

    /**
     * § 4 Abs. 5 Satz 1 Nr. 6 Satz 3 EStG, car of the business with the 1-% rule: 0.002 % × list price × distance of
     * every Familienheimfahrt is not deductible, as far as it exceeds the Entfernungspauschale of those that count.
     *
     * @param Trip[] $trips all trips of the user in the year, also with other vehicles
     */
    public function nonDeductible(array $trips, Vehicle $vehicle, float $listPrice, TaxRates $rates): ?float
    {
        if ($rates->year < self::FIRST_YEAR) {
            return null;
        }

        $counted = $this->counted($trips, $rates, TaxProfile::SELF_EMPLOYED);
        $amount = null;
        foreach ($this->visits($trips) as $trip) {
            if ($trip->getAssignedVehicle() !== $vehicle) {
                continue;
            }
            $amount += $listPrice * 0.00002 * floor($trip->getDistanceKm());
            $amount -= \in_array($trip, $counted, true) ? $rates->commuteAmount($trip->getDistanceKm()) : 0.0;
        }

        return $amount === null ? null : round(max(0.0, $amount), 2);
    }

    /**
     * The trips that count: the longest of each calendar week, e.g. 2026-W10. A week over New Year counts in both
     * years, because each year is calculated from its own trips.
     *
     * @param Trip[] $trips
     * @return list<Trip>
     */
    private function counted(array $trips, TaxRates $rates, TaxProfile $profile): array
    {
        if ($rates->year < self::FIRST_YEAR) {
            return [];
        }

        $weeks = [];
        foreach ($this->visits($trips) as $trip) {
            $week = $trip->getDate()?->format('o-\WW');
            if ($week === null || self::isProvided($trip, $profile)) {
                continue;
            }
            if (!isset($weeks[$week]) || $trip->getDistanceKm() > $weeks[$week]->getDistanceKm()) {
                $weeks[$week] = $trip;
            }
        }

        return array_values($weeks);
    }

    /**
     * One trip per visit to the family. A way back right after a way home belongs to it, on whatever day; without the
     * way home (not detected) it stands for the visit itself.
     *
     *     Fri flat → family   counts
     *     Mon family → flat   belongs to it
     *     Sun family → flat   counts: nobody recorded the way home
     *
     * @param Trip[] $trips
     * @return list<Trip>
     */
    private function visits(array $trips): array
    {
        $family = self::familyTrips($trips);
        $home = self::familyHome($family);
        $starts = array_filter(array_map(static fn (Trip $trip) => $trip->getDestination() === $home ? (string) $trip->getStartLocation() : '', $family));

        $visits = [];
        $isAtHome = false;
        foreach ($family as $trip) {
            $isWayHome = $home === null || $trip->getDestination() === $home;
            $isWayBack = !$isWayHome && ($trip->getStartLocation() === $home || \in_array($trip->getDestination(), $starts, true));
            if (!$isWayBack || !$isAtHome) {
                $visits[] = $trip;
            }
            $isAtHome = $isWayHome;
        }

        return $visits;
    }

    /**
     * Which destination is the family's home: of the two most frequent ones the one with the shorter stays, because the
     * rest of the week belongs to the work, e.g. 2 or 3 days against 4 or 5. Null without destinations.
     *
     * @param list<Trip> $family in the order of time
     */
    private static function familyHome(array $family): ?string
    {
        $stays = [];
        foreach ($family as $i => $trip) {
            $name = (string) $trip->getDestination();
            if ($name === '' || $trip->getDate() === null) {
                continue;
            }
            $stays[$name] ??= [];
            $next = isset($family[$i + 1]) ? $family[$i + 1]->getDate() : null;
            // the last stay has no known end
            $stays[$name][] = $next === null ? \PHP_INT_MAX : (int) $trip->getDate()->diff($next)->days;
        }

        uasort($stays, static fn (array $a, array $b) => \count($b) <=> \count($a));
        $median = [];
        foreach (\array_slice($stays, 0, 2, true) as $name => $days) {
            sort($days);
            $median[$name] = $days[intdiv(\count($days) - 1, 2)];
        }
        asort($median);
        $home = array_key_first($median);

        return $home === null ? null : (string) $home;
    }

    /**
     * @param Trip[] $trips
     * @return list<Trip> in the order of time
     */
    private static function familyTrips(array $trips): array
    {
        $family = array_filter($trips, static fn (Trip $trip) => $trip->getPurpose() === TripPurpose::FAMILY);
        usort($family, static fn (Trip $a, Trip $b) => [$a->getDate(), $a->getDepartureAt()] <=> [$b->getDate(), $b->getDepartureAt()]);

        return $family;
    }

    /**
     * Nothing to deduct with a car from the employer: § 9 Abs. 1 Satz 3 Nr. 5 Satz 8 EStG.
     */
    private static function isProvided(Trip $trip, TaxProfile $profile): bool
    {
        return $profile === TaxProfile::EMPLOYEE && $trip->getVehicle()->isEmployerProvided();
    }
}
