<?php

namespace KimaiPlugin\MileageBundle\Enum;

enum PlaceType: string
{
    case HOME = 'home';
    /** Erste Tätigkeitsstätte / Betriebsstätte. */
    case WORK = 'work';
    case CUSTOMER = 'customer';
    case OTHER = 'other';

    public function label(): string
    {
        return 'mileage.place.type.' . $this->value;
    }

    public function icon(): string
    {
        return match ($this) {
            self::HOME => 'fas fa-house',
            self::WORK => 'fas fa-building',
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
            self::CUSTOMER => 'var(--knust-d3, var(--tblr-purple))',
            self::OTHER => 'var(--knust-map-marker, var(--tblr-primary))',
        };
    }
}
