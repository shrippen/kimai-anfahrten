<?php

namespace KimaiPlugin\MileageBundle\Service;

use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Enum\PlaceType;

/**
 * Which places are the home or workplace, and when. Outside its period such a place is one like any other:
 *
 *   Berlin until 31 July, Hamburg from 1 August
 *   March: a night in Hamburg is a journey
 *   from 31 July to 3 August without a trip: both count, because the move is somewhere in between
 */
final class HomePeriods
{
    /**
     * @param Place[] $places
     * @return list<Place> homes and workplaces that have the day in their period
     */
    public static function on(array $places, \DateTimeInterface $day): array
    {
        return self::during($places, $day, $day);
    }

    /**
     * @param Place[] $places
     * @return list<Place> homes and workplaces that have any of these days in their period
     */
    public static function during(array $places, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $first = $from->format('Y-m-d');
        $last = $to->format('Y-m-d');

        return array_values(array_filter($places, static fn (Place $place) => $place->getType()->isBase()
            && ($place->getValidFrom() === null || $place->getValidFrom()->format('Y-m-d') <= $last)
            && ($place->getValidTo() === null || $place->getValidTo()->format('Y-m-d') >= $first)));
    }

    /**
     * Whether a home starts with no other one before it. Nights there before its first day count as a journey then,
     * also if the user only forgot the right day.
     *
     * @param Place[] $places all places of the user
     */
    public static function lacksHomeBefore(Place $home, array $places): bool
    {
        if ($home->getType() !== PlaceType::HOME || $home->getValidFrom() === null) {
            return false;
        }
        $others = array_filter($places, static fn (Place $place) => $place !== $home && $place->getType() === PlaceType::HOME);

        return self::on($others, $home->getValidFrom()->modify('-1 day')) === [];
    }
}
