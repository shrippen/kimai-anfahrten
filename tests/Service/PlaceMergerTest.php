<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Entity\Customer;
use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\TripSuggestion;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;
use KimaiPlugin\MileageBundle\Repository\PlaceRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Repository\TripSuggestionRepository;
use KimaiPlugin\MileageBundle\Service\MonthLockService;
use KimaiPlugin\MileageBundle\Service\PlaceMerger;
use PHPUnit\Framework\TestCase;

class PlaceMergerTest extends TestCase
{
    private Place $area;
    private Place $duplicate;

    protected function setUp(): void
    {
        $this->area = (new Place())->setName('Büro')->setDawarichAreaId(1);
        $this->duplicate = (new Place())->setName('Büro')->setDawarichPlaceId(21);
    }

    /**
     * @param list<Trip> $trips oldest first
     * @param list<string> $lockedMonths
     * @param list<TripSuggestion> $suggestions
     */
    private function merge(array $trips, array $lockedMonths = [], array $suggestions = [], int $removed = 1): bool
    {
        $places = $this->createMock(PlaceRepository::class);
        $places->expects(self::exactly($removed))->method('remove')->with($this->duplicate, false);
        $tripRepository = $this->createMock(TripRepository::class);
        $tripRepository->method('findByPlace')->willReturnCallback(static fn (Place $of) => array_values(array_filter(
            $trips,
            static fn (Trip $trip) => $trip->getStartPlace() === $of || $trip->getEndPlace() === $of
        )));
        $tripRepository->method('findByUserBetween')->willReturnCallback(static fn (User $user, \DateTimeInterface $from, \DateTimeInterface $to) => array_values(array_filter(
            $trips,
            static fn (Trip $trip) => $trip->getDate() >= $from && $trip->getDate() <= $to
        )));
        $suggestionRepository = $this->createMock(TripSuggestionRepository::class);
        $suggestionRepository->method('findByPlace')->willReturn($suggestions);
        $locks = $this->createMock(MonthLockService::class);
        $locks->method('isTripLocked')->willReturnCallback(static fn (Trip $trip) => \in_array($trip->getDate()?->format('Y-m'), $lockedMonths, true));

        return (new PlaceMerger($places, $tripRepository, $suggestionRepository, $locks))->merge($this->duplicate, $this->area);
    }

    private function trip(string $date, ?Place $from, ?Place $to): Trip
    {
        $day = new \DateTimeImmutable($date . ' 08:00');

        return (new Trip())->setUser(new User(1))->setDate($day)->setDepartureAt($day)->setArrivalAt($day->modify('+1 hour'))->setStartPlace($from)->setEndPlace($to);
    }

    public function testTripsAndSuggestionsMove(): void
    {
        $home = new Place();
        $there = $this->trip('2026-03-02', $home, $this->duplicate);
        $back = $this->trip('2026-03-02', $this->duplicate, $home);
        $suggestion = (new TripSuggestion(new \DateTimeImmutable('2026-03-03 08:00'), new \DateTimeImmutable('2026-03-03 09:00')))->setStartPlace($this->duplicate)->setEndPlace($home);
        $customer = $this->createMock(Customer::class);
        $this->duplicate->setCustomer($customer)->setAddress('Teststraße 1');

        self::assertTrue($this->merge([$there, $back], suggestions: [$suggestion]));
        self::assertSame([$home, $this->area], [$there->getStartPlace(), $there->getEndPlace()]);
        self::assertSame([$this->area, $home], [$back->getStartPlace(), $back->getEndPlace()]);
        self::assertSame($this->area, $suggestion->getStartPlace());
        self::assertSame([$customer, 'Teststraße 1'], [$this->area->getCustomer(), $this->area->getAddress()]);
    }

    /**
     * The duplicate has one trip in May, the area one in each of the other months, in March with the way home.
     *
     * @return array<string, array{list<string>, bool}>
     */
    public static function lockedMonths(): array
    {
        return [
            'nothing closed' => [[], true],
            'closed long before' => [['2026-03'], true],
            'trip right before closed' => [['2026-04'], false],
            'month of the duplicate closed' => [['2026-05'], false],
            'later month closed' => [['2026-06'], false],
        ];
    }

    /**
     * @dataProvider lockedMonths
     * @param list<string> $locked
     */
    public function testClosedMonthsStayAsTheyAre(array $locked, bool $merged): void
    {
        $home = (new Place())->setType(PlaceType::HOME);
        $trips = [$this->trip('2026-03-02', null, $this->area), $this->trip('2026-03-03', $this->area, $home), $this->trip('2026-04-02', null, $this->area), $this->trip('2026-05-02', null, $this->duplicate), $this->trip('2026-06-02', null, $this->area)];

        self::assertSame($merged, $this->merge($trips, $locked, removed: $merged ? 1 : 0));
        self::assertSame($merged ? $this->area : $this->duplicate, $trips[3]->getEndPlace());
    }

    /**
     * The meal allowance joins business trips over private ones between them, back to the last arrival at home.
     */
    public function testAJourneyFromAClosedMonthStays(): void
    {
        $home = (new Place())->setType(PlaceType::HOME);
        $there = $this->trip('2026-04-30', $home, $this->area);
        $coffee = $this->trip('2026-05-01', $this->area, null)->setPurpose(TripPurpose::PRIVATE);
        $back = $this->trip('2026-05-02', $this->duplicate, $home);
        self::assertFalse($this->merge([$there, $coffee, $back], ['2026-04'], removed: 0));

        // the closed month has no trip to either place, but the journey goes on into it
        $on = $this->trip('2026-05-20', $this->duplicate, null);
        self::assertFalse($this->merge([$this->trip('2026-05-19', $home, $this->area), $on, $this->trip('2026-06-02', null, $home)], ['2026-06'], removed: 0));

        // at home in between: the closed month is over
        $return = $this->trip('2026-05-01', $this->area, $home);
        self::assertTrue($this->merge([$there, $return, $this->trip('2026-05-03', $home, $this->duplicate)], ['2026-04']));
    }

    /**
     * Which places are home decides on every night of the year.
     */
    public function testHomeStaysWithAClosedMonthInTheYear(): void
    {
        $this->area->setType(PlaceType::HOME);
        $this->duplicate->setType(PlaceType::HOME);
        $office = (new Place())->setType(PlaceType::WORK);
        $trips = [$this->trip('2025-12-01', null, $office), $this->trip('2026-04-02', null, $office), $this->trip('2026-05-04', $office, $this->duplicate)];

        self::assertFalse($this->merge($trips, ['2026-04'], removed: 0));
        self::assertTrue($this->merge($trips, ['2025-12']));
    }

    public function testWhatTheUserEnteredIsNotLost(): void
    {
        $this->duplicate->setType(PlaceType::CUSTOMER);
        self::assertFalse($this->merge([], removed: 0));

        $this->duplicate->setType(PlaceType::OTHER)->setCustomer($this->createMock(Customer::class));
        $this->area->setCustomer($this->createMock(Customer::class));
        self::assertFalse($this->merge([], removed: 0));
    }
}
