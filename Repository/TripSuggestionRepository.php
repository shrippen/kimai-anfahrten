<?php

namespace KimaiPlugin\MileageBundle\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use KimaiPlugin\MileageBundle\Entity\Place;
use KimaiPlugin\MileageBundle\Entity\TripSuggestion;
use KimaiPlugin\MileageBundle\Enum\SuggestionStatus;

/**
 * @extends ServiceEntityRepository<TripSuggestion>
 */
class TripSuggestionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TripSuggestion::class);
    }

    /**
     * @return TripSuggestion[]
     */
    public function findOpen(User $user): array
    {
        return $this->findBy(['user' => $user, 'status' => SuggestionStatus::OPEN], ['startAt' => 'ASC']);
    }

    /**
     * Open suggestions starting in [$from, $until).
     *
     * @return TripSuggestion[]
     */
    public function findOpenBetween(User $user, \DateTimeInterface $from, \DateTimeInterface $until): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.user = :user')
            ->andWhere('s.status = :status')
            ->andWhere('s.startAt >= :from')
            ->andWhere('s.startAt < :until')
            ->setParameter('user', $user)
            ->setParameter('status', SuggestionStatus::OPEN)
            ->setParameter('from', $from)
            ->setParameter('until', $until)
            ->orderBy('s.startAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Suggestions of any status that start or end at the place.
     *
     * @return list<TripSuggestion>
     */
    public function findByPlace(Place $place): array
    {
        return $this->createQueryBuilder('s')
            ->andWhere('s.startPlace = :place OR s.endPlace = :place')
            ->setParameter('place', $place)
            ->getQuery()
            ->getResult();
    }

    public function countOpen(User $user): int
    {
        return $this->count(['user' => $user, 'status' => SuggestionStatus::OPEN]);
    }

    /**
     * Start times of already known suggestions (any status) in the range, as Unix timestamps.
     *
     * @return array<int, true>
     */
    public function findKnownStarts(User $user, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('s.startAt')
            ->andWhere('s.user = :user')
            ->andWhere('s.startAt >= :from')
            ->andWhere('s.startAt <= :to')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getArrayResult();

        $known = [];
        foreach ($rows as $row) {
            $known[$row['startAt']->getTimestamp()] = true;
        }

        return $known;
    }

    public function save(TripSuggestion $suggestion, bool $flush = true): void
    {
        $this->getEntityManager()->persist($suggestion);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function flush(): void
    {
        $this->getEntityManager()->flush();
    }
}
