<?php

namespace KimaiPlugin\MileageBundle\Enum;

/**
 * Who turns coordinates into addresses and addresses into coordinates.
 */
enum GeocoderSource: string
{
    /** The user's Dawarich; when it gives nothing, the own server if one is set. */
    case DAWARICH = 'dawarich';
    /** Only the Nominatim or Photon server of the settings. */
    case SERVER = 'server';
    case OFF = 'off';

    public function label(): string
    {
        return 'mileage.geocoder.' . $this->value;
    }
}
