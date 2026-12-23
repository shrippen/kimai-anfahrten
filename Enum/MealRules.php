<?php

namespace KimaiPlugin\MileageBundle\Enum;

/**
 * How the meal allowance finds out that a night was at home.
 */
enum MealRules
{
    case CURRENT;
    /**
     * As until version 0.11.0: knows only the home of the trips and the profile, for all years, and without one takes the night
     * for a journey. Only to tell by how much older reports differ.
     */
    case UNTIL_0_11;
}
