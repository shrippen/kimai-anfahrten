<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Attachment;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\VehicleType;
use KimaiPlugin\MileageBundle\Repository\AttachmentRepository;
use KimaiPlugin\MileageBundle\Repository\RentalRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Repository\VehicleRepository;

/**
 * New trips with the defaults and links they get no matter where they come from; deletes trips and rentals
 * together with their receipt files.
 */
class TripService
{
    public function __construct(
        private readonly VehicleRepository $vehicleRepository,
        private readonly RentalRepository $rentalRepository,
        private readonly TripRepository $tripRepository,
        private readonly LogbookService $logbookService,
        private readonly MileageConfiguration $configuration,
        private readonly MonthLockService $lockService,
        private readonly ClosedAmountService $closedAmounts,
        private readonly AttachmentRepository $attachmentRepository,
        private readonly AttachmentStorage $attachmentStorage,
    ) {
    }

    /**
     * New trip for a user with vehicle defaults applied.
     */
    public function createTrip(User $user, \DateTimeImmutable $date): Trip
    {
        $trip = (new Trip())
            ->setUser($user)
            ->setDate($date)
            ->setVehicle($this->configuration->getDefaultVehicle($user))
            ->setLicensePlate($this->configuration->getLicensePlate($user));

        $vehicle = $this->vehicleRepository->findDefaultFor($user, $date);
        if ($vehicle !== null) {
            $trip->setAssignedVehicle($vehicle);
        }

        return $trip;
    }

    /**
     * New commute from home to work with addresses and distance from the preferences (distance null when not set there).
     */
    public function createCommute(User $user, \DateTimeImmutable $date): Trip
    {
        return $this->createTrip($user, $date)
            ->setPurpose(TripPurpose::COMMUTE)
            ->setStartLocation($this->configuration->getHomeAddress($user))
            ->setDestination($this->configuration->getWorkAddress($user))
            ->setDistanceKm($this->configuration->getCommuteKm($user));
    }

    /**
     * Deletes a trip and the files of its receipts; the receipts' rows go with the trip (FK cascade).
     */
    public function delete(Trip $trip): void
    {
        $receipts = $this->attachmentRepository->findByTrip($trip);
        // the database first: the files stay when the delete is refused
        $this->tripRepository->remove($trip);
        $this->deleteFiles($receipts);
    }

    /**
     * The same for a rental; its trips stay.
     */
    public function deleteRental(Rental $rental): void
    {
        $receipts = $this->attachmentRepository->findByRental($rental);
        $this->rentalRepository->remove($rental);
        $this->deleteFiles($receipts);
    }

    /**
     * Fills what can be derived before saving: rental link and odometer start.
     */
    public function prepare(Trip $trip): void
    {
        $user = $trip->getUser();
        $date = $trip->getDate();
        if ($user === null || $date === null) {
            return;
        }

        if ($trip->getVehicle() === VehicleType::RENTAL_CAR && $trip->getRental() === null) {
            $trip->setRental($this->rentalToJoin($user, $date));
        }
        if ($trip->getVehicle() !== VehicleType::RENTAL_CAR) {
            $trip->setRental(null);
        }
        // A rental car has the rental's plate, not the one of the user's default vehicle.
        if (($rental = $trip->getRental()) !== null && $trip->getAssignedVehicle() === null && $rental->getLicensePlate() !== null) {
            $trip->setLicensePlate($rental->getLicensePlate());
        }

        $vehicle = $trip->getAssignedVehicle();
        if ($vehicle !== null && $trip->getOdometerStart() === null && $trip->getId() === null) {
            $start = $this->logbookService->suggestOdometerStart($vehicle, $this->tripRepository->findByVehicle($vehicle), $date);
            if ($start !== null) {
                $trip->setOdometerStart($start);
                if ($trip->getOdometerEnd() === null && $trip->getTotalDistanceKm() > 0) {
                    $trip->setOdometerEnd($start + (int) round($trip->getTotalDistanceKm()));
                }
            }
        }
    }

    /**
     * Not a rental with trips of a closed month: their shares would change. The trip is then listed as one without
     * costs on the overview.
     */
    private function rentalToJoin(User $user, \DateTimeImmutable $date): ?Rental
    {
        $rental = $this->rentalRepository->findCovering($user, $date);

        return $rental !== null && $this->closedAmounts->mayJoin($rental) ? $rental : null;
    }

    /**
     * Links all rental-car trips in the rental period that have no rental yet.
     *
     * @return int number of linked trips
     */
    public function linkRentalTrips(Rental $rental): int
    {
        $user = $rental->getUser();
        if ($user === null || $rental->getStartDate() === null || $rental->getEndDate() === null || !$this->closedAmounts->mayJoin($rental)) {
            return 0;
        }

        // Without the permission trips of closed months stay as they are (saving them would be refused).
        $trips = array_values(array_filter(
            $this->tripRepository->findUnlinkedRentalTrips($user, $rental->getStartDate(), $rental->getEndDate()),
            fn (Trip $trip) => $this->lockService->mayChange($trip)
        ));
        foreach ($trips as $trip) {
            $trip->setRental($rental);
            if ($trip->getAssignedVehicle() === null && $rental->getLicensePlate() !== null) {
                $trip->setLicensePlate($rental->getLicensePlate());
            }
        }

        return \count($trips);
    }

    /**
     * @param Attachment[] $receipts
     */
    private function deleteFiles(array $receipts): void
    {
        foreach ($receipts as $receipt) {
            $this->attachmentStorage->delete($receipt);
        }
    }
}
