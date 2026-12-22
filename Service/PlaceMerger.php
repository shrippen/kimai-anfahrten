<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Place;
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
     * The three-month rule and the nights away look back at earlier trips. So a closed month can change from the
     * first trip of the duplicate on, and with the trip right before it:
     *
     *   closed: into    closed: into    open: duplicate    closed: into
     *   not touched     touched         first trip         touched
     */
    private function touchesLockedMonth(Place $duplicate, Place $into): bool
    {
        $trips = $this->tripRepository->findByPlaces([$duplicate, $into]);
        foreach ($trips as $i => $trip) {
            if ($trip->getStartPlace() !== $duplicate && $trip->getEndPlace() !== $duplicate) {
                continue;
            }
            foreach (\array_slice($trips, max(0, $i - 1)) as $affected) {
                if ($this->lockService->isTripLocked($affected)) {
                    return true;
                }
            }

            return false;
        }

        return false;
    }
}
