<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Entity\Timesheet;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\TripSuggestion;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
use KimaiPlugin\MileageBundle\Enum\SuggestionStatus;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\TripSource;
use KimaiPlugin\MileageBundle\Enum\VehicleType;
use KimaiPlugin\MileageBundle\Repository\PlaceRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Repository\TripSuggestionRepository;

/**
 * Turns the Dawarich history into trip suggestions and suggestions into trips.
 */
class SuggestionService
{
    public function __construct(
        private readonly DawarichClient $dawarichClient,
        private readonly TrackAnalyzer $trackAnalyzer,
        private readonly PlaceMatcher $placeMatcher,
        private readonly TimesheetMatcher $timesheetMatcher,
        private readonly AddressFinder $addressFinder,
        private readonly MileageConfiguration $configuration,
        private readonly PlaceRepository $placeRepository,
        private readonly TripSuggestionRepository $suggestionRepository,
        private readonly TripRepository $tripRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly TripService $tripService,
        private readonly PlaceMerger $placeMerger,
        private readonly ClosedAmountService $closedAmounts,
    ) {
    }

    /**
     * Turns the Dawarich tracks of the period (the user's local calendar days, up to now) into suggestions.
     * A trip belongs to the day it starts on; trips already suggested (same start) are skipped.
     *
     * @return int number of new suggestions
     * @throws DawarichException also when Dawarich has no tracks for the period
     */
    public function detect(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $timezone = $this->timezone($user);
        $first = $from->setTimezone($timezone)->setTime(0, 0);
        $last = $to->setTimezone($timezone)->setTime(0, 0)->modify('+1 day');
        $end = min($last, new \DateTimeImmutable('now', $timezone));
        if ($end <= $first) {
            return 0;
        }

        $tracks = $this->dawarichClient->fetchTracksOrFail($user, $first, $end);
        $places = $this->placeRepository->findByUser($user);
        $known = $this->suggestionRepository->findKnownStarts($user, $first, $last);
        $timesheets = [];
        $created = 0;

        foreach ($tracks as $track) {
            foreach ($this->trackAnalyzer->trips(
                $track,
                $this->configuration->getExcludedTransportModes(),
                $this->configuration->getDetectStopMinutes() * 60,
                $this->configuration->getDetectMinKm(),
            ) as $trip) {
                $start = $trip->start->timestamp;
                if ($start < $first->getTimestamp() || $start >= $end->getTimestamp() || isset($known[$start])) {
                    continue;
                }
                $known[$start] = true;

                $day = $trip->getStartAt($timezone)->setTime(0, 0);
                $timesheets[$day->format('Y-m-d')] ??= $this->findTimesheets($user, $day, $day->modify('+1 day'));

                $this->suggestionRepository->save($this->createSuggestion($user, $trip, $places, $timesheets[$day->format('Y-m-d')], $timezone), false);
                $created++;
            }
        }
        $this->suggestionRepository->flush();

        return $created;
    }

    /**
     * @param Place[] $places the user's places; places created for the trip's ends are added
     * @param Timesheet[] $timesheets
     */
    public function createSuggestion(User $user, DetectedTrip $trip, array &$places, array $timesheets, \DateTimeZone $timezone): TripSuggestion
    {
        $from = $trip->getStartLocation();
        $to = $trip->getEndLocation();

        $suggestion = (new TripSuggestion($trip->getStartAt($timezone), $trip->getEndAt($timezone)))
            ->setUser($user)
            ->setStart($from->latitude, $from->longitude)
            ->setEnd($to->latitude, $to->longitude)
            ->setDistanceKm($trip->distanceKm)
            ->setPointCount($trip->pointCount)
            ->setMode($trip->mode)
            ->setVehicle(TransportModeFilter::vehicleFor($trip->mode));

        $startPlace = $this->placeAt($user, $places, $from, $suggestion->getStartAt());
        $endPlace = $this->placeAt($user, $places, $to, $suggestion->getStartAt());
        $suggestion->setStartPlace($startPlace)->setEndPlace($endPlace);
        $suggestion->setStartLabel($startPlace->getLabel());
        $suggestion->setEndLabel($endPlace->getLabel());

        $timesheet = $this->timesheetMatcher->match($timesheets, $suggestion->getStartAt(), $suggestion->getEndAt());
        $suggestion->setTimesheet($timesheet);
        $suggestion->setProject($timesheet?->getProject());
        $suggestion->setPurpose(self::guessPurpose($startPlace, $endPlace, $timesheet !== null, $suggestion->getStartAt()));

        return $suggestion;
    }

    /**
     * The nearest place whose radius contains the position. Outside all places a temporary place is created there
     * (named after its address, radius from the settings), so a later trip starting nearby starts at the same place.
     *
     * @param Place[] $places
     */
    private function placeAt(User $user, array &$places, GpsPoint $point, \DateTimeInterface $day): Place
    {
        $place = $this->placeMatcher->match($places, $point->latitude, $point->longitude, $day);
        if ($place !== null) {
            return $place;
        }

        $place = (new Place())
            ->setUser($user)
            ->setName(mb_substr($this->label($user, $point), 0, 100))
            ->setType(PlaceType::OTHER)
            ->setLatitude($point->latitude)
            ->setLongitude($point->longitude)
            ->setRadius($this->configuration->getPlaceRadius())
            ->setTemporary(true);
        $this->placeRepository->save($place, false);
        $places[] = $place;

        return $place;
    }

    public static function guessPurpose(?Place $start, ?Place $end, bool $hasTimesheet, \DateTimeInterface $day): TripPurpose
    {
        $types = [$start?->getTypeOn($day), $end?->getTypeOn($day)];
        $toWork = $types[0]?->isCommuteGoal() === true || $types[1]?->isCommuteGoal() === true;

        if ($toWork && \in_array(PlaceType::HOME, $types, true)) {
            return TripPurpose::COMMUTE;
        }

        if ($hasTimesheet || \in_array(PlaceType::CUSTOMER, $types, true) || $toWork) {
            return TripPurpose::BUSINESS;
        }

        return TripPurpose::PRIVATE;
    }

    /**
     * Creates the trip. A second commute on the same day (the way back) is merged into
     * the existing one, because the Entfernungspauschale is granted once per day.
     */
    public function accept(TripSuggestion $suggestion, TripPurpose $purpose, VehicleType $vehicle): Trip
    {
        return $this->acceptTracked($suggestion, $purpose, $vehicle)['trip'];
    }

    /**
     * Same as accept(), also tells whether a new trip was created (false: merged into the commute of the day).
     * $configure can change the new trip before it is saved (not called when merged); an exception thrown there
     * leaves the suggestion open and saves nothing.
     *
     * @param (callable(Trip): void)|null $configure
     * @return array{trip: Trip, created: bool}
     */
    public function acceptTracked(TripSuggestion $suggestion, TripPurpose $purpose, VehicleType $vehicle, ?callable $configure = null): array
    {
        /** @var User $user */
        $user = $suggestion->getUser();

        if ($purpose === TripPurpose::COMMUTE) {
            foreach ($this->tripRepository->findByUserBetween($user, $suggestion->getDate(), $suggestion->getDate()) as $existing) {
                if ($existing->getPurpose() === TripPurpose::COMMUTE) {
                    $suggestion->setStatus(SuggestionStatus::ACCEPTED)->setTrip($existing);
                    $this->entityManager->flush();

                    return ['trip' => $existing, 'created' => false];
                }
            }
        }

        $distance = $suggestion->getDistanceKm();
        if ($purpose === TripPurpose::COMMUTE && ($commuteKm = $this->configuration->getCommuteKm($user)) !== null) {
            // Tax law uses the shortest road connection, not the driven distance.
            $distance = $commuteKm;
        }

        $trip = $this->tripService->createTrip($user, $suggestion->getDate());
        $detectedOther = $vehicle === VehicleType::OTHER && $suggestion->getVehicle() === VehicleType::OTHER;
        if ($detectedOther || $trip->getAssignedVehicle()?->getType() !== $vehicle) {
            // The user picked another kind of vehicle than the default one, or it was a plane or a boat.
            $trip->setAssignedVehicle(null);
            // the plate of the settings belongs to the kind of vehicle there
            $isDefault = !$detectedOther && $vehicle === $this->configuration->getDefaultVehicle($user);
            $trip->setLicensePlate($isDefault ? $this->configuration->getLicensePlate($user) : null);
            $trip->setVehicle($vehicle);
        }

        $trip
            ->setDepartureAt($suggestion->getStartAt())
            ->setArrivalAt($suggestion->getEndAt())
            ->setPurpose($purpose)
            ->setStartLocation($suggestion->getStartLabel())
            ->setDestination($suggestion->getEndLabel())
            ->setStartCoordinates($suggestion->getStartLatitude(), $suggestion->getStartLongitude())
            ->setEndCoordinates($suggestion->getEndLatitude(), $suggestion->getEndLongitude())
            ->setStartPlace($suggestion->getStartPlace())
            ->setEndPlace($suggestion->getEndPlace())
            ->setDistanceKm($distance)
            ->setSource(TripSource::DAWARICH)
            ->setPointCount($suggestion->getPointCount())
            ->setProject($suggestion->getProject())
            ->setTimesheet($suggestion->getTimesheet());
        if ($configure !== null) {
            $configure($trip);
        }

        $this->tripService->prepare($trip);
        $this->tripRepository->save($trip, false);
        $suggestion->setStatus(SuggestionStatus::ACCEPTED)->setTrip($trip);
        $this->entityManager->flush();

        return ['trip' => $trip, 'created' => true];
    }

    public function dismiss(TripSuggestion $suggestion): void
    {
        $suggestion->setStatus(SuggestionStatus::DISMISSED);
        $this->entityManager->flush();
    }

    /**
     * Undo of accept/dismiss: the suggestion is open again. A trip created by the acceptance is removed by the
     * caller before (only when it was not changed since).
     */
    public function reopen(TripSuggestion $suggestion): void
    {
        $suggestion->setStatus(SuggestionStatus::OPEN)->setTrip(null);
        $this->entityManager->flush();
    }

    /**
     * Imports Dawarich areas and places as places (existing imports are updated). Places get the radius
     * from the settings: older Dawarich versions send none.
     *
     * @return array{imported: int, as_other: int, merged: int, kept: int, locked: int} places imported or updated; those of them that lost the type home or workplace; duplicates of earlier imports merged or left; places closed months need
     * @throws DawarichException
     */
    public function importAreas(User $user): array
    {
        $result = ['imported' => 0, 'as_other' => 0, 'merged' => 0, 'kept' => 0, 'locked' => 0];
        $rows = $this->dawarichClient->fetchPlaces($user);
        $known = [];
        $twins = [];
        foreach ($rows as $row) {
            $known[$row['id']] = $this->placeRepository->findOneByDawarichPlace($user, $row['id']);
            $twins[self::positionKey($row)] = $known[$row['id']];
        }
        $areas = [];
        foreach ($this->dawarichClient->fetchAreas($user) as $area) {
            // the type of a new place is only a guess, type and period of its duplicate are not
            $twin = $twins[self::positionKey($area)] ?? null;
            $place = $this->placeRepository->findOneByDawarichArea($user, $area['id']) ?? (new Place())
                ->setUser($user)
                ->setDawarichAreaId($area['id'])
                ->setType($twin?->getType() ?? self::guessPlaceType($area['name']))
                ->setValidFrom($twin?->getValidFrom())
                ->setValidTo($twin?->getValidTo());

            $result[$this->takeOver($place, $area, max(10, min(5000, $area['radius'])))]++;
            $areas[self::positionKey($area)] = $place;
        }
        // the merge looks up trips by place, so a new one needs its id
        $this->entityManager->flush();

        foreach ($rows as $row) {
            $place = $known[$row['id']];
            // newer Dawarich versions keep every area as a place too, with the same name and position
            $area = $areas[self::positionKey($row)] ?? null;
            if ($area !== null) {
                // imported twice by an earlier version of the plugin; the API can give one place both ids
                if ($place !== null && $place !== $area) {
                    $result[$this->placeMerger->merge($place, $area) ? 'merged' : 'kept']++;
                }
                continue;
            }
            $place ??= (new Place())
                ->setUser($user)
                ->setDawarichPlaceId($row['id'])
                ->setType(self::guessPlaceType($row['name']))
                ->setRadius($this->configuration->getPlaceRadius());

            $result[$this->takeOver($place, $row, $place->getRadius())]++;
        }
        $this->entityManager->flush();
        $result['imported'] += $result['as_other'];

        return $result;
    }

    /**
     * Name, position and radius from Dawarich. A place that amounts of closed months depend on stays as it is.
     *
     * @param array{name: string, latitude: float, longitude: float} $row
     * @return string what to count it as in the result
     */
    private function takeOver(Place $place, array $row, int $radius): string
    {
        $asOther = false;
        $before = $this->closedAmounts->amounts($place);
        $place->setName(mb_substr($row['name'], 0, 100))
            ->setLatitude($row['latitude'])
            ->setLongitude($row['longitude'])
            ->setRadius($radius);

        if ($place->getId() !== null && !$this->closedAmounts->mayChange($place, $before)) {
            $place->setName($before['name'])->setLatitude($before['latitude'])->setLongitude($before['longitude'])->setRadius($before['radius']);

            return 'locked';
        }
        if ($place->getId() === null) {
            // the type is only a guess; as home it would count for closed months
            $asOther = !$this->closedAmounts->mayAdd($place);
            $place->setType($asOther ? PlaceType::OTHER : $place->getType());
        }
        $this->placeRepository->save($place->setTemporary(false), false);

        return $asOther ? 'as_other' : 'imported';
    }

    /**
     * @param array{name: string, latitude: float, longitude: float} $row
     */
    private static function positionKey(array $row): string
    {
        // 5 decimals: about a metre
        return \sprintf('%.5f,%.5f,%s', $row['latitude'], $row['longitude'], trim($row['name']));
    }

    public static function guessPlaceType(string $name): PlaceType
    {
        $name = mb_strtolower($name);

        return match (true) {
            (bool) preg_match('/\b(home|zuhause|daheim|wohnung)\b/u', $name) => PlaceType::HOME,
            (bool) preg_match('/\b(work|office|büro|buero|arbeit|firma)\b/u', $name) => PlaceType::WORK,
            default => PlaceType::OTHER,
        };
    }

    /**
     * Address of a position, otherwise the coordinates. Only called when a place is created, the result is kept as the place name.
     */
    private function label(User $user, GpsPoint $point): string
    {
        return $this->addressFinder->reverse($user, $point->latitude, $point->longitude)
            ?? \sprintf('%.5f, %.5f', $point->latitude, $point->longitude);
    }

    private function timezone(User $user): \DateTimeZone
    {
        try {
            return $user->getDateTimezone();
        } catch (\Exception) {
            return new \DateTimeZone(date_default_timezone_get());
        }
    }

    /**
     * @return Timesheet[]
     */
    private function findTimesheets(User $user, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('t')
            ->from(Timesheet::class, 't')
            ->andWhere('t.user = :user')
            ->andWhere('t.begin < :to')
            ->andWhere('t.end IS NULL OR t.end > :from')
            ->setParameter('user', $user)
            ->setParameter('from', $from->modify('-3 hours'))
            ->setParameter('to', $to->modify('+3 hours'))
            ->getQuery()
            ->getResult();
    }
}
