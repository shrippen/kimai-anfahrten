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
    /** The way back from the family as an entry of its own, e.g. a detected trip: covered by the way home. */
    case FAMILY_BACK = 'family_back';
    /** Private trip: logbook only, not deductible. */
    case PRIVATE = 'private';

    public function label(): string
    {
        return 'mileage.trip.purpose.' . $this->value;
    }

    /**
     * Key of the purpose in sums of km: both ways of a Familienheimfahrt together.
     */
    public function kmKey(): string
    {
        return $this === self::FAMILY_BACK ? self::FAMILY->value : $this->value;
    }

    public function icon(): string
    {
        return match ($this) {
            self::COMMUTE => 'fas fa-house-laptop',
            self::BUSINESS => 'fas fa-briefcase',
            self::FAMILY => 'fas fa-people-roof',
            self::FAMILY_BACK => 'fas fa-person-walking-luggage',
            self::PRIVATE => 'fas fa-user',
        };
    }
}
