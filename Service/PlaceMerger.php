<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Repository\PlaceRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Repository\TripSuggestionRepository;

/**
 * Merges a place that was imported twice from Dawarich: its trips and suggestions move to the other one.
 */
class PlaceMerger
{
    public function __construct(
        private readonly PlaceRepository $placeRepository,
        private readonly TripRepository $tripRepository,
        private readonly TripSuggestionRepository $suggestionRepository,
        private readonly MonthLockService $lockService,
    ) {
    }

    /**
     * Without a flush. Leaves both when that would change a closed month or lose what the user entered.
     *
     * @return bool false: both places stay
     */
    public function merge(Place $duplicate, Place $into): bool
    {
        if ($duplicate->getType() !== $into->getType() || $this->customersDiffer($duplicate, $into) || $this->touchesLockedMonth($duplicate, $into)) {
            return false;
        }

        foreach ([...$this->tripRepository->findByPlaces([$duplicate]), ...$this->suggestionRepository->findByPlace($duplicate)] as $record) {
            if ($record->getStartPlace() === $duplicate) {
                $record->setStartPlace($into);
            }
            if ($record->getEndPlace() === $duplicate) {
                $record->setEndPlace($into);
            }
        }
        $into->setCustomer($into->getCustomer() ?? $duplicate->getCustomer());
        $into->setAddress($into->getAddress() ?? $duplicate->getAddress());
        $this->placeRepository->remove($duplicate, false);

        return true;
    }

    private function customersDiffer(Place $duplicate, Place $into): bool
    {
        return $duplicate->getCustomer() !== null && $into->getCustomer() !== null && $duplicate->getCustomer() !== $into->getCustomer();
    }

    /**
     * Whether merging can change the meal allowance of a closed month. The three-month rule looks back, so only
     * months from the first trip of the duplicate on change, and those of the journey this trip may belong to:
     *
     *   closed: into    home    closed: into    open: duplicate    closed: into
     *   not touched             touched         first trip         touched
     */
    private function touchesLockedMonth(Place $duplicate, Place $into): bool
    {
        $first = $this->tripRepository->findByPlaces([$duplicate])[0] ?? null;
        $user = $first?->getUser();
        $date = $first?->getDate();
        if ($user === null || $date === null) {
            return false;
        }

        foreach ($this->tripRepository->findByPlaces([$duplicate, $into]) as $trip) {
            if ($trip->getDate() >= $date && $this->lockService->isTripLocked($trip)) {
                return true;
            }
        }

        $earlier = $this->tripRepository->findByUserBetween($user, new \DateTimeImmutable('@0'), $date);
        foreach (array_reverse(\array_slice($earlier, 0, (int) array_search($first, $earlier, true))) as $trip) {
            // the meal allowance joins these only, whatever lies between them
            if ($trip->getPurpose() !== TripPurpose::BUSINESS || $trip->getDepartureAt() === null || $trip->getArrivalAt() === null) {
                continue;
            }
            if ($trip->getEndPlace()?->getType()->isBase() === true) {
                return false; // at home: no journey goes on from here
            }
            if ($this->lockService->isTripLocked($trip)) {
                return true;
            }
        }

        return false;
    }
}
