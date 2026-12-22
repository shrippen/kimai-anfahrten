<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Enum\MealRules;
use KimaiPlugin\MileageBundle\Enum\OvernightCheck;
use KimaiPlugin\MileageBundle\Enum\PrivateUseMethod;
use KimaiPlugin\MileageBundle\Enum\ProvidedMeal;
use KimaiPlugin\MileageBundle\Enum\TaxProfile;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\VehicleType;

/**
 * Yearly summary for the German tax return.
 *
 * - employee: Werbungskosten (Anlage N)
 * - self-employed: Betriebsausgaben (Anlage EÜR); vehicles in the business assets are
 *   deducted with their actual costs in the bookkeeping, so the report shows their
 *   private use (1 % rule or logbook share) and the non-deductible commute part instead.
 *
 * This is a calculation aid, not tax advice.
 */
class TaxCalculator
{
    /** The last year that reports of version 0.11.0 and older can be about, see corrections(). */
    private const LAST_CORRECTED_YEAR = 2026;

    public function __construct(
        private readonly TaxRateSchedule $rateSchedule,
        private readonly RentalCostAllocator $rentalCostAllocator,
        private readonly MealAllowanceCalculator $mealCalculator,
        private readonly FamilyTripCalculator $familyCalculator,
    ) {
    }

    /**
     * @param Trip[] $trips trips of one user in one year, or in $month of it
     * @param (callable(Trip, \DateTimeImmutable, \DateTimeImmutable): OvernightCheck)|null $confirmOvernight see MealAllowanceCalculator
     * @param array<string, list<ProvidedMeal>> $providedMeals keyed by day ("YYYY-MM-DD")
     * @param Place[] $places all places of the user, for the home and the workplace
     * @param Trip[] $rentalTrips all trips of the rentals of $trips, see {@see RentalCostAllocator::allocateAll()}
     * @return array<string, mixed>
     */
    public function summarize(array $trips, int $year, TaxProfile $profile = TaxProfile::SELF_EMPLOYED, ?\DateTimeZone $timezone = null, ?callable $confirmOvernight = null, array $providedMeals = [], array $places = [], array $rentalTrips = [], ?int $month = null): array
    {
        $rates = $this->rateSchedule->forYear($year);
        $allocation = $this->rentalCostAllocator->allocateAll($trips, $rentalTrips);

        $privateUse = $this->privateUse($trips, $rates, $profile, $month);
        $commute = $this->summarizeCommute($trips, $rates, $privateUse);
        $family = $this->familyCalculator->summarize($trips, $rates, $profile);
        $business = [];
        $private = ['trips' => 0, 'km' => 0.0];

        foreach ($trips as $trip) {
            if ($trip->getPurpose() === TripPurpose::PRIVATE) {
                $private['trips']++;
                $private['km'] += $trip->getTotalDistanceKm();
                continue;
            }
            if ($trip->getPurpose() !== TripPurpose::BUSINESS) {
                continue;
            }

            $vehicle = $trip->getVehicle();
            $businessAsset = $profile === TaxProfile::SELF_EMPLOYED && $trip->getAssignedVehicle()?->isBusinessAsset() === true;
            $key = $vehicle->value . ($businessAsset ? '_asset' : '');
            $business[$key] ??= [
                'vehicle' => $vehicle,
                'business_asset' => $businessAsset,
                'trips' => 0,
                'km' => 0.0,
                'rate' => $businessAsset ? null : $this->businessRate($vehicle, $rates),
                'km_amount' => 0.0,
                'costs' => 0.0,
                'amount' => 0.0,
            ];

            $business[$key]['trips']++;
            $business[$key]['km'] += $trip->getTotalDistanceKm();
            $business[$key]['costs'] += (float) $trip->getCosts() + ($allocation[spl_object_id($trip)] ?? 0.0);
        }

        $businessTotal = 0.0;
        foreach ($business as $key => $row) {
            if ($row['business_asset'] || ($row['vehicle']->isEmployerProvided() && $profile === TaxProfile::EMPLOYEE)) {
                // costs are borne by the business (bookkeeping) or the employer
                $amount = 0.0;
            } elseif ($row['rate'] !== null) {
                $business[$key]['km_amount'] = round($row['km'] * $row['rate'], 2);
                // Parking/tolls on top of the per-km rate are deductible as well.
                $amount = $business[$key]['km_amount'] + $row['costs'];
            } else {
                $amount = $row['costs'];
            }
            $business[$key]['costs'] = round($row['costs'], 2);
            $business[$key]['amount'] = round($amount, 2);
            $businessTotal += $business[$key]['amount'];
        }
        ksort($business);

        $confirmOvernight = self::askOnce($confirmOvernight);
        $calculateMeals = fn (MealRules $rules) => $this->mealCalculator->calculate($trips, $rates, $timezone ?? new \DateTimeZone(date_default_timezone_get()), $confirmOvernight, self::employerMeals($providedMeals, $profile), $rules, $places);
        $meals = $calculateMeals(MealRules::CURRENT);

        return [
            'profile' => $profile,
            'year' => $year,
            'rates' => $rates,
            'commute' => $commute,
            'family' => $family,
            'business' => $business,
            'business_total' => round($businessTotal, 2),
            'meals' => $meals,
            'private' => $private,
            'private_use' => $privateUse,
            'total_km' => round(array_sum(array_map(static fn (Trip $trip) => $trip->getTotalDistanceKm(), $trips)), 1),
            'total' => round($commute['amount'] + $family['amount'] + $businessTotal + $meals['amount'], 2),
        ] + self::corrections($year, $commute, $this->rentalCorrection($trips, $allocation, $profile), $calculateMeals);
    }

    /**
     * The law cuts the allowance for meals from the employer. No official source was found for a cut without one, so
     * the self-employed get none.
     *
     * @param array<string, list<ProvidedMeal>> $providedMeals
     * @return array<string, list<ProvidedMeal>>
     */
    private static function employerMeals(array $providedMeals, TaxProfile $profile): array
    {
        return $profile === TaxProfile::EMPLOYEE ? $providedMeals : [];
    }

    public function businessRate(VehicleType $vehicle, TaxRates $rates): ?float
    {
        return match ($vehicle) {
            VehicleType::OWN_CAR => $rates->businessCarRate,
            VehicleType::MOTORCYCLE => $rates->businessMotorcycleRate,
            default => null,
        };
    }

    /**
     * What the report got differently until version 0.11.0, so that nobody has to compare old printouts: the allowance
     * for flights and the second one with the 1 % rule, costs of rentals over the turn of the year, nights at home taken for journeys, and (meals_low, negative)
     * journeys it did not count because it did not know the home.
     *
     * One night Dawarich gives no answer for can change every later day (three-month rule), so the meals are not
     * compared then.
     *
     * @param array<string, mixed> $commute see {@see summarizeCommute()}
     * @param float $rental see {@see rentalCorrection()}
     * @param callable(MealRules): array<string, mixed> $calculateMeals
     * @return array{corrections: array<string, float>, corrections_open: bool} how much higher it was, without what is
     *     the same; open = the meals could not be compared
     */
    private static function corrections(int $year, array $commute, float $rental, callable $calculateMeals): array
    {
        if ($year > self::LAST_CORRECTED_YEAR) {
            return ['corrections' => [], 'corrections_open' => false];
        }

        $old = $calculateMeals(MealRules::UNTIL_0_11);
        $new = $calculateMeals(MealRules::CURRENT);
        $open = \in_array('unavailable', array_column([...$old['review'], ...$new['review']], 'reason'), true);
        $amounts = ['flight' => $commute['flight'], 'one_percent' => $commute['one_percent'], 'rental' => $rental] + ($open ? [] : self::mealDifferences($old['days'], $new['days']));

        return ['corrections' => array_filter($amounts, static fn (float $amount) => $amount !== 0.0), 'corrections_open' => $open];
    }

    /**
     * Until version 0.11.0 each year had the full costs of a rental over the turn of the year.
     *
     * @param Trip[] $trips
     * @param array<int, float> $allocation today's shares
     */
    private function rentalCorrection(array $trips, array $allocation, TaxProfile $profile): float
    {
        $before = $this->rentalCostAllocator->allocateAll($trips);
        $difference = 0.0;
        foreach ($trips as $trip) {
            $id = spl_object_id($trip);
            $inBookkeeping = $profile === TaxProfile::SELF_EMPLOYED && $trip->getAssignedVehicle()?->isBusinessAsset() === true;
            if (isset($before[$id]) && $trip->getPurpose() === TripPurpose::BUSINESS && !$inBookkeeping) {
                $difference += $before[$id] - $allocation[$id];
            }
        }

        return round($difference, 2);
    }

    /**
     * By day: one that was too high must not hide one that was too low.
     *
     * @param list<array<string, mixed>> $old
     * @param list<array<string, mixed>> $new
     * @return array{meals: float, meals_low: float}
     */
    private static function mealDifferences(array $old, array $new): array
    {
        $before = array_column($old, 'amount', 'date');
        $now = array_column($new, 'amount', 'date');
        $high = $low = 0.0;
        foreach (array_keys($before + $now) as $day) {
            $difference = ($before[$day] ?? 0.0) - ($now[$day] ?? 0.0);
            $high += max(0.0, $difference);
            $low += min(0.0, $difference);
        }

        return ['meals' => round($high, 2), 'meals_low' => round($low, 2)];
    }

    /**
     * The meals are calculated more than once, but each night is one request to Dawarich.
     *
     * @param (callable(Trip, \DateTimeImmutable, \DateTimeImmutable): OvernightCheck)|null $confirm
     * @return (callable(Trip, \DateTimeImmutable, \DateTimeImmutable): OvernightCheck)|null
     */
    private static function askOnce(?callable $confirm): ?callable
    {
        if ($confirm === null) {
            return null;
        }
        $answers = [];

        return static function (Trip $leg, \DateTimeImmutable $arrival, \DateTimeImmutable $departure) use ($confirm, &$answers): OvernightCheck {
            $key = spl_object_id($leg) . '-' . $arrival->getTimestamp() . '-' . $departure->getTimestamp();

            return $answers[$key] ??= $confirm($leg, $arrival, $departure);
        };
    }

    /**
     * The commute with what must not count: flights (§ 9 Abs. 1 Satz 3 Nr. 4 Satz 3 EStG), and the allowance that the
     * 1 % rule took off the non-deductible part already (§ 4 Abs. 5 Satz 1 Nr. 6 Satz 3 EStG, see privateUse()).
     *
     * @param Trip[] $trips
     * @param list<array<string, mixed>> $privateUse
     * @return array<string, mixed> of {@see commuteAllowance()} and other = trips that may be flights, flight and
     *     one_percent = allowance left out for these two reasons
     */
    private function summarizeCommute(array $trips, TaxRates $rates, array $privateUse): array
    {
        $all = array_filter($trips, static fn (Trip $trip) => $trip->getPurpose() === TripPurpose::COMMUTE);
        $ground = array_filter($all, static fn (Trip $trip) => !$trip->mayBeFlight());
        $driven = $this->commuteAllowance($ground, $rates);
        $amount = round(max(0.0, $driven['amount'] - array_sum(array_column($privateUse, 'commute_netted'))), 2);

        return [
            'amount' => $amount,
            'other' => \count($all) - \count($ground),
            'flight' => round($this->commuteAllowance($all, $rates)['amount'] - $driven['amount'], 2),
            'one_percent' => round($driven['amount'] - $amount, 2),
        ] + $driven;
    }

    private static function usesOnePercent(?Vehicle $vehicle): bool
    {
        return $vehicle !== null && $vehicle->isBusinessAsset() && $vehicle->getPrivateUse() === PrivateUseMethod::ONE_PERCENT && $vehicle->getListPrice() !== null;
    }

    /**
     * Entfernungspauschale: once per workday on the one-way distance, regardless of the vehicle.
     * Several commute entries on the same day count once (the longest one).
     *
     * @param Trip[] $trips
     * @return array<string, mixed>
     */
    private function commuteAllowance(array $trips, TaxRates $rates): array
    {
        /** @var array<string, Trip> $perDay */
        $perDay = [];
        $publicTransportCosts = 0.0;
        foreach ($trips as $trip) {
            $day = $trip->getDate()?->format('Y-m-d');
            if ($day === null) {
                continue;
            }
            if (!isset($perDay[$day]) || $trip->getDistanceKm() > $perDay[$day]->getDistanceKm()) {
                $perDay[$day] = $trip;
            }
            if ($trip->getVehicle() === VehicleType::PUBLIC_TRANSPORT) {
                $publicTransportCosts += (float) $trip->getCosts();
            }
        }

        $km = 0.0;
        $amountCar = 0.0;
        $amountOther = 0.0;
        foreach ($perDay as $trip) {
            $km += floor($trip->getDistanceKm());
            $amount = $rates->commuteAmount($trip->getDistanceKm());
            if ($trip->getVehicle()->isCarForCommuteCap()) {
                $amountCar += $amount;
            } else {
                $amountOther += $amount;
            }
        }

        $amountOtherCapped = min($amountOther, $rates->commuteCap);
        // Higher actual public transport costs may be deducted instead (§ 9 Abs. 2 Satz 2 EStG).
        $amountOtherCapped = max($amountOtherCapped, $publicTransportCosts);

        return [
            'days' => \count($perDay),
            'km' => $km,
            'rate' => $rates->commuteRate,
            'rate_from21' => $rates->commuteRateFrom21,
            'amount_car' => round($amountCar, 2),
            'amount_other' => round($amountOther, 2),
            'amount_other_capped' => round($amountOtherCapped, 2),
            'public_transport_costs' => round($publicTransportCosts, 2),
            'cap' => $rates->commuteCap,
            'capped' => $amountOther > $rates->commuteCap,
            'amount' => round($amountCar + $amountOtherCapped, 2),
        ];
    }

    /**
     * Private use of vehicles in the business assets (self-employed).
     *
     * @param Trip[] $trips
     * @return list<array<string, mixed>>
     */
    private function privateUse(array $trips, TaxRates $rates, TaxProfile $profile, ?int $month): array
    {
        if ($profile !== TaxProfile::SELF_EMPLOYED) {
            return [];
        }

        /** @var array<int, array{vehicle: Vehicle, trips: Trip[]}> $vehicles */
        $vehicles = [];
        foreach ($trips as $trip) {
            $vehicle = $trip->getAssignedVehicle();
            if ($vehicle !== null && $vehicle->isBusinessAsset() && $vehicle->getPrivateUse() !== PrivateUseMethod::NONE) {
                $vehicles[spl_object_id($vehicle)] ??= ['vehicle' => $vehicle, 'trips' => []];
                $vehicles[spl_object_id($vehicle)]['trips'][] = $trip;
            }
        }

        $familyTrips = $this->familyCalculator->counted($trips, $rates, TaxProfile::SELF_EMPLOYED);
        $result = [];
        foreach ($vehicles as ['vehicle' => $vehicle, 'trips' => $vehicleTrips]) {
            $km = ['business' => 0.0, 'commute' => 0.0, 'family' => 0.0, 'private' => 0.0];
            $commuteDays = [];
            foreach ($vehicleTrips as $trip) {
                $km[$trip->getPurpose()->kmKey()] += $trip->getTotalDistanceKm();
                if ($trip->getPurpose() === TripPurpose::COMMUTE && ($day = $trip->getDate()?->format('Y-m-d')) !== null) {
                    $commuteDays[$day] = max($commuteDays[$day] ?? 0.0, $trip->getDistanceKm());
                }
            }
            $total = array_sum($km);
            $months = self::monthsInUse($vehicle, $rates->year, $month);
            $row = [
                'vehicle' => $vehicle,
                'method' => $vehicle->getPrivateUse(),
                'months' => $months,
                'km' => $km,
                'private_share' => $total > 0 ? round(100 * $km['private'] / $total, 2) : 0.0,
                'one_percent' => null,
                'commute_addition' => null,
                'commute_netted' => 0.0,
                'family_addition' => null,
            ];

            if (self::usesOnePercent($vehicle)) {
                // list price rounded down to full hundred euros (R 8.1 Abs. 9 Nr. 1 LStR)
                $base = floor($vehicle->getListPrice() * $vehicle->getListPriceFactor() / 100) * 100;
                $row['one_percent'] = round($base * 0.01 * $months, 2);
                $row['family_addition'] = $this->familyCalculator->nonDeductible($vehicleTrips, $familyTrips, $base, $rates);

                if ($commuteDays !== []) {
                    // § 4 Abs. 5 Satz 1 Nr. 6 Satz 3 EStG: 0.03 % × list price × distance × months,
                    // minus the Entfernungspauschale, is not deductible.
                    $distance = floor(max($commuteDays));
                    $pauschale = array_sum(array_map(static fn (float $d) => $rates->commuteAmount($d), $commuteDays));
                    $flatRate = $base * 0.0003 * $distance * $months;
                    $row['commute_addition'] = round(max(0.0, $flatRate - $pauschale), 2);
                    // so much of the allowance is deducted by that
                    $row['commute_netted'] = round(min($flatRate, $pauschale), 2);
                }
            }

            $result[] = $row;
        }

        return $result;
    }

    public static function monthsInUse(Vehicle $vehicle, int $year, ?int $month = null): int
    {
        $from = max(new \DateTimeImmutable(\sprintf('%d-%02d-01', $year, $month ?? 1)), $vehicle->getValidFrom() ?? new \DateTimeImmutable('1970-01-01'));
        $to = min(new \DateTimeImmutable(\sprintf('last day of %d-%02d', $year, $month ?? 12)), $vehicle->getValidTo() ?? new \DateTimeImmutable('9999-12-31'));
        if ($to < $from) {
            return 0;
        }

        // every started calendar month counts
        return ((int) $to->format('Y') - (int) $from->format('Y')) * 12 + (int) $to->format('n') - (int) $from->format('n') + 1;
    }
}
