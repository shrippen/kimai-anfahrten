<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Service\CustomerCsvExporter;
use KimaiPlugin\MileageBundle\Service\LogbookCsvExporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * Whole files as written before the exports shared their format ({@see \KimaiPlugin\MileageBundle\Service\CsvFile}).
 */
class CsvExportersTest extends TestCase
{
    private const BOM = "\xEF\xBB\xBF";

    /**
     * @return Trip[] one with odometer and times, one with a distance only
     */
    private function trips(): array
    {
        $user = new User(1);
        $user->setPreferenceValue('timezone', 'Europe/Berlin');
        $utc = new \DateTimeZone('UTC');

        return [
            (new Trip())
                ->setUser($user)
                ->setDate(new \DateTimeImmutable('2026-07-01'))
                ->setDepartureAt(new \DateTimeImmutable('2026-07-01 06:15', $utc))
                ->setArrivalAt(new \DateTimeImmutable('2026-07-01 07:00', $utc))
                ->setPurpose(TripPurpose::BUSINESS)
                ->setStartLocation('@Home')
                ->setDestination('Kunde; "A"')
                ->setDistanceKm(12.5)
                ->setRoundTrip(true)
                ->setOdometerStart(10000)
                ->setOdometerEnd(10042),
            (new Trip())
                ->setUser($user)
                ->setDate(new \DateTimeImmutable('2026-07-02'))
                ->setPurpose(TripPurpose::COMMUTE)
                ->setDistanceKm(1234.56)
                ->setRoundTrip(false)
                ->setComment('+note'),
        ];
    }

    public function testLogbook(): void
    {
        $expected = <<<'CSV'
            mileage.trip.date;mileage.trip.departure;mileage.trip.arrival;mileage.odometer.start;mileage.odometer.end;km;mileage.trip.purpose;mileage.trip.start_location;mileage.trip.destination;mileage.logbook.reason;mileage.logbook.partner
            2026-07-01;08:15;09:00;10000;10042;42,0;mileage.trip.purpose.business;'@Home;"Kunde; ""A""";;
            2026-07-02;;;;;2469,1;mileage.trip.purpose.commute;;;'+note;

            CSV;

        self::assertSame(self::BOM . $expected, (new LogbookCsvExporter(new IdentityTranslator()))->export($this->trips()));
    }

    public function testCustomers(): void
    {
        [$first, $second] = $this->trips();
        $groups = [['name' => '=Acme; "X"', 'trips' => [['trip' => $first, 'costs' => 7.5], ['trip' => $second, 'costs' => 1234.567]]]];
        $expected = <<<'CSV'
            mileage.place.customer;mileage.trip.project;mileage.trip.date;mileage.trip.start_location;mileage.trip.destination;km;mileage.trip.costs;mileage.trip.comment
            "'=Acme; ""X""";;2026-07-01;'@Home;"Kunde; ""A""";25,0;7,50;
            "'=Acme; ""X""";;2026-07-02;;;2469,1;1234,57;'+note

            CSV;

        self::assertSame(self::BOM . $expected, (new CustomerCsvExporter(new IdentityTranslator()))->export($groups));
    }
}
