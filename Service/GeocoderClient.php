<?php

namespace KimaiPlugin\MileageBundle\Service;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Optional geocoding (coordinates → address and back) against a Nominatim- or Photon-compatible server.
 * Disabled unless a URL is configured; failures never break trip detection.
 */
class GeocoderClient
{
    /** Public Nominatim/Photon servers allow one request per second. */
    private const MIN_INTERVAL_MICROSECONDS = 1_000_000;

    private const MAX_MATCHES = 5;

    /** @var array<string, ?string> */
    private array $cache = [];
    private float $lastRequest = 0.0;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly MileageConfiguration $configuration,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->configuration->getGeocoderUrl() !== null;
    }

    public function reverse(float $latitude, float $longitude): ?string
    {
        $baseUrl = $this->configuration->getGeocoderUrl();
        if ($baseUrl === null) {
            return null;
        }

        // ~10 m grid, so points of the same parking spot share one request.
        $key = \sprintf('%.4f,%.4f', $latitude, $longitude);
        if (\array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        $data = $this->get($baseUrl . '/reverse', [
            'lat' => $latitude,
            'lon' => $longitude,
            'format' => 'jsonv2',
            'zoom' => 18,
            'addressdetails' => 1,
        ]);

        return $this->cache[$key] = $data !== null ? self::parse($data) : null;
    }

    /**
     * Places for an address, best first; empty when nothing is found or the server fails.
     *
     * @return list<AddressMatch>
     */
    public function search(string $query): array
    {
        $baseUrl = $this->configuration->getGeocoderUrl();
        if ($baseUrl === null) {
            return [];
        }

        // Nominatim searches under /search, Photon under /api
        $data = $this->get($baseUrl . '/search', ['q' => $query, 'format' => 'jsonv2', 'addressdetails' => 1, 'limit' => self::MAX_MATCHES])
            ?? $this->get($baseUrl . '/api', ['q' => $query, 'limit' => self::MAX_MATCHES]);

        return $data !== null ? self::parseMatches($data) : [];
    }

    /**
     * One request, at most one per second; null when the server fails or answers with an error.
     *
     * @param array<string, string|int|float> $query
     * @return array<mixed>|null
     */
    private function get(string $url, array $query): ?array
    {
        $wait = (int) (self::MIN_INTERVAL_MICROSECONDS - (microtime(true) - $this->lastRequest) * 1_000_000);
        if ($wait > 0) {
            usleep($wait);
        }
        $this->lastRequest = microtime(true);

        try {
            $response = $this->httpClient->request('GET', $url, [
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => 'Kimai-MileageBundle (+https://github.com/shrippen/kimai-anfahrten)',
                ],
                'query' => $query,
                'timeout' => 10,
            ]);

            return $response->getStatusCode() < 400 ? $response->toArray(false) : null;
        } catch (ExceptionInterface) {
            return null;
        }
    }

    /**
     * Hits of Nominatim (a list with lat/lon) or Photon (GeoJSON features with [longitude, latitude]).
     *
     * @param array<mixed> $data
     * @return list<AddressMatch>
     */
    private static function parseMatches(array $data): array
    {
        $matches = [];
        foreach (\is_array($data['features'] ?? null) ? $data['features'] : $data as $row) {
            if (!\is_array($row)) {
                continue;
            }
            $isFeature = isset($row['geometry']);
            $latitude = $isFeature ? ($row['geometry']['coordinates'][1] ?? null) : ($row['lat'] ?? null);
            $longitude = $isFeature ? ($row['geometry']['coordinates'][0] ?? null) : ($row['lon'] ?? null);
            $label = self::hitLabel($isFeature ? ($row['properties']['name'] ?? null) : ($row['name'] ?? null), self::parse($isFeature ? ['features' => [$row]] : $row));
            if (is_numeric($latitude) && is_numeric($longitude) && $label !== null) {
                $matches[] = new AddressMatch(mb_substr($label, 0, 255), (float) $latitude, (float) $longitude);
            }
        }

        return $matches;
    }

    /**
     * The name of a hit before its address, unless it is part of it: "Bookshop, Station Road 16, 14473 Potsdam".
     */
    private static function hitLabel(mixed $name, ?string $address): ?string
    {
        $name = \is_string($name) ? trim($name) : '';
        if ($name === '' || ($address !== null && preg_match('/(?<![\pL\pN])' . preg_quote($name, '/') . '(?![\pL\pN])/iu', $address) === 1)) {
            return $address;
        }

        return $address !== null ? $name . ', ' . $address : $name;
    }

    /**
     * Understands Nominatim (jsonv2) and Photon (GeoJSON) responses.
     *
     * @param array<mixed> $data
     */
    public static function parse(array $data): ?string
    {
        $address = null;
        if (isset($data['address']) && \is_array($data['address'])) {
            $address = $data['address'];
        } elseif (isset($data['features'][0]['properties']) && \is_array($data['features'][0]['properties'])) {
            $address = $data['features'][0]['properties'];
        }

        if ($address !== null) {
            $street = trim(($address['road'] ?? $address['street'] ?? '') . ' ' . ($address['house_number'] ?? $address['housenumber'] ?? ''));
            $city = trim(($address['postcode'] ?? '') . ' ' . ($address['city'] ?? $address['town'] ?? $address['village'] ?? $address['municipality'] ?? ''));
            $label = implode(', ', array_filter([$street, $city], static fn (string $part) => $part !== ''));
            if ($label === '' && isset($address['name']) && \is_string($address['name'])) {
                $label = $address['name'];
            }
            if ($label !== '') {
                return $label;
            }
        }

        return isset($data['display_name']) && \is_string($data['display_name']) ? $data['display_name'] : null;
    }
}
