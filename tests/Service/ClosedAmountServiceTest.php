<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\MonthLock;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
use KimaiPlugin\MileageBundle\Repository\MonthLockRepository;
use KimaiPlugin\MileageBundle\Repository\PlaceRepository;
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
     * @param list<Place> $places of the user
     * @param list<Trip> $byHand trips with the name asked for as destination
     */
    private function service(array $places = [], array $byHand = []): ClosedAmountService
    {
        $locks = $this->createMock(MonthLockRepository::class);
        $locks->method('findByUser')->willReturn([new MonthLock(new User(1), 2026, 7, null)]);
        $lockService = $this->createMock(MonthLockService::class);
        $lockService->method('isTripLocked')->willReturnCallback(static fn (Trip $trip) => $trip->getDate()?->format('Y-m') === '2026-07');
        $trips = $this->createMock(TripRepository::class);
        $trips->method('findByDestination')->willReturn($byHand);
        $repository = $this->createMock(PlaceRepository::class);
        $repository->method('findByUser')->willReturn($places);

        return new ClosedAmountService($lockService, $locks, $trips, $repository);
    }

    private function home(int $radius = 150): Place
    {
        return (new Place())->setUser(new User(1))->setName('Zuhause')->setType(PlaceType::HOME)->setLatitude(52.5)->setLongitude(13.4)->setRadius($radius);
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

    public function testATwinCanGo(): void
    {
        $home = $this->home();

        self::assertTrue($this->service([$home])->deleteTouchesClosed($home));
        self::assertFalse($this->service([$home, $this->home(200)])->deleteTouchesClosed($home));
        // it would leave a smaller home behind
        self::assertTrue($this->service([$home, $this->home(100)])->deleteTouchesClosed($home));
    }
}
