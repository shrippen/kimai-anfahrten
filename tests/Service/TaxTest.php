<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Configuration\SystemConfiguration;
use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Enum\PrivateUseMethod;
use KimaiPlugin\MileageBundle\Enum\ProvidedMeal;
use KimaiPlugin\MileageBundle\Enum\TaxProfile;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Enum\VehicleType;
use KimaiPlugin\MileageBundle\Service\FamilyTripCalculator;
use KimaiPlugin\MileageBundle\Service\MealAllowanceCalculator;
use KimaiPlugin\MileageBundle\Service\MileageConfiguration;
use KimaiPlugin\MileageBundle\Service\RentalCostAllocator;
use KimaiPlugin\MileageBundle\Service\TaxCalculator;
use KimaiPlugin\MileageBundle\Service\TaxRateSchedule;
use PHPUnit\Framework\TestCase;

class TaxTest extends TestCase
{
    /**
     * @param array<string, string|int|float|bool|null> $settings
     */
    private function schedule(array $settings = []): TaxRateSchedule
    {
        return new TaxRateSchedule(new MileageConfiguration(new SystemConfiguration($settings)));
    }

    private function calculator(array $settings = []): TaxCalculator
    {
        return new TaxCalculator($this->schedule($settings), new RentalCostAllocator(), new MealAllowanceCalculator(), new FamilyTripCalculator());
    }

    private function commute(string $date, float $km, VehicleType $vehicle = VehicleType::OWN_CAR): Trip
    {
        return (new Trip())->setDate(new \DateTimeImmutable($date))->setPurpose(TripPurpose::COMMUTE)->setDistanceKm($km)->setVehicle($vehicle);
    }

    public function testCommuteRatesPerYear(): void
    {
        $schedule = $this->schedule();

        // 2025: 20 km × 0.30 + 15 km × 0.38
        self::assertEqualsWithDelta(11.70, $schedule->forYear(2025)->commuteAmount(35.9), 0.001);
        // 2021: 20 × 0.30 + 15 × 0.35
        self::assertEqualsWithDelta(11.25, $schedule->forYear(2021)->commuteAmount(35), 0.001);
        // 2026: 35 × 0.38 from the first km
        self::assertEqualsWithDelta(13.30, $schedule->forYear(2026)->commuteAmount(35), 0.001);
        // 2027: unchanged
        self::assertEqualsWithDelta(13.30, $schedule->forYear(2027)->commuteAmount(35), 0.001);
        // years outside the table use the nearest known year
        self::assertSame(0.38, $schedule->forYear(2031)->commuteRate);
        self::assertSame(0.30, $schedule->forYear(2015)->commuteRateFrom21);
    }

    private function family(string $date, float $km, VehicleType $vehicle = VehicleType::OWN_CAR): Trip
    {
        return $this->commute($date, $km, $vehicle)->setPurpose(TripPurpose::FAMILY);
    }

    public function testOneFamilyTripAWeek(): void
    {
        $trips = [
            $this->family('2026-03-06', 300.9),
            $this->family('2026-03-08', 310), // same week, the longer one counts
            $this->family('2026-03-13', 300, VehicleType::PUBLIC_TRANSPORT),
            $this->family('2026-03-20', 300, VehicleType::COMPANY_CAR),
        ];

        $employee = $this->calculator()->summarize($trips, 2026, TaxProfile::EMPLOYEE);
        // (310 + 300) km × 0.38; nothing with the employer's car
        self::assertSame(['trips' => 4, 'weeks' => 2, 'km' => 610.0, 'amount' => 231.8, 'extra' => ['2026-03-06'], 'back' => 0, 'provided' => 1, 'business_asset' => 0, 'proven' => true], $employee['family']);
        self::assertSame(231.8, $employee['total']);
        self::assertSame(0, $employee['commute']['days']);
        self::assertSame(1210.9, $employee['total_km']);

        self::assertSame(3, $this->calculator()->summarize($trips, 2026)['family']['weeks']);
    }

    /**
     * Detected trips are entries of one way each.
     *
     * @return iterable<string, array{list<array{string, string, string}>, int, int}>
     */
    public static function familyWays(): iterable
    {
        $home = static fn (string $day) => [$day, 'flat', 'family'];
        $back = static fn (string $day) => [$day, 'family', 'flat'];

        // [day, from, to] => weeks that count, ways back
        yield 'back on Monday of the next week' => [[$home('2026-03-06'), $back('2026-03-09')], 1, 1];
        yield 'two weekends' => [[$home('2026-03-06'), $back('2026-03-09'), $home('2026-03-13'), $back('2026-03-16')], 2, 2];
        yield 'entered in another order' => [[$back('2026-03-16'), $home('2026-03-13'), $back('2026-03-09'), $home('2026-03-06')], 2, 2];
        yield 'a way home was not detected' => [[$home('2026-03-06'), $back('2026-03-08'), $back('2026-03-15'), $home('2026-03-20')], 3, 1];
        yield 'the first way home was not detected' => [[$back('2026-03-08'), $home('2026-03-13'), $back('2026-03-15'), $home('2026-03-20')], 3, 1];
        yield 'mostly ways back were detected' => [[$home('2026-03-06'), $back('2026-03-08'), $back('2026-03-15'), $back('2026-03-22')], 3, 1];
        yield 'the year starts with a way back' => [[$back('2026-01-04'), $home('2026-01-09'), $back('2026-01-11'), $home('2026-01-16'), $back('2026-01-18')], 3, 2];
        yield 'back from elsewhere' => [[$home('2026-03-06'), ['2026-03-09', 'grandparents', 'flat']], 1, 1];
        yield 'without places' => [[['2026-03-06', '', ''], ['2026-03-13', '', '']], 2, 0];
    }

    /**
     * @dataProvider familyWays
     *
     * @param list<array{string, string, string}> $ways
     */
    public function testWaysBackDoNotCountAgain(array $ways, int $weeks, int $back): void
    {
        $trips = array_map(fn (array $way) => $this->family($way[0], 300)->setStartLocation($way[1])->setDestination($way[2]), $ways);

        $family = $this->calculator()->summarize($trips, 2026, TaxProfile::EMPLOYEE)['family'];

        self::assertSame([$weeks, $back, $weeks * 114.0], [$family['weeks'], $family['back'], $family['amount']]);
    }

    public function testFamilyTripsHaveNoAnnualCap(): void
    {
        $trips = [];
        for ($week = 0; $week < 40; $week++) {
            $trips[] = $this->family((new \DateTimeImmutable('2026-01-09'))->modify("+$week weeks")->format('Y-m-d'), 500, VehicleType::PUBLIC_TRANSPORT);
        }

        self::assertSame(7600.0, $this->calculator()->summarize($trips, 2026, TaxProfile::EMPLOYEE)['total']);
    }

    public function testFamilyTripsBefore2026AreNotCounted(): void
    {
        $family = $this->calculator()->summarize([$this->family('2025-03-07', 300)], 2025, TaxProfile::EMPLOYEE)['family'];

        self::assertSame([1, 0, 0.0, false], [$family['trips'], $family['weeks'], $family['amount'], $family['proven']]);
    }

    public function testFamilyTripsWithACarOfTheBusiness(): void
    {
        $car = (new Vehicle())->setType(VehicleType::OWN_CAR)->setBusinessAsset(true)->setPrivateUse(PrivateUseMethod::ONE_PERCENT)->setListPrice(60000);
        $trips = [$this->family('2026-03-06', 300)->setAssignedVehicle($car), $this->family('2026-03-07', 300)->setAssignedVehicle($car)];

        $summary = $this->calculator()->summarize($trips, 2026);
        // 60000 € × 0.002 % × 600 km = 720 €, minus one trip of 300 × 0.38 = 114 €
        self::assertSame(606.0, $summary['private_use'][0]['family_addition']);
        self::assertNull($summary['private_use'][0]['commute_addition']);
        // that already contains the allowance, so it must not be deducted a second time
        self::assertSame([1, 1, 0.0], [$summary['family']['weeks'], $summary['family']['business_asset'], $summary['family']['amount']]);
        self::assertSame(0.0, $summary['total']);
    }

    public function testOneFamilyTripAWeekWithTwoCarsOfTheBusiness(): void
    {
        $car = static fn () => (new Vehicle())->setType(VehicleType::OWN_CAR)->setBusinessAsset(true)->setPrivateUse(PrivateUseMethod::ONE_PERCENT)->setListPrice(60000);
        $trips = [$this->family('2026-03-06', 300)->setAssignedVehicle($car()), $this->family('2026-03-08', 300)->setAssignedVehicle($car())];

        $additions = array_column($this->calculator()->summarize($trips, 2026)['private_use'], 'family_addition');
        // 360 € each, the allowance of the week only once
        self::assertSame([246.0, 360.0], $additions);
    }

    public function testCommuteOverrideFromSettings(): void
    {
        $rates = $this->schedule(['mileage.rate_commute' => '0.42'])->forYear(2024);

        self::assertSame(0.42, $rates->commuteRate);
        self::assertSame(0.42, $rates->commuteRateFrom21);
    }

    public function testCommuteOncePerDayAndCap(): void
    {
        $trips = [$this->commute('2026-01-05', 20.7), $this->commute('2026-01-05', 10), $this->commute('2026-01-06', 20)];

        $summary = $this->calculator()->summarize($trips, 2026);

        self::assertSame(2, $summary['commute']['days']);
        self::assertSame(40.0, $summary['commute']['km']);
        self::assertEqualsWithDelta(15.20, $summary['commute']['amount'], 0.001);

        // 250 days × 60 km by train = 5,700 € → capped at 4,500 €
        $train = [];
        for ($i = 0; $i < 250; $i++) {
            $train[] = $this->commute('2026-01-01 +' . $i . ' days', 60, VehicleType::PUBLIC_TRANSPORT);
        }
        $summary = $this->calculator()->summarize($train, 2026);
        self::assertTrue($summary['commute']['capped']);
        self::assertSame(4500.0, $summary['commute']['amount']);
    }

    public function testBusinessTripsForSelfEmployed(): void
    {
        $asset = (new Vehicle())->setType(VehicleType::OWN_CAR)->setBusinessAsset(true);
        $rental = (new Rental())->setRentalCosts(90)->setFuelCosts(30);
        $trips = [
            // private car: 0.30 €/km + parking
            (new Trip())->setDate(new \DateTimeImmutable('2026-02-02'))->setPurpose(TripPurpose::BUSINESS)->setDistanceKm(50)->setRoundTrip(true)->setCosts(4.5),
            // business asset car: nothing (costs are in the bookkeeping)
            (new Trip())->setDate(new \DateTimeImmutable('2026-02-03'))->setPurpose(TripPurpose::BUSINESS)->setDistanceKm(80)->setAssignedVehicle($asset),
            // rental: 3/4 of 120 € for the business trip
            (new Trip())->setDate(new \DateTimeImmutable('2026-02-04'))->setPurpose(TripPurpose::BUSINESS)->setVehicle(VehicleType::RENTAL_CAR)->setDistanceKm(300)->setRental($rental),
            (new Trip())->setDate(new \DateTimeImmutable('2026-02-05'))->setPurpose(TripPurpose::PRIVATE)->setVehicle(VehicleType::RENTAL_CAR)->setDistanceKm(100)->setRental($rental),
        ];

        $summary = $this->calculator()->summarize($trips, 2026, TaxProfile::SELF_EMPLOYED);

        self::assertSame(34.5, $summary['business']['own_car']['amount']);
        self::assertSame(0.0, $summary['business']['own_car_asset']['amount']);
        self::assertSame(90.0, $summary['business']['rental_car']['amount']);
        self::assertSame(124.5, $summary['business_total']);
    }

    public function testCompanyCarDiffersByProfile(): void
    {
        $trip = (new Trip())->setDate(new \DateTimeImmutable('2026-02-02'))->setPurpose(TripPurpose::BUSINESS)->setDistanceKm(100)->setVehicle(VehicleType::COMPANY_CAR)->setCosts(12);

        self::assertSame(0.0, $this->calculator()->summarize([$trip], 2026, TaxProfile::EMPLOYEE)['business_total']);
        self::assertSame(12.0, $this->calculator()->summarize([$trip], 2026, TaxProfile::SELF_EMPLOYED)['business_total']);
    }

    public function testOnePercentRuleWithCommuteAddition(): void
    {
        $vehicle = (new Vehicle())->setType(VehicleType::OWN_CAR)->setBusinessAsset(true)
            ->setPrivateUse(PrivateUseMethod::ONE_PERCENT)->setListPrice(45_678.90)
            ->setValidFrom(new \DateTimeImmutable('2026-04-15'));
        $trips = [];
        foreach (['2026-05-04', '2026-05-05'] as $date) {
            $trips[] = $this->commute($date, 15)->setAssignedVehicle($vehicle);
        }
        $trips[] = (new Trip())->setDate(new \DateTimeImmutable('2026-06-06'))->setPurpose(TripPurpose::PRIVATE)->setDistanceKm(70)->setAssignedVehicle($vehicle);

        $use = $this->calculator()->summarize($trips, 2026, TaxProfile::SELF_EMPLOYED)['private_use'][0];

        // April–December = 9 months; list price rounded down to 45,600 €
        self::assertSame(9, $use['months']);
        self::assertSame(4104.0, $use['one_percent']);
        // 45,600 × 0.03 % × 15 km × 9 − 2 × 15 × 0.38 = 1,846.80 − 11.40
        self::assertSame(1835.4, $use['commute_addition']);
        self::assertSame(53.85, $use['private_share']);
    }

    public function testElectricCarQuarterBase(): void
    {
        $vehicle = (new Vehicle())->setBusinessAsset(true)->setPrivateUse(PrivateUseMethod::ONE_PERCENT)->setListPrice(60_000)->setListPriceFactor(0.25);
        $trip = (new Trip())->setDate(new \DateTimeImmutable('2026-01-02'))->setPurpose(TripPurpose::PRIVATE)->setDistanceKm(10)->setAssignedVehicle($vehicle);

        // 15,000 × 1 % × 12
        self::assertSame(1800.0, $this->calculator()->summarize([$trip], 2026)['private_use'][0]['one_percent']);
    }

    public function testNoPrivateUseForEmployees(): void
    {
        $vehicle = (new Vehicle())->setBusinessAsset(true)->setPrivateUse(PrivateUseMethod::ONE_PERCENT)->setListPrice(30_000);
        $trip = (new Trip())->setDate(new \DateTimeImmutable('2026-01-02'))->setPurpose(TripPurpose::PRIVATE)->setAssignedVehicle($vehicle);

        self::assertSame([], $this->calculator()->summarize([$trip], 2026, TaxProfile::EMPLOYEE)['private_use']);
    }

    public function testProvidedMealsCutOnlyForEmployees(): void
    {
        $tz = new \DateTimeZone('Europe/Berlin');
        $trips = [];
        $meals = [];
        foreach (['2026-03-02', '2026-03-03', '2026-03-04'] as $day) {
            $trips[] = (new Trip())->setUser(new User(1))->setDate(new \DateTimeImmutable($day))->setPurpose(TripPurpose::BUSINESS)->setDistanceKm(0)
                ->setDepartureAt(new \DateTimeImmutable($day . ' 07:00', $tz))->setArrivalAt(new \DateTimeImmutable($day . ' 17:30', $tz));
            $meals[$day] = [ProvidedMeal::BREAKFAST];
        }

        // 3 days of 14 €, breakfast takes 5.60 € each; exact values, the API passes them on
        $employee = $this->calculator()->summarize($trips, 2026, TaxProfile::EMPLOYEE, $tz, null, $meals)['meals'];
        self::assertSame([16.8, 25.2], [$employee['cut'], $employee['amount']]);
        $selfEmployed = $this->calculator()->summarize($trips, 2026, TaxProfile::SELF_EMPLOYED, $tz, null, $meals)['meals'];
        self::assertSame([0.0, 42.0], [$selfEmployed['cut'], $selfEmployed['amount']]);
    }

    public function testTotalIncludesMeals(): void
    {
        $tz = new \DateTimeZone('Europe/Berlin');
        $trip = (new Trip())->setUser(new User(1))->setDate(new \DateTimeImmutable('2026-03-02'))->setPurpose(TripPurpose::BUSINESS)->setDistanceKm(100)
            ->setDepartureAt(new \DateTimeImmutable('2026-03-02 07:00', $tz))->setArrivalAt(new \DateTimeImmutable('2026-03-02 17:30', $tz));

        $summary = $this->calculator()->summarize([$trip], 2026, TaxProfile::SELF_EMPLOYED, $tz);

        self::assertSame(14.0, $summary['meals']['amount']);
        self::assertSame(30.0 + 14.0, $summary['total']);
    }
}
