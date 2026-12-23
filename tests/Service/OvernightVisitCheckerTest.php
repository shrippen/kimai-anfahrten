<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Configuration\SystemConfiguration;
use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\OvernightCheck;
use KimaiPlugin\MileageBundle\Enum\PlaceType;
use KimaiPlugin\MileageBundle\Repository\PlaceRepository;
use KimaiPlugin\MileageBundle\Service\DawarichClient;
use KimaiPlugin\MileageBundle\Service\DawarichException;
use KimaiPlugin\MileageBundle\Service\DistanceCalculator;
use KimaiPlugin\MileageBundle\Service\MileageConfiguration;
use KimaiPlugin\MileageBundle\Service\OvernightVisitChecker;
use KimaiPlugin\MileageBundle\Service\TrackAnalyzer;
use KimaiPlugin\MileageBundle\Service\TransportModeFilter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class OvernightVisitCheckerTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $visits as Api::VisitSerializer renders them
     */
    private function check(array $visits): OvernightCheck
    {
        $user = new User(1);
        $user->setPreferenceValue(MileageConfiguration::PREF_DAWARICH_URL, 'https://dawarich.test');
        $user->setPreferenceValue('timezone', 'Europe/Berlin');
        $config = new MileageConfiguration(new SystemConfiguration(['mileage.dawarich_user_url' => true]), DawarichClientTest::keys([1 => 'k']));
        $client = new DawarichClient(new MockHttpClient(new MockResponse(json_encode($visits))), $config, new TrackAnalyzer(new DistanceCalculator(), new TransportModeFilter()));
        $checker = new OvernightVisitChecker($client, $config, $this->createMock(PlaceRepository::class), new DistanceCalculator());

        $leg = (new Trip())->setDestination('Hamburg')->setEndCoordinates(53.54, 9.98);
        $home = (new Place())->setType(PlaceType::HOME)->setLatitude(52.52)->setLongitude(13.405);

        return $checker->check($user, $leg, new \DateTimeImmutable('2026-03-02 12:00'), new \DateTimeImmutable('2026-03-03 14:00'), [$home]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function visit(string $from, string $to, float $lat, float $lon, string $status = 'confirmed'): array
    {
        return ['id' => 1, 'area_id' => null, 'user_id' => 1, 'started_at' => $from, 'ended_at' => $to, 'duration' => 60, 'name' => 'x',
            'status' => $status, 'confidence' => 80, 'confidence_band' => 'high', 'place' => ['latitude' => $lat, 'longitude' => $lon, 'id' => 5]];
    }

    public function testDownServerIsNotAskedForEveryNight(): void
    {
        $user = new User(1);
        $dawarich = $this->createMock(DawarichClient::class);
        // each request may wait 20 s, once per night of two years
        $dawarich->expects(self::exactly(3))->method('fetchVisits')->willThrowException(new DawarichException('mileage.dawarich.error.connection', [], new TransportException('timeout')));
        $checker = new OvernightVisitChecker($dawarich, new MileageConfiguration(new SystemConfiguration()), $this->createMock(PlaceRepository::class), new DistanceCalculator());

        foreach (['2026-03-02', '2026-04-02', '2026-05-02', '2026-06-02', '2026-07-02'] as $day) {
            $leg = (new Trip())->setEndCoordinates(53.54, 9.98);
            self::assertSame(OvernightCheck::UNAVAILABLE, $checker->check($user, $leg, new \DateTimeImmutable($day), new \DateTimeImmutable($day . ' +1 day'), []));
        }
    }

    public function testOnlyTheHomeOfThatTimeCounts(): void
    {
        $user = new User(1);
        $user->setPreferenceValue(MileageConfiguration::PREF_DAWARICH_URL, 'https://dawarich.test');
        $night = ['start' => strtotime('2026-04-02 18:00'), 'end' => strtotime('2026-04-03 08:00'), 'latitude' => 53.54, 'longitude' => 9.98];
        $dawarich = $this->createMock(DawarichClient::class);
        $dawarich->method('fetchVisits')->willReturn([$night]);
        $home = (new Place())->setType(PlaceType::HOME)->setLatitude(53.54)->setLongitude(9.98)->setValidFrom(new \DateTimeImmutable('2026-04-04'));
        $old = (new Place())->setType(PlaceType::HOME)->setLatitude(52.52)->setLongitude(13.405);
        $check = function (float $latitude, Place ...$homes) use ($dawarich, $user): ?OvernightCheck {
            $places = $this->createMock(PlaceRepository::class);
            $places->method('findByUser')->willReturn($homes);
            $config = new MileageConfiguration(new SystemConfiguration(['mileage.dawarich_url' => 'https://dawarich.test']), DawarichClientTest::keys([1 => 'k']));

            return (new OvernightVisitChecker($dawarich, $config, $places, new DistanceCalculator()))
                ->forUser($user)?->__invoke((new Trip())->setEndCoordinates($latitude, 9.98), new \DateTimeImmutable('2026-04-02 12:00'), new \DateTimeImmutable('2026-04-03 14:00'));
        };

        // before its period a home is a place like any other
        self::assertSame(OvernightCheck::CONFIRMED, $check(53.54, $old, $home));
        self::assertSame(OvernightCheck::UNKNOWN, $check(50.0, $home));
        // the move is before the next trip: a night there may be one at home
        $home->setValidFrom(new \DateTimeImmutable('2026-04-03'));
        self::assertSame(OvernightCheck::CONTRADICTED, $check(50.0, $old, $home));
    }

    /**
     * @return iterable<string, array{DawarichException}>
     */
    public static function singleFailures(): iterable
    {
        yield 'HTTP error' => [new DawarichException('mileage.dawarich.error.http', ['%status%' => 500])];
        yield 'timeout' => [new DawarichException('mileage.dawarich.error.connection', [], new TransportException('timeout'))];
    }

    /**
     * @dataProvider singleFailures
     */
    public function testOneFailureDoesNotEndTheCheck(DawarichException $failure): void
    {
        $night = ['start' => strtotime('2026-04-02 18:00'), 'end' => strtotime('2026-04-03 08:00'), 'latitude' => 52.52, 'longitude' => 13.405];
        $dawarich = $this->createMock(DawarichClient::class);
        $dawarich->method('fetchVisits')->willReturnOnConsecutiveCalls(self::throwException($failure), [$night]);
        $checker = new OvernightVisitChecker($dawarich, new MileageConfiguration(new SystemConfiguration()), $this->createMock(PlaceRepository::class), new DistanceCalculator());
        $home = (new Place())->setType(PlaceType::HOME)->setLatitude(52.52)->setLongitude(13.405);
        $leg = (new Trip())->setEndCoordinates(53.54, 9.98);

        self::assertSame(OvernightCheck::UNAVAILABLE, $checker->check(new User(1), $leg, new \DateTimeImmutable('2026-03-02 12:00'), new \DateTimeImmutable('2026-03-03 14:00'), [$home]));
        // the next night was at home
        self::assertSame(OvernightCheck::CONTRADICTED, $checker->check(new User(1), $leg, new \DateTimeImmutable('2026-04-02 12:00'), new \DateTimeImmutable('2026-04-03 14:00'), [$home]));
    }

    public function testAnHttpErrorIsAnAnswer(): void
    {
        $timeout = new DawarichException('mileage.dawarich.error.connection', [], new TransportException('timeout'));
        $failures = [$timeout, new DawarichException('mileage.dawarich.error.http', ['%status%' => 500]), $timeout, $timeout];
        $dawarich = $this->createMock(DawarichClient::class);
        // the fifth night is still asked for: never three requests in a row without an answer
        $dawarich->expects(self::exactly(5))->method('fetchVisits')->willReturnOnConsecutiveCalls(...[...array_map(self::throwException(...), $failures), []]);
        $checker = new OvernightVisitChecker($dawarich, new MileageConfiguration(new SystemConfiguration()), $this->createMock(PlaceRepository::class), new DistanceCalculator());
        $home = (new Place())->setType(PlaceType::HOME)->setLatitude(52.52)->setLongitude(13.405);

        foreach (['2026-03-02', '2026-04-02', '2026-05-02', '2026-06-02', '2026-07-02'] as $day) {
            $checker->check(new User(1), (new Trip())->setEndCoordinates(53.54, 9.98), new \DateTimeImmutable($day . ' 12:00'), new \DateTimeImmutable($day . ' 14:00 +1 day'), [$home]);
        }
    }

    public function testVisitOverMidnight(): void
    {
        // hotel next to the customer, over night
        self::assertSame(OvernightCheck::CONFIRMED, $this->check([self::visit('2026-03-02T18:00:00.000+01:00', '2026-03-03T08:00:00.000+01:00', 53.5405, 9.98)]));
        // the night at home
        self::assertSame(OvernightCheck::CONTRADICTED, $this->check([self::visit('2026-03-02T20:00:00.000+01:00', '2026-03-03T07:00:00.000+01:00', 52.52, 13.405)]));
        // only day visits, a declined one, nothing
        self::assertSame(OvernightCheck::UNKNOWN, $this->check([self::visit('2026-03-02T13:00:00.000+01:00', '2026-03-02T17:00:00.000+01:00', 53.54, 9.98)]));
        self::assertSame(OvernightCheck::UNKNOWN, $this->check([self::visit('2026-03-02T20:00:00.000+01:00', '2026-03-03T07:00:00.000+01:00', 52.52, 13.405, 'declined')]));
        self::assertSame(OvernightCheck::UNKNOWN, $this->check([]));
    }
}
