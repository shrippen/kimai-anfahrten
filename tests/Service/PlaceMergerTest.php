<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Entity\Customer;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Entity\TripSuggestion;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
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
        $tripRepository->method('findByPlaces')->willReturnCallback(static fn (array $of) => array_values(array_filter(
            $trips,
            static fn (Trip $trip) => \in_array($trip->getStartPlace(), $of, true) || \in_array($trip->getEndPlace(), $of, true)
        )));
        $suggestionRepository = $this->createMock(TripSuggestionRepository::class);
        $suggestionRepository->method('findByPlace')->willReturn($suggestions);
        $locks = $this->createMock(MonthLockService::class);
        $locks->method('isTripLocked')->willReturnCallback(static fn (Trip $trip) => \in_array($trip->getDate()?->format('Y-m'), $lockedMonths, true));

        return (new PlaceMerger($places, $tripRepository, $suggestionRepository, $locks))->merge($this->duplicate, $this->area);
    }

    private function trip(string $date, ?Place $from, ?Place $to): Trip
    {
        return (new Trip())->setDate(new \DateTimeImmutable($date))->setStartPlace($from)->setEndPlace($to);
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
     * The duplicate has one trip in May, the area one in each of the other months.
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
        $trips = [$this->trip('2026-03-02', null, $this->area), $this->trip('2026-04-02', null, $this->area), $this->trip('2026-05-02', null, $this->duplicate), $this->trip('2026-06-02', null, $this->area)];

        self::assertSame($merged, $this->merge($trips, $locked, removed: $merged ? 1 : 0));
        self::assertSame($merged ? $this->area : $this->duplicate, $trips[2]->getEndPlace());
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
