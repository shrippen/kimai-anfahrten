<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\MonthLock;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;

/**
 * Closed months are calculated from records that are not closed themselves: a vehicle, a place, a rental, or a trip
 * of an open month that shares a rental. Says whether a change to one of them would change an amount of a closed
 * month; that needs "edit_locked_mileage". Names and notes stay free.
 *
 * Usage: $before = amounts($record), change the record, then mayChange($record, $before).
 *
 * Of new records only a home or workplace is checked: {@see mayAdd()}. A vehicle or rental has no trips yet.
 */
class ClosedAmountService
{
    /** The form rounds a position to 6 decimals. */
    private const ROUNDED_POSITION = 0.000001;

    public function __construct(
        private readonly MonthLockService $lockService,
        private readonly MonthLockRepository $lockRepository,
        private readonly TripRepository $tripRepository,
    ) {
    }

    /**
     * What amounts are calculated from.
     *
     * @return array<string, mixed> field => value
     */
    public function amounts(Vehicle|Place|Rental|Trip $record): array
    {
        return match (true) {
            $record instanceof Vehicle => [
                'businessAsset' => $record->isBusinessAsset(),
                'privateUse' => $record->getPrivateUse(),
                'listPrice' => $record->getListPrice(),
                'listPriceFactor' => $record->getListPriceFactor(),
                'validFrom' => $record->getValidFrom(),
                'validTo' => $record->getValidTo(),
            ],
            $record instanceof Place => [
                'type' => $record->getType(),
                'latitude' => $record->getLatitude(),
                'longitude' => $record->getLongitude(),
                'radius' => $record->getRadius(),
                'name' => $record->getName(),
                'address' => $record->getAddress(),
                'validFrom' => $record->getValidFrom(),
                'validTo' => $record->getValidTo(),
            ],
            // the plate changes no amount, but it is on the receipts
            $record instanceof Rental => [
                'rentalCosts' => $record->getRentalCosts(),
                'fuelCosts' => $record->getFuelCosts(),
                'startDate' => $record->getStartDate(),
                'endDate' => $record->getEndDate(),
                'licensePlate' => $record->getLicensePlate(),
            ],
            $record instanceof Trip => [
                'rental' => $record->getRental(),
                'distanceKm' => $record->getDistanceKm(),
                'roundTrip' => $record->isRoundTrip(),
                'purpose' => $record->getPurpose(),
            ],
        };
    }

    /**
     * @param array<string, mixed> $before see {@see amounts()}
     */
    public function mayChange(Vehicle|Place|Rental|Trip $record, array $before): bool
    {
        return !$this->touchesClosed($record, $before) || $this->lockService->mayEditLocked();
    }

    /**
     * Vehicles have a rule of their own: {@see MonthLockService::isVehicleLocked()}.
     */
    public function mayDelete(Place|Rental|Trip $record): bool
    {
        return !$this->deleteTouchesClosed($record) || $this->lockService->mayEditLocked();
    }

    /**
     * A new home or workplace may not count for nights of closed months; without a period it counts for all.
     */
    public function mayAdd(Place $place): bool
    {
        return !$this->addTouchesClosed($place) || $this->lockService->mayEditLocked();
    }

    public function addTouchesClosed(Place $place): bool
    {
        return $place->getType()->isBase() && $this->reachesClosed($place->getUser(), $place->getValidFrom());
    }

    /**
     * May a trip of an open month join this rental? Its costs are shared by km, so every trip changes the others' share.
     */
    public function mayJoin(Rental $rental): bool
    {
        return !$this->hasClosedTrip($rental) || $this->lockService->mayEditLocked();
    }

    /**
     * @param array<string, mixed> $before see {@see amounts()}
     */
    public function touchesClosed(Vehicle|Place|Rental|Trip $record, array $before): bool
    {
        $changed = $this->changedFields($record, $before);

        return $changed !== [] && match (true) {
            $record instanceof Vehicle => $this->vehicleTouches($record, $before, $changed),
            $record instanceof Place => $this->placeTouches($record, $before, $changed),
            $record instanceof Rental => $this->rentalTouches($record, $before),
            $record instanceof Trip => $this->shareTouches($record, $before),
        };
    }

    /**
     * @param array<string, mixed> $before see {@see amounts()}
     * @return list<string> fields of {@see amounts()}, e.g. where a form shows the refusal
     */
    public function changedFields(Vehicle|Place|Rental|Trip $record, array $before): array
    {
        $changed = [];
        foreach ($this->amounts($record) as $field => $value) {
            $old = $before[$field];
            $same = match (true) {
                // dates are new objects after every form
                $value instanceof \DateTimeInterface && $old instanceof \DateTimeInterface => $value == $old,
                \in_array($field, ['latitude', 'longitude'], true) => abs($value - $old) < self::ROUNDED_POSITION,
                default => $value === $old,
            };
            if (!$same) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    public function deleteTouchesClosed(Place|Rental|Trip $record): bool
    {
        return match (true) {
            $record instanceof Place => $this->hasClosedTripAt($record) || $this->addTouchesClosed($record),
            $record instanceof Rental => $this->lockService->isRentalLocked($record),
            $record instanceof Trip => $this->lockService->isTripLocked($record) || ($record->getRental() !== null && $this->hasClosedTrip($record->getRental())),
        };
    }

    /**
     * @return Trip[] trips that lose the vehicle when it is deleted
     */
    public function tripsWith(Vehicle $vehicle): array
    {
        return $this->tripRepository->findByVehicle($vehicle);
    }

    /**
     * @param array<string, mixed> $before
     * @param list<string> $changed
     */
    private function vehicleTouches(Vehicle $vehicle, array $before, array $changed): bool
    {
        if (!$this->lockService->isVehicleLocked($vehicle)) {
            return false;
        }
        if (array_diff($changed, ['validFrom', 'validTo']) !== []) {
            return true;
        }

        // The 1 % rule counts the months a vehicle is in use. Selling it in August changes nothing in July.
        foreach ($this->closedMonths($vehicle->getUser()) as $month) {
            if (self::inUse($month, $before['validFrom'], $before['validTo']) !== self::inUse($month, $vehicle->getValidFrom(), $vehicle->getValidTo())) {
                return true;
            }
        }

        return false;
    }

    private static function inUse(MonthLock $month, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): bool
    {
        $key = \sprintf('%04d-%02d', $month->getYear(), $month->getMonth());

        return ($from === null || $from->format('Y-m') <= $key) && ($to === null || $to->format('Y-m') >= $key);
    }

    /**
     * Home and workplace decide over the nights of every trip in their period, and with the three-month rule over later
     * ones, too; other places only over trips that have them.
     *
     * @param array<string, mixed> $before
     * @param list<string> $changed
     */
    private function placeTouches(Place $place, array $before, array $changed): bool
    {
        $position = array_intersect($changed, ['latitude', 'longitude']) !== [];
        if ($position && $this->hasClosedTripAt($place)) {
            return true;
        }
        $old = (new Place())->setType($before['type'])->setName((string) $before['name'])->setAddress($before['address'])->setValidFrom($before['validFrom'])->setValidTo($before['validTo']);
        $bases = array_values(array_filter([$old, $place], static fn (Place $state) => $state->getType()->isBase()));
        if ($bases === []) {
            return false;
        }
        if (array_diff($changed, ['name', 'address']) !== [] && $this->reachesClosed($place->getUser(), self::firstChangedDay($bases, $changed))) {
            return true;
        }

        $was = self::names($old);
        $is = self::names($place);

        return $this->hasClosedTripTo($place->getUser(), [...array_diff($was, $is), ...array_diff($is, $was)], $bases);
    }

    /**
     * @param non-empty-list<Place> $bases before and after the change, if home or workplace then
     * @param list<string> $changed
     * @return \DateTimeImmutable|null null: every day
     */
    private static function firstChangedDay(array $bases, array $changed): ?\DateTimeImmutable
    {
        $starts = array_map(static fn (Place $place) => $place->getValidFrom(), $bases);
        if (\count($bases) === 1 || array_diff($changed, ['name', 'address', 'validTo']) !== []) {
            return \in_array(null, $starts, true) ? null : min($starts);
        }

        // only the end moves, e.g. from 31 July to 31 August: 1 August is the first day that changes
        $ends = array_filter(array_map(static fn (Place $place) => $place->getValidTo(), $bases));

        return $ends === [] ? null : min($ends)->modify('+1 day');
    }

    private function reachesClosed(?User $user, ?\DateTimeImmutable $from): bool
    {
        $last = $this->lastClosedDay($user);

        return $last !== null && ($from === null || $from->format('Y-m-d') <= $last->format('Y-m-d'));
    }

    private function lastClosedDay(?User $user): ?\DateTimeImmutable
    {
        $months = array_map(static fn (MonthLock $month) => \sprintf('%04d-%02d-01', $month->getYear(), $month->getMonth()), $this->closedMonths($user));

        return $months === [] ? null : new \DateTimeImmutable(max($months) . ' last day of this month');
    }

    /**
     * @param array<string, mixed> $before
     */
    private function rentalTouches(Rental $rental, array $before): bool
    {
        $user = $rental->getUser();

        // Moving a rental out of a closed month is a change of that month, too.
        return $this->lockService->isRentalLocked($rental)
            || ($user !== null && $before['startDate'] !== null && $before['endDate'] !== null && $this->lockService->isPeriodLocked($user, $before['startDate'], $before['endDate']));
    }

    /**
     * @param array<string, mixed> $before
     */
    private function shareTouches(Trip $trip, array $before): bool
    {
        $old = (new Trip())->setDistanceKm($before['distanceKm'])->setRoundTrip($before['roundTrip'])->setPurpose($before['purpose']);
        if ($before['rental'] === $trip->getRental() && $old->getTotalDistanceKm() === $trip->getTotalDistanceKm()) {
            return false;
        }

        foreach ([$before['rental'], $trip->getRental()] as $rental) {
            if ($rental !== null && $this->hasClosedTrip($rental)) {
                return true;
            }
        }

        return false;
    }

    private function hasClosedTrip(Rental $rental): bool
    {
        return $rental->getId() !== null && $this->anyClosed($this->tripRepository->findByRental($rental));
    }

    private function hasClosedTripAt(Place $place): bool
    {
        return $place->getId() !== null && $this->anyClosed($this->tripRepository->findByPlace($place));
    }

    /**
     * @param array<string|null> $names
     * @param list<Place> $bases if none starts before the end of the closed months, no trip counts
     */
    private function hasClosedTripTo(?User $user, array $names, array $bases): bool
    {
        $names = array_values(array_unique(array_filter($names)));
        // not the day of the trip: the name also tells an arrival shortly before the period, see HomePeriods
        $bases = array_filter($bases, fn (Place $place) => $this->reachesClosed($user, $place->getValidFrom()));
        if ($user === null || $names === [] || $bases === []) {
            return false;
        }

        // a trip with a place or a position is recognised by that, not by the name
        return $this->anyClosed(array_filter(
            $this->tripRepository->findByDestination($user, $names),
            static fn (Trip $trip) => $trip->getEndPlace() === null && $trip->getEndCoordinates() === null
        ));
    }

    /**
     * @param Trip[] $trips
     */
    private function anyClosed(array $trips): bool
    {
        foreach ($trips as $trip) {
            if ($this->lockService->isTripLocked($trip)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Trips entered by hand know the home by one of these only.
     *
     * @return list<string|null> e.g. "Home", "Home, Main Street 1" and "Main Street 1"
     */
    private static function names(Place $place): array
    {
        return [$place->getName(), $place->getLabel(), $place->getAddress()];
    }

    /**
     * @return list<MonthLock>
     */
    private function closedMonths(?User $user): array
    {
        return $user === null ? [] : array_values(array_filter($this->lockRepository->findByUser($user), static fn (MonthLock $lock) => $lock->isLocked()));
    }
}
