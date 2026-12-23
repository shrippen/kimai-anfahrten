<?php

namespace KimaiPlugin\MileageBundle\Enum;

enum PlaceType: string
{
    case HOME = 'home';
    /** Erste Tätigkeitsstätte / Betriebsstätte. */
    case WORK = 'work';
    /** Sammelpunkt or access to a wide area of work, for employees without an erste Tätigkeitsstätte (§ 9 Abs. 1 Satz 3 Nr. 4a Satz 3 EStG). */
    case ASSEMBLY = 'assembly';
    case CUSTOMER = 'customer';
    case OTHER = 'other';

    public function label(): string
    {
        return 'mileage.place.type.' . $this->value;
    }

    /**
     * Whether the way from home to this place is a commute: § 9 Abs. 1 Satz 3 Nr. 4a Satz 3 EStG applies the
     * Entfernungspauschale to a Sammelpunkt like to the erste Tätigkeitsstätte.
     */
    public function isCommuteGoal(): bool
    {
        return $this === self::WORK || $this === self::ASSEMBLY;
    }

    /**
     * Whether nobody is on a journey over night here.
     */
    public function isBase(): bool
    {
        return $this === self::HOME || $this->isCommuteGoal();
    }

    public function icon(): string
    {
        return match ($this) {
            self::HOME => 'fas fa-house',
            self::WORK => 'fas fa-building',
            self::ASSEMBLY => 'fas fa-people-group',
            self::CUSTOMER => 'fas fa-handshake',
            self::OTHER => 'fas fa-location-dot',
        };
    }

    /**
     * CSS colour of the place on the map and of its icon in the list: a role of the theme, else Kimai's.
     */
    public function color(): string
    {
        return match ($this) {
            self::HOME => 'var(--knust-d4, var(--tblr-teal))',
            self::WORK => 'var(--knust-d5, var(--tblr-orange))',
            self::ASSEMBLY => 'var(--knust-d6, var(--tblr-pink))',
            self::CUSTOMER => 'var(--knust-d3, var(--tblr-purple))',
            self::OTHER => 'var(--knust-map-marker, var(--tblr-primary))',
        };
    }
}
