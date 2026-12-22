<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Trip;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * All trips of a user, one line each.
 */
class TripCsvExporter
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * @param Trip[] $trips
     */
    public function export(array $trips): string
    {
        $file = new CsvFile();
        $file->add(array_map(fn (string $key) => $this->translator->trans($key), [
            'mileage.trip.date',
            'mileage.trip.departure',
            'mileage.trip.arrival',
            'mileage.trip.purpose',
            'mileage.trip.vehicle',
            'mileage.trip.license_plate',
            'mileage.trip.start_location',
            'mileage.trip.destination',
            'mileage.trip.distance',
            'mileage.trip.round_trip',
            'mileage.trip.total_distance',
            'mileage.trip.costs',
            'mileage.trip.project',
            'mileage.trip.comment',
            'mileage.trip.source',
        ]));

        foreach ($trips as $trip) {
            $file->add([
                $trip->getDate()?->format('Y-m-d'),
                CsvFile::time($trip, $trip->getDepartureAt()),
                CsvFile::time($trip, $trip->getArrivalAt()),
                $this->translator->trans($trip->getPurpose()->label()),
                $this->translator->trans($trip->getVehicle()->label()),
                CsvSafe::cell($trip->getLicensePlate()),
                CsvSafe::cell($trip->getStartLocation()),
                CsvSafe::cell($trip->getDestination()),
                CsvFile::number($trip->getDistanceKm(), 2),
                $trip->isRoundTrip() ? 'x' : '',
                CsvFile::number($trip->getTotalDistanceKm(), 2),
                $trip->getCosts() !== null ? CsvFile::number($trip->getCosts(), 2) : '',
                CsvSafe::cell($trip->getProject()?->getName()),
                CsvSafe::cell($trip->getComment()),
                $this->translator->trans($trip->getSource()->label()),
            ]);
        }

        return $file->content();
    }
}
