<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\TripPurpose;

/**
 * The yearly statement beside the one of the year before, to notice odd changes and missing trips.
 */
class YearComparison
{
    /**
     * Rows of the comparison; what is zero in both years is left out.
     *
     * @param array<string, mixed> $current see {@see TaxCalculator::summarize()}
     * @param array<string, mixed> $previous
     * @return list<array{key: string, unit: 'km'|'money', current: float, previous: float, change: float, uncounted: bool}>
     *     uncounted = one of the years has such trips but does not count them (Familienheimfahrten before 2026)
     */
    public function rows(array $current, array $previous): array
    {
        $values = self::values($current);
        $before = self::values($previous);

        $uncounted = !$current['family']['proven'] && $current['family']['trips'] > 0 || !$previous['family']['proven'] && $previous['family']['trips'] > 0;

        $rows = [];
        foreach ($values as $key => $value) {
            $isUncounted = $uncounted && str_starts_with($key, 'family');
            if ($value === 0.0 && $before[$key] === 0.0 && !$isUncounted) {
                continue;
            }
            $rows[] = [
                'key' => $key,
                'unit' => str_ends_with($key, '_km') ? 'km' : 'money',
                'current' => $value,
                'previous' => $before[$key],
                'change' => round($value - $before[$key], 2),
                'uncounted' => $isUncounted,
            ];
        }

        return $rows;
    }

    /**
     * Driven km per month (January first) without private trips: a month without trips stands out.
     *
     * @param Trip[] $trips trips of one year
     * @return list<float>
     */
    public function kmPerMonth(array $trips): array
    {
        $months = array_fill(0, 12, 0.0);
        foreach ($trips as $trip) {
            if ($trip->getDate() !== null && $trip->getPurpose() !== TripPurpose::PRIVATE) {
                $months[(int) $trip->getDate()->format('n') - 1] += $trip->getTotalDistanceKm();
            }
        }

        return array_values(array_map(static fn (float $km) => round($km, 1), $months));
    }

    /**
     * @param array<string, mixed> $summary
     * @return array<string, float>
     */
    private static function values(array $summary): array
    {
        return [
            'commute_km' => (float) $summary['commute']['km'],
            'family_km' => (float) $summary['family']['km'],
            'business_km' => (float) array_sum(array_column($summary['business'], 'km')),
            'commute' => (float) $summary['commute']['amount'],
            'family' => (float) $summary['family']['amount'],
            'business' => (float) $summary['business_total'],
            'meals' => (float) $summary['meals']['amount'],
            'total' => (float) $summary['total'],
        ];
    }
}
