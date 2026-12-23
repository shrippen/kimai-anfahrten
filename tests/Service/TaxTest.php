<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Configuration\SystemConfiguration;
use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Rental;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\Vehicle;
use KimaiPlugin\MileageBundle\Enum\OvernightCheck;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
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

    public function testARentalOverNewYearCountsOnce(): void
    {
        $rental = (new Rental())->setStartDate(new \DateTimeImmutable('2025-12-30'))->setEndDate(new \DateTimeImmutable('2026-01-02'))->setRentalCosts(300);
        $trip = static fn (string $date, float $km) => (new Trip())->setDate(new \DateTimeImmutable($date))->setPurpose(TripPurpose::BUSINESS)->setVehicle(VehicleType::RENTAL_CAR)->setDistanceKm($km)->setRental($rental);
        $before = $trip('2025-12-30', 100);
        $after = $trip('2026-01-02', 200);

        $old = $this->calculator()->summarize([$before], 2025, rentalTrips: [$before, $after]);
        $new = $this->calculator()->summarize([$after], 2026, rentalTrips: [$before, $after]);

        self::assertSame([100.0, ['rental' => 200.0]], [$old['total'], $old['corrections']]);
        self::assertSame([200.0, ['rental' => 100.0]], [$new['total'], $new['corrections']]);

        // the bookkeeping has the costs of a business asset, so nothing was too high
        $asset = (new Vehicle())->setType(VehicleType::RENTAL_CAR)->setBusinessAsset(true);
        self::assertSame([], $this->calculator()->summarize([$before->setAssignedVehicle($asset)], 2025, rentalTrips: [$before, $after])['corrections']);
        self::assertSame(['rental' => 200.0], $this->calculator()->summarize([$before], 2025, TaxProfile::EMPLOYEE, rentalTrips: [$before, $after])['corrections']);
    }

    public function testAFlightToWorkHasNoAllowance(): void
    {
        // 500 km on Monday; on Tuesday a flight and a drive of 20 km
        $trips = [$this->commute('2025-03-03', 500, VehicleType::OTHER), $this->commute('2025-03-04', 500, VehicleType::OTHER), $this->commute('2025-03-04', 20)];

        $summary = $this->calculator()->summarize($trips, 2025, TaxProfile::EMPLOYEE);

        self::assertSame([6.0, 1, 2], [$summary['total'], $summary['commute']['days'], $summary['commute']['other']]);
        // 2 × (20 × 0.30 + 480 × 0.38) = 376.80 € until version 0.11.0
        self::assertSame(['flight' => 370.8], $summary['corrections']);

        // no report of 2027 was made with that version
        self::assertSame([], $this->calculator()->summarize([$this->commute('2027-03-03', 500, VehicleType::OTHER)], 2027)['corrections']);

        // a vehicle of the user is no flight, e.g. a camper van
        $van = $this->commute('2025-03-03', 20)->setAssignedVehicle((new Vehicle())->setType(VehicleType::OTHER));
        self::assertSame([6.0, []], [$this->calculator()->summarize([$van], 2025)['total'], $this->calculator()->summarize([$van], 2025)['corrections']]);
    }

    public function testTheOnePercentRuleCountsTheAllowanceOnce(): void
    {
        $car = (new Vehicle())->setType(VehicleType::OWN_CAR)->setBusinessAsset(true)->setPrivateUse(PrivateUseMethod::ONE_PERCENT)->setListPrice(40000);
        $trips = [];
        for ($day = 0; $day < 220; $day++) {
            $trips[] = $this->commute((new \DateTimeImmutable('2025-01-01'))->modify("+$day days")->format('Y-m-d'), 20)->setAssignedVehicle($car);
        }

        $summary = $this->calculator()->summarize($trips, 2025);
        // 40000 € × 0.03 % × 20 km × 12 = 2880 €, minus 220 × 6 € = 1320 €: the allowance is in there
        self::assertSame([1560.0, 0.0, 1320.0], [$summary['private_use'][0]['commute_addition'], $summary['total'], $summary['commute']['one_percent']]);
        self::assertSame(['one_percent' => 1320.0], $summary['corrections']);

        // with a logbook the report nets nothing, so the allowance stays
        $car->setPrivateUse(PrivateUseMethod::LOGBOOK);
        self::assertSame([1320.0, []], [$this->calculator()->summarize($trips, 2025)['total'], $this->calculator()->summarize($trips, 2025)['corrections']]);
    }

    public function testOneMonthIsNettedWithTheRateOfOneMonth(): void
    {
        // electric car: 40000 € × 0.25 × 0.03 % × 20 km = 60 € a month
        $car = (new Vehicle())->setType(VehicleType::OWN_CAR)->setBusinessAsset(true)->setPrivateUse(PrivateUseMethod::ONE_PERCENT)->setListPrice(40000)->setListPriceFactor(0.25);
        $year = [];
        $months = 0.0;
        for ($month = 1; $month <= 12; $month++) {
            $trips = array_map(fn (int $day) => $this->commute(\sprintf('2025-%02d-%02d', $month, $day), 20)->setAssignedVehicle($car), range(1, 18));
            array_push($year, ...$trips);
            $months += $this->calculator()->summarize($trips, 2025, month: $month)['total'];
        }

        // 18 × 6 € - 60 € = 48 € a month
        self::assertSame([576.0, 576.0], [$this->calculator()->summarize($year, 2025)['total'], $months]);
    }

    public function testOnlyTheAllowanceOfTheOnePercentCarIsNetted(): void
    {
        $car = (new Vehicle())->setType(VehicleType::OWN_CAR)->setBusinessAsset(true)->setPrivateUse(PrivateUseMethod::ONE_PERCENT)->setListPrice(40000);
        $byCar = $this->commute('2025-03-03', 20)->setAssignedVehicle($car);

        // the same day by train with a ticket of 60 €: the tickets of the year count, less the 6 € of the car
        $trips = [$byCar, $this->commute('2025-03-03', 20, VehicleType::PUBLIC_TRANSPORT)->setCosts(60.0), $this->commute('2025-03-04', 20, VehicleType::PUBLIC_TRANSPORT)];
        $summary = $this->calculator()->summarize($trips, 2025);
        self::assertSame([['one_percent' => 6.0], 60.0], [$summary['corrections'], $summary['commute']['public_transport_costs']]);

        // 50 km with another car on the same day: 17.40 € - 6 €
        self::assertSame(11.4, $this->calculator()->summarize([$byCar, $this->commute('2025-03-03', 50)], 2025)['commute']['amount']);

        // 100 € × 0.03 % × 20 km × 12 = 7.20 €: of two days (12 €) only that much was netted
        $car->setListPrice(100);
        $summary = $this->calculator()->summarize([$byCar, $this->commute('2025-03-04', 20)->setAssignedVehicle($car)], 2025);
        self::assertSame([0.0, 4.8, ['one_percent' => 7.2]], [$summary['private_use'][0]['commute_addition'], $summary['commute']['amount'], $summary['corrections']]);
    }

    private function journey(string $day, int $from, int $to, string $start, string $destination): Trip
    {
        return $this->commute($day, 100)->setPurpose(TripPurpose::BUSINESS)->setUser(new User(1))->setStartLocation($start)->setDestination($destination)
            ->setDepartureAt(new \DateTimeImmutable("$day $from:00 UTC"))->setArrivalAt(new \DateTimeImmutable("$day $to:00 UTC"));
    }

    /**
     * Nights nobody could confirm do not count, but they are still days at the same place: without them the three months
     * would start later and the year would be too high.
     */
    public function testASilentServerDoesNotMoveTheThreeMonths(): void
    {
        $home = (new Place())->setName('Daheim')->setType(PlaceType::HOME);
        $trips = [];
        for ($week = 0, $monday = new \DateTimeImmutable('2025-01-06'); $week < 27; ++$week, $monday = $monday->modify('+7 days')) {
            // 14 weeks with a night there, then 13 weeks with three days of 12 hours each
            foreach ($week < 14 ? [0, 1] : [0, 1, 2] as $offset) {
                $day = $monday->modify("+$offset days")->format('Y-m-d');
                if ($week >= 14 || $offset === 0) {
                    $trips[] = $this->journey($day, 8, 10, 'Daheim', 'Hamburg')->setStartPlace($home);
                }
                if ($week >= 14 || $offset === 1) {
                    $trips[] = $this->journey($day, 18, 20, 'Hamburg', 'Daheim')->setEndPlace($home);
                }
            }
        }
        $amount = fn (OvernightCheck $answer) => $this->calculator()->summarize($trips, 2025, timezone: new \DateTimeZone('UTC'), confirmOvernight: static fn () => $answer)['meals']['amount'];

        // 13 weeks of two days with 14 € each until the three months are over
        self::assertSame(364.0, $amount(OvernightCheck::CONFIRMED));
        self::assertSame(0.0, $amount(OvernightCheck::UNAVAILABLE));
    }

    public function testAfterAMoveEachHomeCountsForItsTime(): void
    {
        $home = static fn (string $name) => (new Place())->setName($name)->setType(PlaceType::HOME);
        // two nights in Hamburg in March, before the move there on 1 August, and two after it
        $trips = [];
        foreach (['2025-03-03' => '2025-03-05', '2025-09-01' => '2025-09-03'] as $there => $back) {
            array_push($trips, $this->journey($there, 8, 10, 'Berlin', 'Hamburg'), $this->journey($back, 18, 20, 'Hamburg', 'Berlin'));
        }
        $meals = fn (Place ...$places) => $this->calculator()->summarize($trips, 2025, timezone: new \DateTimeZone('UTC'), places: $places)['meals'];
        $old = $home('Berlin')->setValidTo(new \DateTimeImmutable('2025-07-31'));
        $new = $home('Hamburg')->setValidFrom(new \DateTimeImmutable('2025-08-01'));

        // March: 14 + 28 + 14 €
        self::assertSame([56.0, []], [$meals($old, $new)['amount'], $meals($old, $new)['review']]);
        self::assertSame(['2025-03-03', '2025-03-04', '2025-03-05'], array_column($meals($old, $new)['days'], 'date'));
        // without periods both count for all year
        self::assertSame(0.0, $meals($home('Berlin'), $home('Hamburg'))['amount']);
        // nobody knows the home before the move: the nights in March and those until September
        self::assertSame(['no_home', 'no_home'], array_column($meals($new)['review'], 'reason'));
    }

    /**
     * So that a place which becomes the home later changes no night before, whether or not the home of then is known.
     */
    public function testAPlaceIsNoHomeBeforeItsPeriod(): void
    {
        $home = (new Place())->setName('Wohnung')->setType(PlaceType::OTHER);
        $work = (new Place())->setName('Büro')->setType(PlaceType::WORK);
        $trips = [$this->journey('2025-03-03', 15, 17, 'Kunde', 'Zuhause')->setEndPlace($home), $this->journey('2025-03-04', 7, 9, 'Zuhause', 'Kunde')->setStartPlace($home)];
        $meals = fn (): array => $this->calculator()->summarize($trips, 2025, timezone: new \DateTimeZone('UTC'), places: [$home, $work])['meals'];
        self::assertSame([28.0, []], [$meals()['amount'], $meals()['review']]);

        $home->setType(PlaceType::HOME)->setValidFrom(new \DateTimeImmutable('2025-09-01'));
        self::assertSame([28.0, []], [$meals()['amount'], $meals()['review']]);
    }

    public function testTheReportSaysWhatPeriodsChanged(): void
    {
        $old = (new Place())->setName('Berlin')->setType(PlaceType::HOME)->setValidTo(new \DateTimeImmutable('2025-07-31'));
        $new = (new Place())->setName('Hamburg')->setType(PlaceType::HOME)->setValidFrom(new \DateTimeImmutable('2025-08-01'));
        $trips = [
            $this->journey('2025-03-03', 8, 10, 'Berlin', 'Hamburg')->setStartPlace($old)->setEndPlace($new),
            $this->journey('2025-03-05', 18, 20, 'Hamburg', 'Berlin')->setStartPlace($new)->setEndPlace($old),
        ];
        $summary = $this->calculator()->summarize($trips, 2025, timezone: new \DateTimeZone('UTC'), places: [$old, $new]);

        // version 0.11.0 took both for homes all year
        self::assertSame([56.0, ['meals_low' => -56.0]], [$summary['meals']['amount'], $summary['corrections']]);
    }

    public function testDaysAtAnUnknownHomeAreNoneAtTheCustomer(): void
    {
        // a day trip every Monday, each customer every fifth week: that break starts the three months again
        $trips = [];
        for ($week = 0, $monday = new \DateTimeImmutable('2025-01-06'); $week < 52; ++$week, $monday = $monday->modify('+7 days')) {
            $customer = 'Kunde ' . $week % 5;
            $trips[] = $this->journey($monday->format('Y-m-d'), 8, 10, 'Daheim', $customer);
            $trips[] = $this->journey($monday->format('Y-m-d'), 18, 20, $customer, 'Daheim');
        }
        $summary = $this->calculator()->summarize($trips, 2025, timezone: new \DateTimeZone('UTC'));

        self::assertSame([728.0, []], [$summary['meals']['amount'], $summary['corrections']]);

        // a night at another customer every week, every fifth way back takes 9 hours: no customer twice, so all ten count
        $trips = [];
        for ($week = 0, $monday = new \DateTimeImmutable('2025-01-06'); $week < 50; ++$week, $monday = $monday->modify('+7 days')) {
            $trips[] = $this->journey($monday->format('Y-m-d'), 14, 17, 'Daheim', 'Kunde ' . $week);
            $trips[] = $this->journey($monday->modify('+1 day')->format('Y-m-d'), 9, $week % 5 === 0 ? 18 : 12, 'Kunde ' . $week, 'Daheim');
        }

        self::assertSame(140.0, $this->calculator()->summarize($trips, 2025, timezone: new \DateTimeZone('UTC'))['meals']['amount']);
    }

    public function testTheReportSaysWhatChangedInTheMeals(): void
    {
        $utc = new \DateTimeZone('UTC');
        $work = (new Place())->setName('Praxis')->setType(PlaceType::WORK);
        $atHome = [
            $this->journey('2025-03-03', 8, 10, 'Daheim', 'Kunde'),
            $this->journey('2025-03-03', 16, 18, 'Kunde', 'Daheim'),
            $this->journey('2025-03-05', 7, 9, 'Daheim', 'Kunde'),
            $this->journey('2025-03-05', 16, 18, 'Kunde', 'Daheim'),
            $this->commute('2025-03-06', 0)->setEndPlace($work),
        ];

        // two days of 14 €; before: a journey of 56 €
        $summary = $this->calculator()->summarize($atHome, 2025, timezone: $utc, places: [$work]);
        self::assertSame([28.0, ['meals' => 28.0], false], [$summary['meals']['amount'], $summary['corrections'], $summary['corrections_open']]);

        // the home is only a place of the user: a journey that was "to review" counts now, so the year was too low
        $home = (new Place())->setName('Daheim')->setType(PlaceType::HOME);
        $away = [$this->journey('2025-03-03', 8, 12, 'Daheim', 'Hamburg'), $this->journey('2025-03-05', 8, 12, 'Hamburg', 'Daheim')];
        $summary = $this->calculator()->summarize($away, 2025, timezone: $utc, places: [$home]);
        self::assertSame([56.0, ['meals_low' => -56.0]], [$summary['meals']['amount'], $summary['corrections']]);

        // When the server is silent, the meals cannot be compared, also where only the old rule asked it; the rest can.
        $down = static fn (): OvernightCheck => OvernightCheck::UNAVAILABLE;
        foreach ([[$atHome, [$work]], [$away, [$home]]] as [$trips, $places]) {
            $summary = $this->calculator()->summarize([...$trips, $this->commute('2025-04-01', 500, VehicleType::OTHER)], 2025, timezone: $utc, confirmOvernight: $down, places: $places);
            self::assertSame([['flight' => 188.4], true], [$summary['corrections'], $summary['corrections_open']]);
        }
        self::assertFalse($this->calculator()->summarize([$atHome[0]], 2025, timezone: $utc, confirmOvernight: $down)['corrections_open']);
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
        self::assertSame(['trips' => 4, 'weeks' => 2, 'km' => 610.0, 'amount' => 231.8, 'extra' => ['2026-03-06'], 'provided' => 1, 'other' => 0, 'business_asset' => 0, 'proven' => true], $employee['family']);
        self::assertSame(231.8, $employee['total']);
        self::assertSame(0, $employee['commute']['days']);
        self::assertSame(1210.9, $employee['total_km']);

        self::assertSame(3, $this->calculator()->summarize($trips, 2026)['family']['weeks']);
    }

    public function testTheWayBackCountsOnlyAsKm(): void
    {
        $back = $this->family('2027-01-04', 300)->setPurpose(TripPurpose::FAMILY_BACK);
        // back from Christmas, then a weekend at home with the way back on Monday of the next week
        $trips = [$back, $this->family('2027-01-08', 300), $this->family('2027-01-11', 300)->setPurpose(TripPurpose::FAMILY_BACK)];

        $summary = $this->calculator()->summarize($trips, 2027, TaxProfile::EMPLOYEE);

        self::assertSame([1, 1, 114.0], [$summary['family']['trips'], $summary['family']['weeks'], $summary['total']]);
        self::assertSame(900.0, $summary['total_km']);
    }

    public function testAFlightHomeHasNoAllowance(): void
    {
        // a detected flight becomes "other"; the drive two days later is the trip of the week
        $trips = [$this->family('2026-03-06', 600, VehicleType::OTHER)->setCosts(89), $this->family('2026-03-08', 300), $this->family('2026-03-13', 600, VehicleType::OTHER)];

        $summary = $this->calculator()->summarize($trips, 2026, TaxProfile::EMPLOYEE);

        self::assertSame([3, 1, 2, [], 114.0], [$summary['family']['trips'], $summary['family']['weeks'], $summary['family']['other'], $summary['family']['extra'], $summary['total']]);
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

    /**
     * @testWith ["own_car"]
     *           ["other"]
     */
    public function testFamilyTripsWithACarOfTheBusiness(string $type): void
    {
        // "other": a camper van, which is no flight
        $car = (new Vehicle())->setType(VehicleType::from($type))->setBusinessAsset(true)->setPrivateUse(PrivateUseMethod::ONE_PERCENT)->setListPrice(60000);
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
