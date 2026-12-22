<?php

namespace KimaiPlugin\MileageBundle\Enum;

/**
 * What an entry of the history is about. All but trips are logged only when amounts of a closed month change.
 */
enum AuditSubject: string
{
    case TRIP = 'trip';
    case VEHICLE = 'vehicle';
    case PLACE = 'place';
    case RENTAL = 'rental';
}
