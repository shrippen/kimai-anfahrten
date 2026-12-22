<?php

namespace KimaiPlugin\MileageBundle\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Who may see, change, delete and approve whose trips. Pages, API and menu ask here.
 */
class TeamService
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly AuthorizationCheckerInterface $auth,
    ) {
    }

    /**
     * Users the current user may see in the team report, sorted by name.
     *
     * @return User[]
     */
    public function visibleUsers(User $current): array
    {
        if ($this->auth->isGranted('view_other_mileage') || $this->auth->isGranted('approve_other_mileage')) {
            $users = $this->userRepository->findBy(['enabled' => true]);
        } else {
            $users = [$current->getId() => $current];
            foreach ($current->getTeams() as $team) {
                if (!$current->isTeamleadOf($team)) {
                    continue;
                }
                foreach ($team->getUsers() as $member) {
                    $users[$member->getId()] = $member;
                }
            }
            $users = array_values($users);
        }

        usort($users, static fn (User $a, User $b) => strcasecmp((string) $a->getDisplayName(), (string) $b->getDisplayName()));

        return $users;
    }

    /**
     * Own trips; everybody with view_other/edit_other; team leads (view_team_mileage) their members.
     */
    public function canView(?UserInterface $current, ?User $owner): bool
    {
        if ($owner === null || !$current instanceof User) {
            return false;
        }
        if ($owner === $current || $this->auth->isGranted('view_other_mileage') || $this->auth->isGranted('edit_other_mileage')) {
            return true;
        }

        return $this->auth->isGranted('view_team_mileage') && $current->isTeamleadOfUser($owner);
    }

    public function canEdit(?UserInterface $current, ?User $owner): bool
    {
        return $this->auth->isGranted($owner === $current ? 'edit_own_mileage' : 'edit_other_mileage');
    }

    public function canDelete(?UserInterface $current, ?User $owner): bool
    {
        return $this->auth->isGranted($owner === $current ? 'delete_own_mileage' : 'delete_other_mileage');
    }

    /**
     * Close and reopen a month.
     */
    public function canLock(?UserInterface $current, User $owner): bool
    {
        return $this->auth->isGranted('lock_mileage') && ($owner === $current || $this->auth->isGranted('edit_other_mileage'));
    }

    public function canApprove(User $current, User $member): bool
    {
        if ($this->auth->isGranted('approve_other_mileage')) {
            return true;
        }

        // Team leads approve their members, never themselves.
        return $member !== $current && $this->auth->isGranted('approve_mileage') && $current->isTeamleadOfUser($member);
    }

    public function canSeeTeam(): bool
    {
        return $this->auth->isGranted('approve_mileage') || $this->auth->isGranted('approve_other_mileage')
            || $this->auth->isGranted('view_other_mileage') || $this->auth->isGranted('view_team_mileage');
    }
}
