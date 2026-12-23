<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Entity\Customer;
use App\Entity\User;
use KimaiPlugin\MileageBundle\Enum\GeocoderSource;

/**
 * Addresses for coordinates and back, from the source chosen in the settings. A source that fails or finds nothing
 * passes on to the next one.
 */
class AddressFinder
{
    public function __construct(
        private readonly DawarichClient $dawarichClient,
        private readonly GeocoderClient $geocoder,
        private readonly MileageConfiguration $configuration,
    ) {
    }

    /**
     * Is there a source to search addresses with for this user?
     */
    public function isAvailable(User $user): bool
    {
        return match ($this->configuration->getGeocoder()) {
            GeocoderSource::DAWARICH => $this->configuration->isDawarichConfigured($user) || $this->geocoder->isEnabled(),
            GeocoderSource::SERVER => $this->geocoder->isEnabled(),
            GeocoderSource::OFF => false,
        };
    }

    /**
     * @return list<AddressMatch>
     */
    public function search(User $user, string $query): array
    {
        $source = $this->configuration->getGeocoder();
        if ($source === GeocoderSource::OFF) {
            return [];
        }
        $matches = $source === GeocoderSource::DAWARICH ? $this->dawarichClient->searchAddress($user, $query) : [];

        return $matches !== [] ? $matches : $this->geocoder->search($query);
    }

    public function reverse(User $user, float $latitude, float $longitude): ?string
    {
        $source = $this->configuration->getGeocoder();
        if ($source === GeocoderSource::OFF) {
            return null;
        }
        $address = $source === GeocoderSource::DAWARICH ? $this->dawarichClient->reverseGeocode($user, $latitude, $longitude) : null;

        return $address ?? $this->geocoder->reverse($latitude, $longitude);
    }

    /**
     * Text to search a customer's address with, e.g. "Kundenweg 1, 14467 Potsdam"; empty when none is stored.
     * The second and third line of the address (contact, floor) would only disturb the search.
     */
    public static function customerQuery(Customer $customer): string
    {
        $city = trim($customer->getPostCode() . ' ' . $customer->getCity());
        $lines = [trim((string) $customer->getAddressLine1()), $city];
        if (implode('', $lines) === '') {
            // customers from before Kimai had separate fields
            $lines = array_map(trim(...), preg_split('/\R/', (string) $customer->getAddress()) ?: []);
        }

        return implode(', ', array_filter($lines, static fn (string $line) => $line !== ''));
    }
}
