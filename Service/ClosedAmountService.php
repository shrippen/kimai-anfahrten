<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\MonthLock;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\PlaceRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;

/**
 * Closed months are calculated from records that are not closed themselves: a vehicle, a place, a rental, or a trip
 * of an open month that shares a rental. Says whether a change to one of them would change an amount of a closed
 * month; that needs "edit_locked_mileage". Names and notes stay free.
 *
 * Usage: $before = amounts($record), change the record, then mayChange($record, $before).
 *
 * A new vehicle, place or rental is not checked.
 */
class ClosedAmountService
{
    /** About a metre, like the positions Dawarich sends for the same place. */
    private const SAME_POSITION = 0.00001;
    /** The form rounds a position to 6 decimals. */
    private const ROUNDED_POSITION = 0.000001;

    public function __construct(
        private readonly MonthLockService $lockService,
        private readonly MonthLockRepository $lockRepository,
        private readonly TripRepository $tripRepository,
        private readonly PlaceRepository $placeRepository,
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
            $record instanceof Place => $this->hasClosedTripAt($record) || ($record->getType()->isBase() && $this->baseIsNeeded($record)),
            $record instanceof Rental => $this->lockService->isRentalLocked($record),
            $record instanceof Trip => $this->lockService->isTripLocked($record) || ($record->getRental() !== null && $this->hasClosedTrip($record->getRental())),
        };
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
     * Home and workplace decide over night stays of every trip, other places only over trips that have them.
     *
     * @param array<string, mixed> $before
     * @param list<string> $changed
     */
    private function placeTouches(Place $place, array $before, array $changed): bool
    {
        $position = array_intersect($changed, ['latitude', 'longitude']) !== [];
        $isBase = $place->getType()->isBase();
        $wasBase = $before['type']->isBase();
        if (!$isBase && !$wasBase) {
            return $position && $this->hasClosedTripAt($place);
        }
        if ($position || $isBase !== $wasBase || array_intersect($changed, ['type', 'radius']) !== []) {
            return $this->closedMonths($place->getUser()) !== [];
        }

        $old = (new Place())->setName((string) $before['name'])->setAddress($before['address']);
        $was = self::names($old);
        $is = self::names($place);

        return $this->hasClosedTripTo($place->getUser(), [...array_diff($was, $is), ...array_diff($is, $was)]);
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
     */
    private function hasClosedTripTo(?User $user, array $names): bool
    {
        $names = array_values(array_unique(array_filter($names)));
        if ($user === null || $names === []) {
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
     * @return list<string|null> e.g. "Home" and "Home, Main Street 1"
     */
    private static function names(Place $place): array
    {
        return [$place->getName(), $place->getLabel()];
    }

    /**
     * A home or workplace can go when another place says the same, e.g. one that was imported twice, also to the trips
     * that know it by its name.
     */
    private function baseIsNeeded(Place $place): bool
    {
        if ($this->closedMonths($place->getUser()) === []) {
            return false;
        }
        $twins = $this->twins($place);

        return $twins === [] || $this->hasClosedTripTo($place->getUser(), array_diff(self::names($place), ...array_map(self::names(...), $twins)));
    }

    /**
     * @return list<Place>
     */
    private function twins(Place $place): array
    {
        $user = $place->getUser();

        return array_values(array_filter(
            $user === null ? [] : $this->placeRepository->findByUser($user),
            static fn (Place $other) => $other !== $place && $other->getType() === $place->getType() && $other->getName() === $place->getName()
                && abs($other->getLatitude() - $place->getLatitude()) < self::SAME_POSITION
                && abs($other->getLongitude() - $place->getLongitude()) < self::SAME_POSITION
                && $other->getRadius() >= $place->getRadius()
        ));
    }

    /**
     * @return list<MonthLock>
     */
    private function closedMonths(?User $user): array
    {
        return $user === null ? [] : array_values(array_filter($this->lockRepository->findByUser($user), static fn (MonthLock $lock) => $lock->isLocked()));
    }
}
