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
        private readonly ClosedAmountService $closedAmounts,
    ) {
    }

    /**
     * Without a flush. Leaves both when trips of a closed month could count differently or what the user entered would be
     * lost. The check of nights with Dawarich always asks today's places, like after any change to a place.
     *
     * @return bool false: both places stay
     */
    public function merge(Place $duplicate, Place $into): bool
    {
        if ($duplicate->getType() !== $into->getType() || $this->periodsDiffer($duplicate, $into) || $this->customersDiffer($duplicate, $into) || $this->touchesLockedMonth($duplicate) || !$this->closedAmounts->mayDelete($duplicate)) {
            return false;
        }

        $into->setAddress($into->getAddress() ?? $duplicate->getAddress());
        foreach ([...$this->tripRepository->findByPlace($duplicate), ...$this->suggestionRepository->findByPlace($duplicate)] as $record) {
            if ($record->getStartPlace() === $duplicate) {
                $record->setStartPlace($into);
            }
            if ($record->getEndPlace() === $duplicate) {
                $record->setEndPlace($into);
            }
        }
        $into->setCustomer($into->getCustomer() ?? $duplicate->getCustomer());
        $this->placeRepository->remove($duplicate, false);

        return true;
    }

    private function periodsDiffer(Place $duplicate, Place $into): bool
    {
        return $duplicate->getValidFrom() != $into->getValidFrom() || $duplicate->getValidTo() != $into->getValidTo();
    }

    private function customersDiffer(Place $duplicate, Place $into): bool
    {
        return $duplicate->getCustomer() !== null && $into->getCustomer() !== null && $duplicate->getCustomer() !== $into->getCustomer();
    }

    /**
     * Whether merging can change the meal allowance of a closed month. The tax report takes the trips of a calendar
     * year together: the three-month rule looks back, and a journey can fill a month without a trip. So one closed
     * month keeps every year the duplicate has trips in.
     */
    private function touchesLockedMonth(Place $duplicate): bool
    {
        $years = [];
        foreach ($this->tripRepository->findByPlace($duplicate) as $trip) {
            $years[(int) $trip->getDate()?->format('Y')] = $trip->getUser();
        }
        foreach ($years as $year => $user) {
            if ($user !== null && $this->lockService->isPeriodLocked($user, new \DateTimeImmutable($year . '-01-01'), new \DateTimeImmutable($year . '-12-31'))) {
                return true;
            }
        }

        return false;
    }
}
