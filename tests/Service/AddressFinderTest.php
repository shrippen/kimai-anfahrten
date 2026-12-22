<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Configuration\SystemConfiguration;
use App\Entity\Customer;
use App\Entity\User;
use KimaiPlugin\MileageBundle\Service\AddressFinder;
use KimaiPlugin\MileageBundle\Service\AddressMatch;
use KimaiPlugin\MileageBundle\Service\DawarichClient;
use KimaiPlugin\MileageBundle\Service\DistanceCalculator;
use KimaiPlugin\MileageBundle\Service\GeocoderClient;
use KimaiPlugin\MileageBundle\Service\MileageConfiguration;
use KimaiPlugin\MileageBundle\Service\TrackAnalyzer;
use KimaiPlugin\MileageBundle\Service\TransportModeFilter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Which server is asked for an address, and what its answer becomes. Dawarich is dawarich.test, the own server geo.test.
 */
class AddressFinderTest extends TestCase
{
    private const DAWARICH = ['suggestions' => [['name' => 'ACME', 'address' => 'Kundenweg 1, 14467 Potsdam', 'coordinates' => [52.4, 13.06], 'type' => 'house']]];
    private const NOMINATIM = [['lat' => '52.4', 'lon' => '13.06', 'display_name' => 'x', 'address' => ['road' => 'Kundenweg', 'house_number' => '1', 'postcode' => '14467', 'city' => 'Potsdam']]];
    private const PHOTON = ['features' => [['geometry' => ['coordinates' => [13.06, 52.4]], 'properties' => ['street' => 'Kundenweg', 'housenumber' => '1', 'postcode' => '14467', 'city' => 'Potsdam']]]];

    /** @var list<string> */
    private array $asked = [];

    /**
     * @param array<string, array<mixed>|null> $answers by the start of the URL; everything else is a 404
     */
    private function finder(string $source, array $answers): AddressFinder
    {
        $http = new MockHttpClient(function (string $method, string $url) use ($answers): MockResponse {
            $this->asked[] = strtok($url, '?') ?: $url;
            foreach ($answers as $start => $answer) {
                if (str_starts_with($url, $start)) {
                    return new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR));
                }
            }

            return new MockResponse('{}', ['http_code' => 404]);
        });
        $config = new MileageConfiguration(new SystemConfiguration([
            'mileage.geocoder' => $source,
            'mileage.geocoder_url' => 'https://geo.test/',
            'mileage.dawarich_url' => 'https://dawarich.test',
        ]), DawarichClientTest::keys([1 => 'secret']));
        $dawarich = new DawarichClient($http, $config, new TrackAnalyzer(new DistanceCalculator(), new TransportModeFilter()));

        return new AddressFinder($dawarich, new GeocoderClient($http, $config), $config);
    }

    private function hit(): AddressMatch
    {
        return new AddressMatch('Kundenweg 1, 14467 Potsdam', 52.4, 13.06);
    }

    public function testDawarichIsAskedFirst(): void
    {
        $finder = $this->finder('dawarich', ['https://dawarich.test/api/v1/locations/suggestions?q=Kundenweg' => self::DAWARICH]);

        self::assertEquals([$this->hit()], $finder->search(new User(1), 'Kundenweg'));
        self::assertSame(['https://dawarich.test/api/v1/locations/suggestions'], $this->asked);
    }

    public function testTheOwnServerFollowsWhenDawarichFails(): void
    {
        $finder = $this->finder('dawarich', ['https://geo.test/search' => self::NOMINATIM]);

        self::assertEquals([$this->hit()], $finder->search(new User(1), 'Kundenweg'));
    }

    public function testPhotonAnswersUnderItsOwnAddress(): void
    {
        $finder = $this->finder('server', ['https://geo.test/api' => self::PHOTON]);

        self::assertEquals([$this->hit()], $finder->search(new User(1), 'Kundenweg'));
        self::assertSame(['https://geo.test/search', 'https://geo.test/api'], $this->asked);
    }

    public function testHitsKeepTheirName(): void
    {
        // shops in one house, a district, a street that Photon calls "name"
        $house = ['road' => 'Bahnhofstraße', 'house_number' => '16', 'postcode' => '14473', 'city' => 'Potsdam'];
        $row = static fn (string $name, array $address) => ['lat' => '52.4', 'lon' => '13.06', 'name' => $name, 'display_name' => 'x', 'address' => $address];
        $nominatim = $this->finder('server', ['https://geo.test/search' => [$row('Buchladen', $house), $row('', $house), $row('Bahnhofstraße', ['road' => 'Bahnhofstraße', 'city' => 'Potsdam']), $row('Kreuzberg', ['city' => 'Berlin']), $row('Au', ['city' => 'Breisgau'])]]);
        self::assertSame(
            ['Buchladen, Bahnhofstraße 16, 14473 Potsdam', 'Bahnhofstraße 16, 14473 Potsdam', 'Bahnhofstraße, Potsdam', 'Kreuzberg, Berlin', 'Au, Breisgau'],
            array_column($nominatim->search(new User(1), 'x'), 'label')
        );

        $photon = $this->finder('server', ['https://geo.test/api' => ['features' => [
            ['geometry' => ['coordinates' => [13.3, 52.5]], 'properties' => ['name' => 'Hardenbergstraße', 'postcode' => '10623', 'city' => 'Berlin']],
        ]]]);
        self::assertSame(['Hardenbergstraße, 10623 Berlin'], array_column($photon->search(new User(1), 'x'), 'label'));
    }

    public function testOffAsksNobody(): void
    {
        $finder = $this->finder('off', []);

        self::assertFalse($finder->isAvailable(new User(1)));
        self::assertSame([], $finder->search(new User(1), 'Kundenweg'));
        self::assertNull($finder->reverse(new User(1), 52.4, 13.06));
        self::assertSame([], $this->asked);
    }

    public function testCustomerAddress(): void
    {
        $customer = new Customer('ACME');
        $customer->setAddressLine1('Kundenweg 1');
        $customer->setPostCode('14467');
        $customer->setCity('Potsdam');

        self::assertSame('Kundenweg 1, 14467 Potsdam', AddressFinder::customerQuery($customer));
        self::assertSame('Kundenweg 1, 14467 Potsdam', AddressFinder::customerQuery(new Customer('ACME', "Kundenweg 1\r\n14467 Potsdam\n")));
        self::assertSame('', AddressFinder::customerQuery(new Customer('ACME')));
    }
}
