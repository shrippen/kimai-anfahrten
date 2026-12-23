<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Entity\User;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\Trip;
use KimaiPlugin\MileageBundle\Enum\OvernightCheck;
use KimaiPlugin\MileageBundle\Repository\PlaceRepository;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Checks an overnight stay the meal allowance inferred from the places against the visits Dawarich detected:
 * a visit over midnight at the place the leg arrived at confirms it, one at home or the workplace contradicts it.
 * Only a confirmation or a flag — the stay itself comes from the trips. Without an answer from Dawarich the night is
 * flagged, too: it may have been at home.
 */
class OvernightVisitChecker
{
    /** After so many requests in a row without an answer the server counts as down: each waits for its timeout. */
    private const MAX_UNANSWERED = 3;

    /** @var array<int, int> user id => requests in a row without an answer */
    private array $unanswered = [];

    public function __construct(
        private readonly DawarichClient $dawarichClient,
        private readonly MileageConfiguration $configuration,
        private readonly PlaceRepository $placeRepository,
        private readonly DistanceCalculator $distanceCalculator,
    ) {
    }

    /**
     * @return (callable(Trip, \DateTimeImmutable, \DateTimeImmutable): OvernightCheck)|null null without Dawarich
     */
    public function forUser(User $user): ?callable
    {
        if (!$this->configuration->isDawarichConfigured($user)) {
            return null;
        }
        $places = null;

        return function (Trip $leg, \DateTimeImmutable $arrival, \DateTimeImmutable $departure) use ($user, &$places): OvernightCheck {
            $places ??= $this->placeRepository->findByUser($user);
            $timezone = $user->getDateTimezone();
            $home = HomePeriods::during($places, $arrival->setTimezone($timezone), $departure->setTimezone($timezone));

            return $this->check($user, $leg, $arrival, $departure, $home);
        };
    }

    /**
     * @param Place[] $homeAndWork
     */
    public function check(User $user, Trip $leg, \DateTimeImmutable $arrival, \DateTimeImmutable $departure, array $homeAndWork): OvernightCheck
    {
        $at = $leg->getEndCoordinates() ?? ($leg->getEndPlace() !== null ? [$leg->getEndPlace()->getLatitude(), $leg->getEndPlace()->getLongitude()] : null);
        if ($at === null) {
            return OvernightCheck::UNKNOWN;
        }
        if (($this->unanswered[$user->getId()] ?? 0) >= self::MAX_UNANSWERED) {
            return OvernightCheck::UNAVAILABLE;
        }

        try {
            $visits = $this->dawarichClient->fetchVisits($user, $arrival->modify('-1 hour'), $departure);
            $timezone = $user->getDateTimezone();
        } catch (\Exception $e) {
            $answered = !$e->getPrevious() instanceof TransportExceptionInterface;
            $this->unanswered[$user->getId()] = $answered ? 0 : ($this->unanswered[$user->getId()] ?? 0) + 1;

            return OvernightCheck::UNAVAILABLE;
        }

        $this->unanswered[$user->getId()] = 0;

        $result = OvernightCheck::UNKNOWN;
        foreach ($visits as $visit) {
            $start = (new \DateTimeImmutable('@' . $visit['start']))->setTimezone($timezone);
            $end = (new \DateTimeImmutable('@' . $visit['end']))->setTimezone($timezone);
            if ($start->format('Y-m-d') === $end->format('Y-m-d')) {
                continue; // not over night
            }
            $point = new GpsPoint($visit['latitude'], $visit['longitude']);
            foreach ($homeAndWork as $place) {
                if (1000 * $this->distanceCalculator->haversine($point, new GpsPoint($place->getLatitude(), $place->getLongitude())) <= $place->getRadius()) {
                    return OvernightCheck::CONTRADICTED;
                }
            }
            if (1000 * $this->distanceCalculator->haversine($point, new GpsPoint($at[0], $at[1])) <= $this->configuration->getPlaceRadius()) {
                $result = OvernightCheck::CONFIRMED;
            }
        }

        return $result;
    }
}
