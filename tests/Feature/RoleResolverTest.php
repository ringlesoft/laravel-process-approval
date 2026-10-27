<?php

namespace RingleSoft\LaravelProcessApproval\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use RingleSoft\LaravelProcessApproval\Contracts\RoleResolver;
use RingleSoft\LaravelProcessApproval\Exceptions\UnauthorizedApproverException;
use RingleSoft\LaravelProcessApproval\Models\ProcessApproval;
use RingleSoft\LaravelProcessApproval\Resolvers\DefaultRoleResolver;
use RingleSoft\LaravelProcessApproval\Tests\TestCase;
use Workbench\App\Models\TestModel;
use Workbench\App\Models\User;
use Workbench\App\Resolvers\DenyAllRoleResolver;

class RoleResolverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TestModel::seedSteps();
        $this->login(true);
    }

    public function testDefaultResolverIsBound(): void
    {
        $this->assertInstanceOf(DefaultRoleResolver::class, app(RoleResolver::class));
    }

    public function testDefaultResolverResolvesStepRole(): void
    {
        $testModel = TestModel::readyForApproval();
        $step = $testModel->nextApprovalStep();
        $role = app(RoleResolver::class)->resolveRole($step, $testModel);
        $this->assertEquals($step->role_id, $role->id);
    }

    public function testUserWithoutStepRoleCannotApprove(): void
    {
        $testModel = TestModel::readyForApproval();
        $accountant = $this->loginAs(2);
        $this->assertFalse($testModel->canBeApprovedBy($accountant));
        $this->expectException(UnauthorizedApproverException::class);
        try {
            $testModel->approve('Not my step');
        } finally {
            $this->assertEquals(0, $testModel->approvals()->where('approval_action', 'Approved')->count());
        }
    }

    public function testUserWithoutStepRoleCannotReject(): void
    {
        $testModel = TestModel::readyForApproval();
        $this->loginAs(2);
        $this->expectException(UnauthorizedApproverException::class);
        $testModel->reject('Not my step');
    }

    public function testUserWithoutStepRoleCannotReturn(): void
    {
        $testModel = TestModel::readyForApproval();
        $testModel->approve('First approval');
        $testModel->refresh();
        $this->loginAs(1); // HOD approved step 1, but step 2 belongs to the Accountant
        $this->expectException(UnauthorizedApproverException::class);
        $testModel->return('Not my step');
    }

    public function testUserWithoutStepRoleCannotDiscard(): void
    {
        $testModel = TestModel::readyForApproval();
        $testModel->reject('Rejected');
        $testModel->refresh();
        $this->loginAs(2);
        $this->expectException(UnauthorizedApproverException::class);
        $testModel->discard('Not my step');
    }

    public function testExplicitUserIsCheckedInsteadOfAuthenticatedUser(): void
    {
        $testModel = TestModel::readyForApproval();
        // Logged in as the HOD, who holds the role, but acting as the Accountant
        $this->expectException(UnauthorizedApproverException::class);
        $testModel->approve('Acting as someone else', User::find(2));
    }

    public function testApproveWithoutUserIsRejected(): void
    {
        $testModel = TestModel::readyForApproval();
        Auth::logout();
        $this->assertFalse($testModel->canBeApprovedBy(null));
        $this->expectException(UnauthorizedApproverException::class);
        $testModel->approve('Nobody');
    }

    public function testGetNextApproversIsEmptyWhenApprovalIsCompleted(): void
    {
        $testModel = TestModel::readyForApproval();
        foreach ($testModel->approvalFlowSteps() as $step) {
            $this->actingAsNextApprover($testModel);
            $testModel->approve('Approval for step: ' . $step->id);
            $testModel->refresh();
        }
        $this->assertTrue($testModel->isApprovalCompleted());
        $this->assertCount(0, $testModel->getNextApprovers());
    }

    public function testCustomResolverFromConfigIsUsed(): void
    {
        $testModel = TestModel::readyForApproval();
        config(['process_approval.role_resolver' => DenyAllRoleResolver::class]);

        $this->assertInstanceOf(DenyAllRoleResolver::class, app(RoleResolver::class));
        $this->assertFalse($testModel->canBeApprovedBy(User::find(1)));
        $this->assertCount(0, $testModel->getNextApprovers());
        $this->expectException(UnauthorizedApproverException::class);
        try {
            $testModel->approve('Denied by resolver');
        } finally {
            $this->assertEquals(0, ProcessApproval::query()->where('approval_action', 'Approved')->count());
        }
    }

    private function loginAs(int $userId): User
    {
        $user = User::find($userId);
        Auth::login($user);
        return $user;
    }
}
