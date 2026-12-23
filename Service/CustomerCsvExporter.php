<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Trip;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Trips and their costs grouped by customer.
 */
class CustomerCsvExporter
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    /**
     * @param iterable<array{name: string, trips: list<array{trip: Trip, costs: float}>}> $groups one per customer
     */
    public function export(iterable $groups): string
    {
        $file = new CsvFile();
        $file->add(array_map(fn (string $key) => $this->translator->trans($key), [
            'mileage.place.customer',
            'mileage.trip.project',
            'mileage.trip.date',
            'mileage.trip.start_location',
            'mileage.trip.destination',
            'km',
            'mileage.trip.costs',
            'mileage.trip.comment',
        ]));

        foreach ($groups as $group) {
            foreach ($group['trips'] as ['trip' => $trip, 'costs' => $costs]) {
                $file->add([
                    CsvSafe::cell($group['name']),
                    CsvSafe::cell($trip->getProject()?->getName()),
                    $trip->getDate()?->format('Y-m-d'),
                    CsvSafe::cell($trip->getStartLocation()),
                    CsvSafe::cell($trip->getDestination()),
                    CsvFile::number($trip->getTotalDistanceKm(), 1),
                    CsvFile::number($costs, 2),
                    CsvSafe::cell($trip->getComment()),
                ]);
            }
        }

        return $file->content();
    }
}
