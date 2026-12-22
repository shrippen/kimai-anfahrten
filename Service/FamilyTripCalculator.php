<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\TaxProfile;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\VehicleType;

/**
 * Familienheimfahrten with a second household (doppelte Haushaltsführung): one a week, with the Entfernungspauschale
 * on the one-way distance and without the annual cap of the commute (§ 9 Abs. 1 Satz 3 Nr. 5 Satz 5 to 7 EStG; for
 * the self-employed by § 4 Abs. 5 Satz 1 Nr. 6 Satz 2 EStG). The allowance of the way home covers the way back, which
 * is part of the entry (there and back) or an entry of its own, {@see TripPurpose::FAMILY_BACK}, that counts nothing.
 *
 * No allowance for flights (Nr. 4 Satz 3, applied by Nr. 5 Satz 7). A flight is a trip with {@see VehicleType::OTHER}
 * and none of the user's vehicles. It can be something else too, so these are left out and the report says so.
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
     * @return array{trips: int, weeks: int, km: float, amount: float, extra: list<string>, provided: int, other: int, business_asset: int, proven: bool}
     *     weeks = trips that count, km = their distance, extra = days of further trips in the same week,
     *     provided = trips with the employer's car, other = trips with "other" and no vehicle of the user, e.g. flights, business_asset = counted trips with a car of the business: their
     *     allowance is not in amount
     */
    public function summarize(array $trips, TaxRates $rates, TaxProfile $profile): array
    {
        $family = array_filter($trips, static fn (Trip $trip) => $trip->getPurpose() === TripPurpose::FAMILY);
        $other = array_filter($family, self::mayBeFlight(...));
        $own = array_filter($family, static fn (Trip $trip) => !self::mayBeFlight($trip) && !self::isProvided($trip, $profile));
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
        $extra = $proven ? array_udiff($own, $counted, static fn (Trip $a, Trip $b) => spl_object_id($a) <=> spl_object_id($b)) : [];

        return [
            'trips' => \count($family),
            'weeks' => \count($counted),
            'km' => $km,
            'amount' => round($amount, 2),
            'extra' => array_values(array_map(static fn (Trip $trip) => (string) $trip->getDate()?->format('Y-m-d'), $extra)),
            'provided' => \count($family) - \count($own) - \count($other),
            'other' => \count($other),
            'business_asset' => $assets,
            'proven' => $proven,
        ];
    }

    /**
     * The trips that count: the longest of each calendar week, e.g. 2026-W10. A week over New Year counts in both
     * years, because each year is calculated from its own trips.
     *
     * @param Trip[] $trips
     * @return list<Trip>
     */
    public function counted(array $trips, TaxRates $rates, TaxProfile $profile): array
    {
        if ($rates->year < self::FIRST_YEAR) {
            return [];
        }

        $weeks = [];
        foreach ($trips as $trip) {
            $week = $trip->getDate()?->format('o-\WW');
            if ($week === null || $trip->getPurpose() !== TripPurpose::FAMILY || self::mayBeFlight($trip) || self::isProvided($trip, $profile)) {
                continue;
            }
            if (!isset($weeks[$week]) || $trip->getDistanceKm() > $weeks[$week]->getDistanceKm()) {
                $weeks[$week] = $trip;
            }
        }

        return array_values($weeks);
    }

    /**
     * § 4 Abs. 5 Satz 1 Nr. 6 Satz 3 EStG, car of the business with the 1-% rule: 0.002 % × list price × distance of
     * every Familienheimfahrt is not deductible, as far as it exceeds the Entfernungspauschale of those that count.
     *
     * @param Trip[] $trips trips of the vehicle
     * @param Trip[] $counted see {@see counted()}, of all vehicles
     */
    public function nonDeductible(array $trips, array $counted, float $listPrice, TaxRates $rates): ?float
    {
        $amount = null;
        foreach ($trips as $trip) {
            if ($trip->getPurpose() !== TripPurpose::FAMILY || $rates->year < self::FIRST_YEAR) {
                continue;
            }
            $amount += $listPrice * 0.00002 * floor($trip->getDistanceKm());
            $amount -= \in_array($trip, $counted, true) ? $rates->commuteAmount($trip->getDistanceKm()) : 0.0;
        }

        return $amount === null ? null : round(max(0.0, $amount), 2);
    }

    private static function mayBeFlight(Trip $trip): bool
    {
        return $trip->getVehicle() === VehicleType::OTHER && $trip->getAssignedVehicle() === null;
    }

    /**
     * Nothing to deduct with a car from the employer: § 9 Abs. 1 Satz 3 Nr. 5 Satz 8 EStG.
     */
    private static function isProvided(Trip $trip, TaxProfile $profile): bool
    {
        return $profile === TaxProfile::EMPLOYEE && $trip->getVehicle()->isEmployerProvided();
    }
}
