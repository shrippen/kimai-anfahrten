<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Trip;

/**
 * Format of every CSV export: semicolon separated, UTF-8 BOM for Excel, decimal comma.
 */
final class CsvFile
{
    private const BOM = "\xEF\xBB\xBF";

    /** @var resource */
    private $handle;

    public function __construct()
    {
        $this->handle = fopen('php://temp', 'r+') ?: throw new \RuntimeException('Cannot open a temporary file');
        fwrite($this->handle, self::BOM);
    }

    /**
     * @param array<string|int|null> $cells free text protected by {@see CsvSafe::cell()}
     */
    public function add(array $cells): void
    {
        fputcsv($this->handle, $cells, ';', '"', '');
    }

    public function content(): string
    {
        rewind($this->handle);

        return (string) stream_get_contents($this->handle);
    }

    public static function number(float $value, int $decimals): string
    {
        return number_format($value, $decimals, ',', '');
    }

    /**
     * Kimai loads datetimes as UTC, the files show the user's local time.
     */
    public static function time(Trip $trip, ?\DateTimeImmutable $value): ?string
    {
        $timezone = $trip->getUser()?->getDateTimezone() ?? new \DateTimeZone(date_default_timezone_get());

        return $value?->setTimezone($timezone)->format('H:i');
    }
}
