<?php

namespace KimaiPlugin\MileageBundle\Tests\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use KimaiPlugin\MileageBundle\Service\TeamService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class TeamServiceTest extends TestCase
{
    private function service(string ...$granted): TeamService
    {
        $auth = $this->createMock(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->willReturnCallback(static fn (string $permission) => \in_array($permission, $granted, true));

        return new TeamService($this->createMock(UserRepository::class), $auth);
    }

    public function testEverybodySeesTheirOwnTrips(): void
    {
        $user = new User(1);

        self::assertTrue($this->service()->canView($user, $user));
        self::assertFalse($this->service()->canView($user, new User(2)));
        self::assertFalse($this->service('view_other_mileage')->canView(null, $user));
        self::assertFalse($this->service('view_other_mileage')->canView($user, null));
    }

    public function testTeamLeadsSeeOnlyTheirMembers(): void
    {
        $lead = new User(1);
        $member = new User(2);
        $lead->setMembers($member);

        self::assertTrue($this->service('view_team_mileage')->canView($lead, $member));
        self::assertFalse($this->service('view_team_mileage')->canView($lead, new User(3)));
        self::assertFalse($this->service()->canView($lead, $member));
    }

    public function testChangingAndDeletingNeedTheirOwnPermission(): void
    {
        $user = new User(1);
        $other = new User(2);

        $own = $this->service('edit_own_mileage', 'delete_own_mileage');
        self::assertTrue($own->canEdit($user, $user));
        self::assertTrue($own->canDelete($user, $user));
        self::assertFalse($own->canEdit($user, $other));
        self::assertFalse($own->canDelete($user, $other));

        $edit = $this->service('edit_other_mileage');
        self::assertTrue($edit->canEdit($user, $other));
        self::assertFalse($edit->canEdit($user, $user));
        self::assertFalse($edit->canDelete($user, $other));
    }

    public function testClosingAMonthOfOthersNeedsBothPermissions(): void
    {
        $user = new User(1);
        $other = new User(2);

        self::assertTrue($this->service('lock_mileage')->canLock($user, $user));
        self::assertFalse($this->service('lock_mileage')->canLock($user, $other));
        self::assertTrue($this->service('lock_mileage', 'edit_other_mileage')->canLock($user, $other));
        self::assertFalse($this->service('edit_other_mileage')->canLock($user, $other));
    }
}
