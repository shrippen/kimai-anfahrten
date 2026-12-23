<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Configuration\SystemConfiguration;
use App\Entity\User;
use KimaiPlugin\MileageBundle\Enum\GeocoderSource;
use KimaiPlugin\MileageBundle\Enum\TaxProfile;
use KimaiPlugin\MileageBundle\Enum\VehicleType;

/**
 * System settings (rates, Dawarich defaults) and per-user preferences.
 *
 * Per-year rates live in {@see TaxRateSchedule}; the settings here are the
 * rates that did not change for years (and an optional commute override).
 */
class MileageConfiguration
{
    public const PREF_DAWARICH_URL = 'mileage_dawarich_url';
    public const PREF_DAWARICH_API_KEY = 'mileage_dawarich_api_key';
    public const PREF_HOME_ADDRESS = 'mileage_home_address';
    public const PREF_WORK_ADDRESS = 'mileage_work_address';
    public const PREF_COMMUTE_KM = 'mileage_commute_km';
    public const PREF_DEFAULT_VEHICLE = 'mileage_default_vehicle';
    public const PREF_LICENSE_PLATE = 'mileage_license_plate';
    public const PREF_TAX_PROFILE = 'mileage_tax_profile';
    public const PREF_AUTO_DETECT = 'mileage_auto_detect';
    /**
     * Stands in for a stored Dawarich API key in the preferences form (the key itself is never loaded
     * into the user preferences); submitting it unchanged keeps the key.
     */
    public const SECRET_UNCHANGED = '********';

    /**
     * Values of the system settings that were never saved; the settings form shows the same ones.
     */
    public const DEFAULTS = [
        'mileage.rate_business_car' => 0.30,
        'mileage.rate_business_motorcycle' => 0.20,
        'mileage.commute_cap' => 4500.0,
        'mileage.update_check' => true,
        'mileage.meal_partial' => 14.0,
        'mileage.meal_full' => 28.0,
        // a journey continues when the next leg starts at most this many days later
        'mileage.journey_max_gap_days' => 14,
        'mileage.dawarich_user_url' => false,
        'mileage.geocoder' => 'dawarich', // GeocoderSource::DAWARICH; its value is no constant before PHP 8.2
        'mileage.map_tiles_url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
        'mileage.map_attribution' => '© OpenStreetMap contributors',
        'mileage.auto_detect' => true,
        'mileage.dawarich_exclude_non_motorized' => true,
        'mileage.detect_stop_minutes' => 5,
        'mileage.detect_min_km' => 1.0,
        // metres
        'mileage.place_radius' => 200,
    ];

    public function __construct(
        private readonly SystemConfiguration $configuration,
        private readonly ?DawarichKeyStore $keys = null,
    ) {
    }

    /**
     * Only set when the admin deliberately deviates from the rates of {@see TaxRateSchedule}.
     */
    public function getCommuteRateOverride(): ?float
    {
        $value = $this->configuration->find('mileage.rate_commute');

        return $value === null || $value === '' ? null : (float) str_replace(',', '.', (string) $value);
    }

    /**
     * Dawarich transportation modes that are cut out (on by default: walking, running, cycling).
     *
     * @return string[]
     */
    public function getExcludedTransportModes(): array
    {
        return (bool) $this->setting('mileage.dawarich_exclude_non_motorized') ? TransportModeFilter::NON_MOTORIZED : [];
    }

    public function isApprovalEnabled(): bool
    {
        return (bool) ($this->configuration->find('mileage.approval_enabled') ?? false);
    }

    public function getMealPartial(): float
    {
        return $this->float('mileage.meal_partial');
    }

    public function getMealFull(): float
    {
        return $this->float('mileage.meal_full');
    }

    public function getTaxProfile(User $user): TaxProfile
    {
        return TaxProfile::tryFrom((string) $user->getPreferenceValue(self::PREF_TAX_PROFILE, '')) ?? TaxProfile::SELF_EMPLOYED;
    }

    public function getBusinessCarRate(): float
    {
        return $this->float('mileage.rate_business_car');
    }

    public function getBusinessMotorcycleRate(): float
    {
        return $this->float('mileage.rate_business_motorcycle');
    }

    public function getCommuteCap(): float
    {
        return $this->float('mileage.commute_cap');
    }

    public function getGeocoder(): GeocoderSource
    {
        return GeocoderSource::tryFrom((string) $this->setting('mileage.geocoder')) ?? GeocoderSource::DAWARICH;
    }

    /** Nominatim or Photon server for addresses; null = none. */
    public function getGeocoderUrl(): ?string
    {
        $url = $this->nonEmpty($this->configuration->find('mileage.geocoder_url'));

        return $url !== null ? rtrim($url, '/') : null;
    }

    /**
     * Tile server for the map previews; an empty setting disables all maps.
     */
    public function getMapTilesUrl(): ?string
    {
        return $this->nonEmpty($this->setting('mileage.map_tiles_url'));
    }

    public function getMapAttribution(): string
    {
        return $this->nonEmpty($this->configuration->find('mileage.map_attribution')) ?? self::DEFAULTS['mileage.map_attribution'];
    }

    public function getDetectStopMinutes(): int
    {
        return max(1, (int) $this->float('mileage.detect_stop_minutes'));
    }

    /**
     * Radius (m) of the places created automatically where a detected trip starts or ends, of imported Dawarich
     * places, and for linking trips by coordinates.
     */
    public function getPlaceRadius(): int
    {
        return max(10, min(5000, (int) $this->float('mileage.place_radius')));
    }

    /**
     * A journey is not continued silently when the next leg starts more than this many days later (for review).
     */
    public function getJourneyMaxGapDays(): int
    {
        return max(1, (int) $this->float('mileage.journey_max_gap_days'));
    }

    /**
     * Automatic trip detection ({@see AutoDetector}): on unless switched off in the system settings or by the user.
     */
    public function isAutoDetectEnabled(User $user): bool
    {
        return self::flag($this->setting('mileage.auto_detect'))
            && self::flag($user->getPreferenceValue(self::PREF_AUTO_DETECT));
    }

    /**
     * A checkbox setting that is on when never saved (an unchecked box is saved as false, "0" or "").
     */
    private static function flag(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        return \is_scalar($value) && filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) !== false;
    }

    public function getDetectMinKm(): float
    {
        return max(0.1, $this->float('mileage.detect_min_km'));
    }

    /**
     * Whether the browser of a system admin may ask shrippen.github.io for a newer version of the plugin.
     */
    public function isUpdateCheckEnabled(): bool
    {
        return self::flag($this->setting('mileage.update_check'));
    }

    /**
     * Whether users may point the server at their own Dawarich instance. Off by default: the URL is
     * requested by the Kimai server, so a free URL lets every user probe the internal network (SSRF).
     */
    public function isUserDawarichUrlAllowed(): bool
    {
        return (bool) $this->setting('mileage.dawarich_user_url');
    }

    public function getDawarichUrl(User $user): ?string
    {
        $url = ($this->isUserDawarichUrlAllowed() ? $this->userString($user, self::PREF_DAWARICH_URL) : null)
            ?? $this->nonEmpty($this->configuration->find('mileage.dawarich_url'));

        return self::httpUrl($url);
    }

    /**
     * Only absolute http(s) URLs without credentials, normalized without trailing slash.
     */
    public static function httpUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $parts = parse_url($url);
        if (!\is_array($parts) || !\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return rtrim($url, '/');
    }

    /**
     * The key is stored in its own table ({@see DawarichKeyStore}), not in the user preferences.
     */
    public function getDawarichApiKey(User $user): ?string
    {
        return $this->keys?->getDawarichApiKey($user);
    }

    public function isDawarichConfigured(User $user): bool
    {
        return $this->getDawarichUrl($user) !== null && $this->getDawarichApiKey($user) !== null;
    }

    public function getHomeAddress(User $user): ?string
    {
        return $this->userString($user, self::PREF_HOME_ADDRESS);
    }

    public function getWorkAddress(User $user): ?string
    {
        return $this->userString($user, self::PREF_WORK_ADDRESS);
    }

    /**
     * One-way distance home–work from the preferences; null when not set, zero, negative or not a number
     * (a commute of 0 km is never meant, it is an unset field of the profile form).
     */
    public function getCommuteKm(User $user): ?float
    {
        $value = $this->userString($user, self::PREF_COMMUTE_KM);
        if ($value === null || !is_numeric($value = str_replace(',', '.', $value))) {
            return null;
        }
        $km = (float) $value;

        return is_finite($km) && $km > 0 ? $km : null;
    }

    public function getDefaultVehicle(User $user): VehicleType
    {
        return VehicleType::tryFrom((string) $user->getPreferenceValue(self::PREF_DEFAULT_VEHICLE, '')) ?? VehicleType::OWN_CAR;
    }

    public function getLicensePlate(User $user): ?string
    {
        return $this->userString($user, self::PREF_LICENSE_PLATE);
    }

    private function setting(string $key): string|int|bool|float|null
    {
        return $this->configuration->find($key) ?? self::DEFAULTS[$key] ?? null;
    }

    private function float(string $key): float
    {
        $value = $this->setting($key);
        if ($value === '') {
            $value = self::DEFAULTS[$key];
        }

        return (float) str_replace(',', '.', (string) $value);
    }

    private function userString(User $user, string $name): ?string
    {
        return $this->nonEmpty($user->getPreferenceValue($name));
    }

    private function nonEmpty(mixed $value): ?string
    {
        if (!\is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
