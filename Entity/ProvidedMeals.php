<?php

namespace KimaiPlugin\MileageBundle\Entity;

use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use KimaiPlugin\MileageBundle\Enum\ProvidedMeal;
use KimaiPlugin\MileageBundle\Repository\ProvidedMealsRepository;

/**
 * The meals a user was provided with on one day of a business journey. Kept per day, not per trip: a day between
 * the way there and the way back has no trip.
 */
#[ORM\Entity(repositoryClass: ProvidedMealsRepository::class)]
#[ORM\Table(name: 'kimai2_ext_mileage_provided_meals')]
#[ORM\UniqueConstraint(name: 'uniq_mileage_provided_meals', columns: ['user_id', 'date'])]
class ProvidedMeals
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::INTEGER)]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $date;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $breakfast = false;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $lunch = false;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $dinner = false;

    public function __construct(User $user, \DateTimeImmutable $date)
    {
        $this->user = $user;
        $this->date = $date;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getDate(): \DateTimeImmutable
    {
        return $this->date;
    }

    /**
     * @param list<ProvidedMeal> $meals
     */
    public function setMeals(array $meals): self
    {
        $this->breakfast = \in_array(ProvidedMeal::BREAKFAST, $meals, true);
        $this->lunch = \in_array(ProvidedMeal::LUNCH, $meals, true);
        $this->dinner = \in_array(ProvidedMeal::DINNER, $meals, true);

        return $this;
    }

    /**
     * @return list<ProvidedMeal>
     */
    public function getMeals(): array
    {
        return array_values(array_filter(ProvidedMeal::cases(), fn (ProvidedMeal $meal) => match ($meal) {
            ProvidedMeal::BREAKFAST => $this->breakfast,
            ProvidedMeal::LUNCH => $this->lunch,
            ProvidedMeal::DINNER => $this->dinner,
        }));
    }
}
