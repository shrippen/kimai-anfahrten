<?php

namespace KimaiPlugin\MileageBundle\Enum;

/**
 * A meal the employer, or somebody on their behalf, provided on a business journey.
 */
enum ProvidedMeal: string
{
    case BREAKFAST = 'breakfast';
    case LUNCH = 'lunch';
    case DINNER = 'dinner';

    public function label(): string
    {
        return 'mileage.meal.provided.' . $this->value;
    }

    /**
     * Part of the allowance for a full day that the meal takes off (§ 9 Abs. 4a Satz 8 EStG).
     */
    public function cutShare(): float
    {
        return match ($this) {
            self::BREAKFAST => 0.2,
            self::LUNCH, self::DINNER => 0.4,
        };
    }
}
