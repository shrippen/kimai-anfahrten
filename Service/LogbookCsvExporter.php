<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Trip;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The logbook of one vehicle for the tax office.
 */
class LogbookCsvExporter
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
            'mileage.odometer.start',
            'mileage.odometer.end',
            'km',
            'mileage.trip.purpose',
            'mileage.trip.start_location',
            'mileage.trip.destination',
            'mileage.logbook.reason',
            'mileage.logbook.partner',
        ]));

        foreach ($trips as $trip) {
            $file->add([
                $trip->getDate()?->format('Y-m-d'),
                CsvFile::time($trip, $trip->getDepartureAt()),
                CsvFile::time($trip, $trip->getArrivalAt()),
                $trip->getOdometerStart(),
                $trip->getOdometerEnd(),
                CsvFile::number($this->kilometres($trip), 1),
                $this->translator->trans($trip->getPurpose()->label()),
                CsvSafe::cell($trip->getStartLocation()),
                CsvSafe::cell($trip->getDestination()),
                CsvSafe::cell($trip->getComment() ?? $trip->getProject()?->getName()),
                CsvSafe::cell($trip->getProject()?->getCustomer()?->getName()),
            ]);
        }

        return $file->content();
    }

    /**
     * The odometer counts; without both readings the distance of the trip.
     */
    private function kilometres(Trip $trip): float
    {
        $start = $trip->getOdometerStart();
        $end = $trip->getOdometerEnd();

        return $start !== null && $end !== null ? $end - $start : $trip->getTotalDistanceKm();
    }
}
