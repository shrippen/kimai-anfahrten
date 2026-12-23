<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\MonthLock;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\TripRepository;
use KimaiPlugin\MileageBundle\Service\ClosedAmountService;
use KimaiPlugin\MileageBundle\Service\MonthLockService;
use PHPUnit\Framework\TestCase;

/**
 * Places; the other records are covered by the guard's test (TripAuditListenerTest).
 */
class ClosedAmountServiceTest extends TestCase
{
    /**
     * July 2026 is closed.
     *
     * @param list<Trip> $byHand trips with the name asked for as destination
     * @param list<string>|null $names the names it must be asked for
     */
    private function service(array $byHand = [], ?array $names = null): ClosedAmountService
    {
        $locks = $this->createMock(MonthLockRepository::class);
        $locks->method('findByUser')->willReturn([new MonthLock(new User(1), 2026, 7, null)]);
        $lockService = $this->createMock(MonthLockService::class);
        $lockService->method('isTripLocked')->willReturnCallback(static fn (Trip $trip) => $trip->getDate()?->format('Y-m') === '2026-07');
        $trips = $this->createMock(TripRepository::class);
        $names === null
            ? $trips->method('findByDestination')->willReturn($byHand)
            : $trips->expects(self::once())->method('findByDestination')->with(self::anything(), $names)->willReturn($byHand);

        return new ClosedAmountService($lockService, $locks, $trips);
    }

    private function home(): Place
    {
        return (new Place())->setUser(new User(1))->setName('Zuhause')->setType(PlaceType::HOME)->setLatitude(52.5)->setLongitude(13.4)->setRadius(150);
    }

    public function testTheNameCountsOnlyForTripsEnteredByHand(): void
    {
        $home = $this->home();
        $before = $this->service()->amounts($home);
        $home->setName('Daheim');

        self::assertFalse($this->service()->touchesClosed($home, $before));
        self::assertFalse($this->service(byHand: [(new Trip())->setDate(new \DateTimeImmutable('2026-08-01'))])->touchesClosed($home, $before));
        self::assertTrue($this->service(byHand: [(new Trip())->setDate(new \DateTimeImmutable('2026-07-01'))])->touchesClosed($home, $before));
    }

    /**
     * The nights at the new home before its first day are listed for review, and the trip knows it by the name.
     */
    public function testTheNameCountsForAnArrivalBeforeThePeriod(): void
    {
        $moved = [(new Trip())->setDate(new \DateTimeImmutable('2026-07-10'))->setDestination('Zuhause')];
        foreach (['2026-07-15' => true, '2026-08-01' => false] as $from => $touches) {
            $home = $this->home()->setValidFrom(new \DateTimeImmutable($from));
            $before = $this->service()->amounts($home);

            self::assertSame($touches, $this->service(byHand: $moved)->touchesClosed($home->setName('Daheim'), $before), $from);
        }
    }

    public function testTheNameOfADetectedTripDoesNotCount(): void
    {
        $home = $this->home();
        $before = $this->service()->amounts($home);
        $home->setName('Daheim');
        $trip = static fn () => (new Trip())->setDate(new \DateTimeImmutable('2026-07-10'))->setDestination('Zuhause');

        self::assertFalse($this->service(byHand: [$trip()->setEndPlace($this->home())])->touchesClosed($home, $before));
        self::assertFalse($this->service(byHand: [$trip()->setEndCoordinates(52.5, 13.4)])->touchesClosed($home, $before));
    }

    public function testOnlyTheNameThatChangesIsAskedFor(): void
    {
        $home = $this->home();
        $before = $this->service()->amounts($home);
        $home->setAddress('Weg 1');

        $this->service(byHand: [], names: ['Zuhause, Weg 1', 'Weg 1'])->touchesClosed($home, $before);
    }

    /**
     * @return iterable<string, array{array{?string, ?string}, array{?string, ?string}, bool}>
     */
    public static function periods(): iterable
    {
        yield 'moved out in August' => [[null, null], [null, '2026-08-15'], false];
        yield 'moved out at the end of July' => [[null, null], [null, '2026-07-31'], false];
        yield 'moved out in July' => [[null, null], [null, '2026-07-30'], true];
        // the three-month rule takes June into account in July
        yield 'moved out in June' => [[null, null], [null, '2026-06-15'], true];
        yield 'starts later in August' => [['2026-08-01', null], ['2026-08-15', null], false];
        yield 'starts in July' => [['2026-08-01', null], ['2026-07-31', null], true];
        yield 'for ever' => [['2026-08-01', null], [null, null], true];
        yield 'end taken back' => [[null, '2026-07-01'], [null, null], true];
        yield 'later end' => [[null, '2026-08-01'], [null, null], false];
    }

    /**
     * @dataProvider periods
     * @param array{?string, ?string} $from
     * @param array{?string, ?string} $to
     */
    public function testAPeriodMayChangeAfterTheClosedMonths(array $from, array $to, bool $touches): void
    {
        $date = static fn (?string $day) => $day === null ? null : new \DateTimeImmutable($day);
        $home = $this->home()->setValidFrom($date($from[0]))->setValidTo($date($from[1]));
        $before = $this->service()->amounts($home);
        $home->setValidFrom($date($to[0]))->setValidTo($date($to[1]));

        self::assertSame($touches, $this->service()->touchesClosed($home, $before));
    }

    public function testANewHomeMayNotCountForClosedMonths(): void
    {
        // without a period it counts for all of them
        self::assertTrue($this->service()->addTouchesClosed($this->home()));
        self::assertTrue($this->service()->addTouchesClosed($this->home()->setValidTo(new \DateTimeImmutable('2025-12-31'))));
        self::assertFalse($this->service()->addTouchesClosed($this->home()->setType(PlaceType::CUSTOMER)));

        // from August on it is free, to change and to delete, too
        $new = $this->home()->setValidFrom(new \DateTimeImmutable('2026-08-01'));
        self::assertFalse($this->service()->addTouchesClosed($new));
        $before = $this->service()->amounts($new);
        self::assertFalse($this->service()->touchesClosed($new->setRadius(500)->setLatitude(53.0)->setName('Daheim'), $before));
        self::assertFalse($this->service()->deleteTouchesClosed($new));
    }

    public function testAFormRoundsThePosition(): void
    {
        $home = $this->home()->setLatitude(52.5200066);
        $before = $this->service()->amounts($home);

        self::assertSame([], $this->service()->changedFields($home->setLatitude(52.520007), $before));
        self::assertSame(['latitude'], $this->service()->changedFields($home->setLatitude(52.52001), $before));
    }

    /**
     * Also one of two equal ones: nights and trips entered by hand know a home by position, radius, name and address.
     */
    public function testAHomeStaysWhileAMonthIsClosed(): void
    {
        self::assertTrue($this->service()->deleteTouchesClosed($this->home()));
        self::assertFalse($this->service()->deleteTouchesClosed($this->home()->setType(PlaceType::CUSTOMER)));
    }
}
