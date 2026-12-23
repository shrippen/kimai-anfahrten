<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Configuration\SystemConfiguration;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\VehicleType;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\TripSuggestionRepository;
use KimaiPlugin\MileageBundle\Service\MileageConfiguration;
use KimaiPlugin\MileageBundle\Service\PlausibilityChecker;
use PHPUnit\Framework\TestCase;

class PlausibilityCheckerTest extends TestCase
{
    public function testAWayBackWithoutAWayHome(): void
    {
        $trip = static fn (string $date, TripPurpose $purpose) => (new Trip())->setDate(new \DateTimeImmutable($date))->setPurpose($purpose);
        $home = TripPurpose::FAMILY;
        $back = TripPurpose::FAMILY_BACK;
        $dates = fn (array $trips) => array_column($this->checker()->evaluate(new User(1), 2026, $trips, [], []), 'dates', 'key')['mileage.plausibility.family_home_missing'] ?? null;

        // three ways home, four ways back
        self::assertSame(['2026-03-22'], $dates([
            $trip('2026-03-29', $back), $trip('2026-03-06', $home), $trip('2026-03-08', $back), $trip('2026-03-13', $home),
            $trip('2026-03-15', $back), $trip('2026-03-22', $back), $trip('2026-03-27', $home),
        ]));
        // back from Christmas: the way home is in the year before
        self::assertNull($dates([$trip('2026-01-06', $back), $trip('2026-01-16', $home), $trip('2026-01-18', $back)]));
        self::assertSame(['2026-01-18'], $dates([$trip('2026-01-06', $back), $trip('2026-01-18', $back)]));
        self::assertSame(['2026-02-01'], $dates([$trip('2026-02-01', $back)]));
        // entered as there and back in one, or home and back on one day
        self::assertNull($dates([$trip('2026-03-06', $home), $trip('2026-03-13', $home), $trip('2026-03-20', $back), $trip('2026-03-20', $home)]));
    }

    public function testARentalOverNewYearIsNamed(): void
    {
        $trip = static fn (string $date, TripPurpose $purpose, Rental $rental) => (new Trip())->setDate(new \DateTimeImmutable($date))->setPurpose($purpose)->setVehicle(VehicleType::RENTAL_CAR)->setRental($rental);
        $rental = static fn (string $start, string $end) => (new Rental())->setStartDate(new \DateTimeImmutable($start))->setEndDate(new \DateTimeImmutable($end));
        $over = $rental('2025-12-30', '2026-01-02');
        $trips = [
            $trip('2026-01-01', TripPurpose::BUSINESS, $over), $trip('2026-01-02', TripPurpose::BUSINESS, $over),
            $trip('2026-02-02', TripPurpose::BUSINESS, $rental('2026-02-01', '2026-02-03')),
            $trip('2026-12-31', TripPurpose::PRIVATE, $rental('2026-12-31', '2027-01-02')),
            $trip('2026-12-31', TripPurpose::BUSINESS, $rental('2027-01-01', '2027-01-03')),
        ];
        $findings = array_column($this->checker()->evaluate(new User(1), 2026, $trips, [], []), null, 'key');

        self::assertSame(['level' => 'info', 'key' => 'mileage.plausibility.rental_over_new_year', 'count' => 2, 'dates' => ['2025-12-30', '2027-01-01']], $findings['mileage.plausibility.rental_over_new_year'] ?? null);
    }

    private function checker(): PlausibilityChecker
    {
        return new PlausibilityChecker(
            $this->createMock(EntityManagerInterface::class),
            new MileageConfiguration(new SystemConfiguration()),
            $this->createMock(MonthLockRepository::class),
            $this->createMock(TripSuggestionRepository::class),
        );
    }

    public function testFindings(): void
    {
        $user = new User(1);
        $user->setPreferenceValue(MileageConfiguration::PREF_COMMUTE_KM, '20');

        $commute = static fn (string $date, float $km = 20) => (new Trip())->setDate(new \DateTimeImmutable($date))->setPurpose(TripPurpose::COMMUTE)->setDistanceKm($km);
        $trips = [
            $commute('2026-03-02'),
            $commute('2026-03-02'),            // twice
            $commute('2026-03-03', 35),        // other distance, no timesheet
            $commute('2026-03-07'),            // Saturday
            $commute('2026-03-09'),            // on vacation
            (new Trip())->setDate(new \DateTimeImmutable('2026-03-10'))->setPurpose(TripPurpose::BUSINESS)->setVehicle(VehicleType::RENTAL_CAR),
        ];
        $workdays = ['2026-03-02' => true, '2026-03-07' => true, '2026-03-09' => true];
        $absences = ['2026-03-09' => true];

        $checker = $this->checker();
        $findings = array_column($checker->evaluate($user, 2026, $trips, $workdays, $absences), null, 'key');

        self::assertSame(1, $findings['mileage.plausibility.more_commutes_than_workdays']['count']);
        self::assertSame(['2026-03-03'], $findings['mileage.plausibility.commute_without_timesheet']['dates']);
        self::assertSame('danger', $findings['mileage.plausibility.commute_on_absence']['level']);
        self::assertSame(['2026-03-09'], $findings['mileage.plausibility.commute_on_absence']['dates']);
        self::assertSame(['2026-03-07'], $findings['mileage.plausibility.commute_on_weekend']['dates']);
        self::assertSame(['2026-03-02'], $findings['mileage.plausibility.multiple_commutes']['dates']);
        self::assertSame(['2026-03-03'], $findings['mileage.plausibility.commute_distance_deviates']['dates']);
        self::assertSame(['2026-03-10'], $findings['mileage.plausibility.rental_without_costs']['dates']);
        self::assertSame(['2026-03-10'], $findings['mileage.plausibility.business_without_purpose']['dates']);
        self::assertArrayNotHasKey('mileage.plausibility.no_absence_data', $findings);

        $withoutHoliday = array_column($checker->evaluate($user, 2026, [], [], null), 'key');
        self::assertContains('mileage.plausibility.no_absence_data', $withoutHoliday);
    }
}
