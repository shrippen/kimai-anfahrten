<?php

namespace KimaiPlugin\MileageBundle\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use KimaiPlugin\MileageBundle\Entity\ProvidedMeals;
use KimaiPlugin\MileageBundle\Enum\ProvidedMeal;

/**
 * @extends ServiceEntityRepository<ProvidedMeals>
 */
class ProvidedMealsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProvidedMeals::class);
    }

    /**
     * @return array<string, list<ProvidedMeal>> keyed by day ("YYYY-MM-DD")
     */
    public function findMeals(User $user, int $year): array
    {
        return array_map(static fn (ProvidedMeals $row) => $row->getMeals(), $this->findRows($user, $year));
    }

    /**
     * Replaces the meals of the given days of one year; other days stay as they are.
     *
     * @param array<string, list<ProvidedMeal>> $days keyed by day ("YYYY-MM-DD")
     */
    public function saveMeals(User $user, int $year, array $days): void
    {
        $entityManager = $this->getEntityManager();
        $rows = $this->findRows($user, $year);
        foreach ($days as $day => $meals) {
            $row = $rows[$day] ?? null;
            if ($meals === []) {
                // a day without a provided meal has no row
                if ($row !== null) {
                    $entityManager->remove($row);
                }
                continue;
            }
            $row ??= new ProvidedMeals($user, new \DateTimeImmutable($day));
            $entityManager->persist($row->setMeals($meals));
        }
        $entityManager->flush();
    }

    /**
     * @return array<string, ProvidedMeals> keyed by day
     */
    private function findRows(User $user, int $year): array
    {
        /** @var list<ProvidedMeals> $found */
        $found = $this->createQueryBuilder('m')
            ->andWhere('m.user = :user')
            ->andWhere('m.date BETWEEN :from AND :to')
            ->setParameter('user', $user)
            ->setParameter('from', \sprintf('%04d-01-01', $year))
            ->setParameter('to', \sprintf('%04d-12-31', $year))
            ->getQuery()
            ->getResult();

        $rows = [];
        foreach ($found as $row) {
            $rows[$row->getDate()->format('Y-m-d')] = $row;
        }

        return $rows;
    }
}
