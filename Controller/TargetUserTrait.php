<?php

namespace KimaiPlugin\MileageBundle\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use KimaiPlugin\MileageBundle\Service\TeamService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * The user a page or API call is about. What the current user may do there, TeamService decides.
 */
trait TargetUserTrait
{
    private TeamService $rights;

    #[Required]
    public function setRights(TeamService $rights): void
    {
        $this->rights = $rights;
    }

    protected function getTargetUser(Request $request, UserRepository $userRepository): User
    {
        /** @var User $current */
        $current = $this->getUser();
        $userId = $request->query->getInt('user');

        if ($userId <= 0 || $userId === $current->getId()) {
            return $current;
        }

        $user = $userRepository->find($userId);
        if (!$user instanceof User || !$this->canViewTripsOf($user)) {
            // same answer for unknown and foreign users: do not reveal which ids exist
            throw new AccessDeniedException('You cannot view this user.');
        }

        return $user;
    }

    protected function canViewTripsOf(?User $user): bool
    {
        return $this->rights->canView($this->getUser(), $user);
    }

    protected function canEditTripsOf(?User $user): bool
    {
        return $this->rights->canEdit($this->getUser(), $user);
    }

    protected function canDeleteTripsOf(?User $user): bool
    {
        return $this->rights->canDelete($this->getUser(), $user);
    }
}
