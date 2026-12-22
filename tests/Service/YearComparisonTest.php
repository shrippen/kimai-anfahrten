<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Configuration\SystemConfiguration;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\TaxProfile;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\VehicleType;
use KimaiPlugin\MileageBundle\Service\FamilyTripCalculator;
use KimaiPlugin\MileageBundle\Service\MealAllowanceCalculator;
use KimaiPlugin\MileageBundle\Service\MileageConfiguration;
use KimaiPlugin\MileageBundle\Service\RentalCostAllocator;
use KimaiPlugin\MileageBundle\Service\TaxCalculator;
use KimaiPlugin\MileageBundle\Service\TaxRateSchedule;
use KimaiPlugin\MileageBundle\Service\YearComparison;
use PHPUnit\Framework\TestCase;

class YearComparisonTest extends TestCase
{
    private function trip(string $date, float $km, TripPurpose $purpose): Trip
    {
        return (new Trip())->setDate(new \DateTimeImmutable($date))->setPurpose($purpose)->setDistanceKm($km)->setVehicle(VehicleType::OWN_CAR);
    }

    public function testValuesAreThoseOfEachYearsReport(): void
    {
        $calculator = new TaxCalculator(new TaxRateSchedule(new MileageConfiguration(new SystemConfiguration([]))), new RentalCostAllocator(), new MealAllowanceCalculator(), new FamilyTripCalculator());
        $previous = $calculator->summarize([$this->trip('2025-03-03', 30, TripPurpose::COMMUTE), $this->trip('2025-04-01', 100, TripPurpose::BUSINESS)], 2025, TaxProfile::EMPLOYEE);
        $current = $calculator->summarize([$this->trip('2026-03-02', 30, TripPurpose::COMMUTE)], 2026, TaxProfile::EMPLOYEE);

        $rows = array_column((new YearComparison())->rows($current, $previous), null, 'key');

        // each year with its own rates: 2025 20 × 0.30 + 10 × 0.38, 2026 30 × 0.38
        self::assertSame(['key' => 'commute', 'unit' => 'money', 'current' => 11.4, 'previous' => 9.8, 'change' => 1.6, 'uncounted' => false], $rows['commute']);
        self::assertSame(['key' => 'business_km', 'unit' => 'km', 'current' => 0.0, 'previous' => 100.0, 'change' => -100.0, 'uncounted' => false], $rows['business_km']);
        self::assertSame($previous['total'], $rows['total']['previous']);
        self::assertSame($current['total'], $rows['total']['current']);
        self::assertArrayNotHasKey('meals', $rows);
        self::assertArrayNotHasKey('family', $rows);
    }

    public function testFamilyTripsOfAnUncountedYearAreMarked(): void
    {
        $calculator = new TaxCalculator(new TaxRateSchedule(new MileageConfiguration(new SystemConfiguration([]))), new RentalCostAllocator(), new MealAllowanceCalculator(), new FamilyTripCalculator());
        $year = fn (int $year) => $calculator->summarize([$this->trip("$year-03-06", 300, TripPurpose::FAMILY)], $year, TaxProfile::EMPLOYEE);

        $rows = array_column((new YearComparison())->rows($year(2026), $year(2025)), null, 'key');

        self::assertSame([0.0, true], [$rows['family_km']['previous'], $rows['family_km']['uncounted']]);
        self::assertTrue($rows['family']['uncounted']);
        self::assertFalse($rows['total']['uncounted']);
    }

    public function testKmPerMonthWithoutPrivateTrips(): void
    {
        $months = (new YearComparison())->kmPerMonth([
            $this->trip('2026-01-05', 10, TripPurpose::COMMUTE),
            $this->trip('2026-01-06', 50.5, TripPurpose::BUSINESS),
            $this->trip('2026-01-07', 99, TripPurpose::PRIVATE),
            $this->trip('2026-12-31', 7, TripPurpose::BUSINESS),
        ]);

        self::assertSame([70.5, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 7.0], $months);
    }
}
