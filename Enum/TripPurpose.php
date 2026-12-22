<?php

namespace KimaiPlugin\MileageBundle\Enum;

/**
 * Tax category of a trip (German income tax).
 */
enum TripPurpose: string
{
    /** Wohnung – erste Tätigkeitsstätte: Entfernungspauschale per workday on the one-way distance. */
    case COMMUTE = 'commute';
    /** Auswärtstätigkeit / Dienstreise: km-Pauschale or actual costs on the driven distance. */
    case BUSINESS = 'business';
    /** Familienheimfahrt with a second household: Entfernungspauschale once a week (§ 9 Abs. 1 Satz 3 Nr. 5 Satz 5 EStG). */
    case FAMILY = 'family';
    /** Private trip: logbook only, not deductible. */
    case PRIVATE = 'private';

    public function label(): string
    {
        return 'mileage.trip.purpose.' . $this->value;
    }

    /**
     * Whether one entry always stands for the way there and back, with the one-way distance.
     */
    public function isThereAndBack(): bool
    {
        return $this === self::COMMUTE || $this === self::FAMILY;
    }

    public function icon(): string
    {
        return match ($this) {
            self::COMMUTE => 'fas fa-house-laptop',
            self::BUSINESS => 'fas fa-briefcase',
            self::FAMILY => 'fas fa-people-roof',
            self::PRIVATE => 'fas fa-user',
        };
    }
}
