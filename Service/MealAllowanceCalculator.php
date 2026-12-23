<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\MealRules;
use KimaiPlugin\MileageBundle\Enum\OvernightCheck;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
use KimaiPlugin\MileageBundle\Enum\ProvidedMeal;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;

/**
 * Verpflegungsmehraufwand (§ 9 Abs. 4a EStG, for self-employed via § 4 Abs. 5 Nr. 5 EStG).
 *
 * Only the departure and arrival times of the trips count (never the Dawarich measuring window, which is
 * not stored); business trips without both times get no allowance and are reported as `missing_times`.
 *
 * - one-day absence of more than 8 hours: partial rate (several absences on one day add up)
 * - legs that continue where the previous one ended form one journey (e.g. the detected way there and back).
 *   "Where it ended" is the place of the detected trips (the same place, or coordinates within the place radius);
 *   trips entered by hand compare the names
 * - multi-day journey: partial rate on the days of departure and return, full rate in between. A journey stays
 *   open over night when the last leg of a day ends away from home and the regular workplace (places of type
 *   home/work/assembly, or the home/work address of the profile) and a later leg starts at that same place; the
 *   "overnight" checkbox of a trip forces it. Unclear cases are not counted but listed for review (`review`):
 *   home unknown, a gap of more than {@see MileageConfiguration::getJourneyMaxGapDays()} days, or
 *   Dawarich visits showing the night at home or no answer from Dawarich (optional $confirmOvernight)
 * - three-month rule: at the same destination place (per name for trips entered by hand) the allowance ends after
 *   three months, a break of at least four weeks starts a new period
 *
 * - provided meals (from the employer or on their behalf) cut the day's allowance by 20 % (breakfast) and 40 %
 *   (lunch, dinner) of the rate for a full day, at most down to zero (§ 9 Abs. 4a Satz 8 EStG); employees only,
 *   {@see TaxCalculator} passes none for the self-employed
 *
 * Deliberate simplification: what the traveller paid for a provided meal (Satz 10) does not lower the cut.
 */
class MealAllowanceCalculator
{
    private const MIN_HOURS = 8.0;
    private const BREAK_DAYS = 28;
    private const DEFAULT_RADIUS = 200;
    private const DEFAULT_MAX_GAP_DAYS = 14;

    public function __construct(
        private readonly ?MileageConfiguration $configuration = null,
        private readonly DistanceCalculator $distanceCalculator = new DistanceCalculator(),
    ) {
    }

    /**
     * @param Trip[] $trips all trips of one user (commutes tell where home and the workplace are)
     * @param (callable(Trip, \DateTimeImmutable, \DateTimeImmutable): OvernightCheck)|null $confirmOvernight
     *        whether the traveller stayed at the place $trip arrived at between the two times
     * @param array<string, list<ProvidedMeal>> $providedMeals keyed by day ("YYYY-MM-DD")
     * @param Place[] $userPlaces all places of the user, also those no trip has
     * @return array{
     *     days: list<array{date: string, hours: float, kind: string, amount: float, destination: ?string, three_month: bool, overnight: ?string, meals: list<ProvidedMeal>}>,
     *     review: list<array{date: string, reason: string, destination: ?string}>,
     *     hint_home_work: bool,
     *     partial_days: int,
     *     full_days: int,
     *     excluded_days: int,
     *     missing_times: int,
     *     cut: float,
     *     amount: float
     * }
     */
    public function calculate(array $trips, TaxRates $rates, \DateTimeZone $timezone, ?callable $confirmOvernight = null, array $providedMeals = [], MealRules $rules = MealRules::CURRENT, array $userPlaces = []): array
    {
        $anchors = $this->homeAndWork($trips, $rules, $userPlaces);
        $business = [];
        $missing = 0;
        foreach ($trips as $trip) {
            if ($trip->getPurpose() !== TripPurpose::BUSINESS) {
                continue;
            }
            if ($trip->getDepartureAt() === null || $trip->getArrivalAt() === null) {
                $missing++;
                continue;
            }
            $business[] = $trip;
        }
        usort($business, static fn (Trip $a, Trip $b) => $a->getDepartureAt() <=> $b->getDepartureAt());

        /** @var array<string, array{hours: float, kind: ?string, destination: ?string, key: ?string, overnight: ?string}> $days */
        $days = [];
        $review = [];
        $unchecked = [];
        $journey = null;

        $close = function (?array $journey) use (&$days, $timezone): void {
            if ($journey === null) {
                return;
            }
            /** @var \DateTimeImmutable $start */
            $start = $journey['start']->setTimezone($timezone);
            /** @var \DateTimeImmutable $end */
            $end = $journey['end']->setTimezone($timezone);
            $first = $start->format('Y-m-d');
            $last = $end->format('Y-m-d');

            if ($first === $last) {
                $days[$first] ??= ['hours' => 0.0, 'kind' => null, 'destination' => $journey['destination'], 'key' => $journey['key'], 'overnight' => null];
                $days[$first]['hours'] += ($end->getTimestamp() - $start->getTimestamp()) / 3600;

                return;
            }

            for ($day = new \DateTimeImmutable($first); $day->format('Y-m-d') <= $last; $day = $day->modify('+1 day')) {
                $key = $day->format('Y-m-d');
                $days[$key] ??= ['hours' => 0.0, 'kind' => null, 'destination' => $journey['destination'], 'key' => $journey['key'], 'overnight' => null];
                $days[$key]['overnight'] ??= $journey['overnight'];
                $kind = ($key === $first || $key === $last) ? 'travel_day' : 'full_day';
                // a full day beats a travel day beats a plain one-day absence
                if ($days[$key]['kind'] !== 'full_day') {
                    $days[$key]['kind'] = $kind;
                }
                $days[$key]['hours'] = $kind === 'full_day' ? 24.0 : max($days[$key]['hours'], 0.0);
            }
        };

        foreach ($business as $trip) {
            /** @var \DateTimeImmutable $dep */
            $dep = $trip->getDepartureAt();
            /** @var \DateTimeImmutable $arr */
            $arr = $trip->getArrivalAt();

            $link = $journey === null ? false : ($journey['open'] ? 'manual' : $this->link($journey, $trip, $timezone, $anchors, $confirmOvernight));
            if (\is_string($link) && str_starts_with($link, 'review:')) {
                $review[] = ['date' => $dep->setTimezone($timezone)->format('Y-m-d'), 'reason' => substr($link, 7), 'destination' => $trip->getStartLocation()];
                $unchecked += self::uncheckedDays($journey, $dep, $link, $timezone, $rules);
            } elseif ($journey !== null && $link !== false) {
                $journey['end'] = max($journey['end'], $arr);
                $journey['open'] = $trip->isOvernight();
                $journey['last'] = $trip;
                // how the journey got over night: the checkbox, inferred from the places, confirmed by Dawarich visits
                if (\is_string($link) && $journey['overnight'] !== 'manual') {
                    $journey['overnight'] = $link;
                }
                continue;
            }

            $close($journey);
            $journey = [
                'start' => $dep,
                'end' => $arr,
                'open' => $trip->isOvernight(),
                'destination' => $trip->getDestination(),
                'key' => self::destinationKey($trip),
                'last' => $trip,
                'overnight' => null,
            ];
        }
        $close($journey);

        $result = [];
        $streaks = [];
        $totals = ['partial_days' => 0, 'full_days' => 0, 'excluded_days' => 0];

        foreach (self::sortedDates($days + $unchecked) as $date) {
            if (isset($unchecked[$date])) {
                self::isBeyondThreeMonths($streaks, $unchecked[$date], $date);
            }
            $day = $days[$date] ?? null;
            if ($day === null) {
                continue;
            }
            $kind = $day['kind'] ?? ($day['hours'] > self::MIN_HOURS ? 'absence' : null);
            if ($kind === null) {
                continue;
            }

            $threeMonth = $day['key'] !== null && self::isBeyondThreeMonths($streaks, $day['key'], $date);

            // A journey over New Year belongs to two tax years: only count the days of this one.
            if ((int) substr($date, 0, 4) !== $rates->year) {
                continue;
            }

            $amount = $threeMonth ? 0.0 : ($kind === 'full_day' ? $rates->mealFull : $rates->mealPartial);
            if ($threeMonth) {
                $totals['excluded_days']++;
            } elseif ($kind === 'full_day') {
                $totals['full_days']++;
            } else {
                $totals['partial_days']++;
            }

            $result[] = [
                'date' => $date,
                'hours' => round($day['hours'], 1),
                'kind' => $kind,
                'amount' => $amount,
                'destination' => $day['destination'],
                'three_month' => $threeMonth,
                'overnight' => $day['overnight'],
            ];
        }

        return self::cutMeals($result, $providedMeals, $rates) + [
            'review' => $review,
            'hint_home_work' => \in_array('no_home', array_column($review, 'reason'), true),
            'missing_times' => $missing,
        ] + $totals;
    }

    /**
     * @param array<string, mixed> $days keyed by day ("YYYY-MM-DD")
     * @return list<string>
     */
    private static function sortedDates(array $days): array
    {
        $dates = array_keys($days);
        sort($dates);

        return $dates;
    }

    /**
     * Adds a day at the destination and tells whether it is after the first three months there; a break of four weeks
     * starts them again (§ 9 Abs. 4a Satz 6 und 7 EStG).
     *
     * @param array<string, array{start: \DateTimeImmutable, last: \DateTimeImmutable}> $streaks by destination
     */
    private static function isBeyondThreeMonths(array &$streaks, string $destination, string $date): bool
    {
        $current = new \DateTimeImmutable($date);
        $streak = $streaks[$destination] ?? null;
        if ($streak === null || $current > $streak['last']->modify('+' . self::BREAK_DAYS . ' days')) {
            $streak = ['start' => $current, 'last' => $current];
        }
        $streak['last'] = $current;
        $streaks[$destination] = $streak;

        return $current >= $streak['start']->modify('+3 months');
    }

    /**
     * Days of a journey away from home that Dawarich did not confirm because it is silent. They get no allowance, but
     * count for the three months: without them these would start later and the other days get too much.
     * With an unknown home nobody can tell which nights were away; the report says that the amount is uncertain.
     *
     * @param array{start: \DateTimeImmutable, end: \DateTimeImmutable, key: ?string} $journey
     * @return array<string, string> destination by day
     */
    private static function uncheckedDays(array $journey, \DateTimeImmutable $departure, string $link, \DateTimeZone $timezone, MealRules $rules): array
    {
        if ($journey['key'] === null || $link !== 'review:unavailable' || $rules === MealRules::UNTIL_0_11) {
            return [];
        }

        $last = $departure->setTimezone($timezone)->setTime(0, 0);
        $days = [];
        for ($day = $journey['start']->setTimezone($timezone)->setTime(0, 0); $day <= $last; $day = $day->modify('+1 day')) {
            $days[$day->format('Y-m-d')] = $journey['key'];
        }

        return $days;
    }

    /**
     * Takes the provided meals off the days and adds up, e.g. breakfast on a day of 14 €: 14 € - 20 % of 28 € = 8.40 €.
     *
     * @param list<array{date: string, hours: float, kind: string, amount: float, destination: ?string, three_month: bool, overnight: ?string}> $days
     * @param array<string, list<ProvidedMeal>> $providedMeals keyed by day ("YYYY-MM-DD")
     * @return array{days: list<array{date: string, hours: float, kind: string, amount: float, destination: ?string, three_month: bool, overnight: ?string, meals: list<ProvidedMeal>}>, cut: float, amount: float}
     */
    private static function cutMeals(array $days, array $providedMeals, TaxRates $rates): array
    {
        $result = [];
        $total = 0.0;
        $amount = 0.0;
        foreach ($days as $day) {
            $meals = $providedMeals[$day['date']] ?? [];
            $share = array_sum(array_map(static fn (ProvidedMeal $meal) => $meal->cutShare(), $meals));
            $cut = min(round($share * $rates->mealFull, 2), $day['amount']);
            $day['amount'] = round($day['amount'] - $cut, 2);

            $result[] = $day + ['meals' => $meals];
            $total += $cut;
            $amount += $day['amount'];
        }

        return ['days' => $result, 'cut' => round($total, 2), 'amount' => round($amount, 2)];
    }

    /**
     * Whether the trip continues the journey: it starts where the journey's last leg arrived, after it. On the same
     * day that is one absence (true); on a later day it is an overnight stay ("inferred"/"confirmed") unless the leg
     * arrived at home or the workplace (false). Unclear cases give "review:<reason>" and are not linked.
     *
     * @param array{end: \DateTimeImmutable, last: Trip} $journey
     * @param array{periods: bool, known: bool, home: bool, places: list<Place>, names: list<string>} $anchors
     * @param (callable(Trip, \DateTimeImmutable, \DateTimeImmutable): OvernightCheck)|null $confirmOvernight
     */
    private function link(array $journey, Trip $trip, \DateTimeZone $timezone, array $anchors, ?callable $confirmOvernight): bool|string
    {
        $departure = $trip->getDepartureAt();
        if ($departure === null || $departure < $journey['end'] || !$this->startsWhereArrived($journey['last'], $trip)) {
            return false;
        }

        $arrived = \DateTimeImmutable::createFromInterface($journey['end'])->setTimezone($timezone)->setTime(0, 0);
        $leaves = $departure->setTimezone($timezone)->setTime(0, 0);
        if ($arrived == $leaves) {
            return true;
        }

        $home = $this->arrivedHomeBetween($arrived, $leaves, $journey['last'], $anchors);
        if ($home !== false) {
            return \is_string($home) ? $home : false;
        }
        if ((int) $arrived->diff($leaves)->days > ($this->configuration?->getJourneyMaxGapDays() ?? self::DEFAULT_MAX_GAP_DAYS)) {
            return 'review:gap';
        }

        $check = $confirmOvernight !== null ? $confirmOvernight($journey['last'], \DateTimeImmutable::createFromInterface($journey['end']), $departure) : OvernightCheck::UNKNOWN;

        return match ($check) {
            OvernightCheck::CONFIRMED => 'confirmed',
            OvernightCheck::UNKNOWN => 'inferred',
            OvernightCheck::CONTRADICTED => 'review:visit',
            OvernightCheck::UNAVAILABLE => 'review:unavailable',
        };
    }

    /**
     * {@see arrivedHome()} on the day of the arrival, "review:<reason>" when that is unclear: the home is unknown, or
     * the place is home or workplace only from a later day before the next trip, see {@see HomePeriods}.
     *
     * @param array{periods: bool, known: bool, home: bool, places: list<Place>, names: list<string>} $anchors
     */
    private function arrivedHomeBetween(\DateTimeImmutable $arrived, \DateTimeImmutable $leaves, Trip $leg, array $anchors): bool|string
    {
        $places = $anchors['places'];
        $home = $this->arrivedHome($leg, self::withPlaces($anchors, $anchors['periods'] ? HomePeriods::on($places, $arrived) : $places));
        if ($home !== true && $anchors['periods'] && $this->arrivedHome($leg, self::withPlaces($anchors, HomePeriods::during($places, $arrived, $leaves))) === true) {
            return 'review:moved';
        }

        return $home ?? 'review:no_home';
    }

    /**
     * Whether the leg ended at home, the regular workplace or the Sammelpunkt; null when that is unclear, e.g. it
     * is not the workplace, and the home is unknown.
     *
     * @param array{known: bool, home: bool, places: list<Place>, names: list<string>} $anchors
     */
    private function arrivedHome(Trip $leg, array $anchors): ?bool
    {
        $place = $leg->getEndPlace();
        if ($place !== null && \in_array($place, $anchors['places'], true)) {
            return true;
        }
        if (!$anchors['known']) {
            return null;
        }
        // a home outside its period says nothing: the home of that day may be missing
        if ($place !== null && !$place->getType()->isBase()) {
            return false;
        }

        $elsewhere = $anchors['home'] ? false : null;
        $end = $leg->getEndCoordinates();
        if ($end !== null) {
            foreach ($anchors['places'] as $place) {
                if (1000 * $this->distanceCalculator->haversine(new GpsPoint($end[0], $end[1]), new GpsPoint($place->getLatitude(), $place->getLongitude())) <= $place->getRadius()) {
                    return true;
                }
            }

            return $elsewhere;
        }

        return \in_array(self::normalize($leg->getDestination()), $anchors['names'], true) ? true : $elsewhere;
    }

    /**
     * Home, regular workplace and Sammelpunkt: places of these types used by the trips or saved by the user, and
     * the addresses of the profile.
     *
     * @param Trip[] $trips
     * @param Place[] $userPlaces
     * @return array{periods: bool, known: bool, home: bool, places: list<Place>, names: list<string>} home = the home is known; for one day see {@see arrivedHomeBetween()}
     */
    private function homeAndWork(array $trips, MealRules $rules, array $userPlaces): array
    {
        $user = ($trips[array_key_first($trips) ?? 0] ?? null)?->getUser();
        $candidates = $rules === MealRules::CURRENT ? $userPlaces : [];
        foreach ($trips as $trip) {
            array_push($candidates, $trip->getStartPlace(), $trip->getEndPlace());
        }

        $places = [];
        $names = [];
        foreach ($candidates as $place) {
            if ($place === null || !$place->getType()->isBase()) {
                continue;
            }
            $places[spl_object_id($place)] = $place;
        }
        $home = $rules === MealRules::UNTIL_0_11;
        if ($user !== null && $this->configuration !== null) {
            $address = self::normalize($this->configuration->getHomeAddress($user));
            $names[] = $address;
            $home = $home || $address !== null;
            $names[] = self::normalize($this->configuration->getWorkAddress($user));
        }
        $names = array_values(array_unique(array_filter($names, static fn (?string $name) => $name !== null)));

        return ['periods' => $rules === MealRules::CURRENT, 'known' => $names !== [], 'home' => $home, 'places' => array_values($places), 'names' => $names];
    }

    /**
     * What tells that a leg ended at one of these places or at an address of the profile.
     *
     * @param array{periods: bool, known: bool, home: bool, places: list<Place>, names: list<string>} $anchors
     * @param list<Place> $places
     * @return array{known: bool, home: bool, places: list<Place>, names: list<string>}
     */
    private static function withPlaces(array $anchors, array $places): array
    {
        $names = $anchors['names'];
        $home = $anchors['home'];
        foreach ($places as $place) {
            array_push($names, self::normalize($place->getName()), self::normalize($place->getLabel()), $anchors['periods'] ? self::normalize($place->getAddress()) : null);
            $home = $home || $place->getType() === PlaceType::HOME;
        }

        return ['known' => $anchors['known'] || $places !== [], 'home' => $home, 'places' => $places, 'names' => array_values(array_filter($names))];
    }

    /**
     * Same place, otherwise coordinates within the place radius; names only when a trip has no coordinates.
     */
    private function startsWhereArrived(Trip $previous, Trip $next): bool
    {
        $arrived = $previous->getEndPlace();
        $starts = $next->getStartPlace();
        if ($arrived !== null && ($arrived === $starts || ($arrived->getId() !== null && $arrived->getId() === $starts?->getId()))) {
            return true;
        }

        $to = $previous->getEndCoordinates();
        $from = $next->getStartCoordinates();
        if ($to !== null && $from !== null) {
            $metres = 1000 * $this->distanceCalculator->haversine(new GpsPoint($to[0], $to[1]), new GpsPoint($from[0], $from[1]));

            return $metres <= ($this->configuration?->getPlaceRadius() ?? self::DEFAULT_RADIUS);
        }

        $place = self::normalize($next->getStartLocation());

        return $place !== null && $place === self::normalize($previous->getDestination());
    }

    /**
     * Identity of a trip's destination for the three-month rule.
     */
    private static function destinationKey(Trip $trip): ?string
    {
        $id = $trip->getEndPlace()?->getId();

        return $id !== null ? 'place:' . $id : self::normalize($trip->getDestination());
    }

    private static function normalize(?string $destination): ?string
    {
        if ($destination === null) {
            return null;
        }
        $destination = mb_strtolower(trim(preg_replace('/\s+/', ' ', $destination) ?? ''));

        return $destination === '' ? null : $destination;
    }
}
