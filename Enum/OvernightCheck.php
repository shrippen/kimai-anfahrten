<?php

namespace KimaiPlugin\MileageBundle\Enum;

/**
 * What Dawarich says about a night that the trips show as an overnight stay.
 */
enum OvernightCheck
{
    /** A visit over midnight at the place of the stay. */
    case CONFIRMED;
    /** A visit over midnight at home or the workplace. */
    case CONTRADICTED;
    /** No visit of that night. */
    case UNKNOWN;
    /** Dawarich gave no answer or an error. */
    case UNAVAILABLE;
}
