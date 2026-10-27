<?php

namespace RingleSoft\LaravelProcessApproval\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use RingleSoft\LaravelProcessApproval\Contracts\UserResolver;
use RingleSoft\LaravelProcessApproval\Resolvers\DefaultUserResolver;
use RingleSoft\LaravelProcessApproval\Tests\TestCase;
use RingleSoft\LaravelProcessApproval\View\Components\ApprovalActions;
use RuntimeException;
use Workbench\App\Models\TestModel;
use Workbench\App\Models\User;
use Workbench\App\Resolvers\FixedUserResolver;

class UserResolverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TestModel::seedSteps();
        $this->login(true);
    }

    protected function tearDown(): void
    {
        FixedUserResolver::$user = null;
        parent::tearDown();
    }

    public function testDefaultResolverIsBound(): void
    {
        $this->assertInstanceOf(DefaultUserResolver::class, app(UserResolver::class));
    }

    public function testDefaultResolverReturnsAuthenticatedUser(): void
    {
        $resolver = app(UserResolver::class);
        $this->assertEquals(Auth::id(), $resolver->resolve(request())?->id);
        $this->assertEquals(Auth::id(), $resolver->resolve()?->id);
    }

    public function testCustomResolverIsUsedForActions(): void
    {
        config(['process_approval.user_resolver' => FixedUserResolver::class]);
        FixedUserResolver::$user = User::find(1); // HOD
        Auth::login(User::find(2)); // Accountant, ignored by the custom resolver

        $testModel = TestModel::createSample();
        $testModel->submit();
        $testModel->refresh();
        $approval = $testModel->approve('Approved as resolved user');

        $this->assertEquals(1, $testModel->approvalStatus->creator_id);
        $this->assertEquals(1, $approval->user_id);
    }

    public function testSubmitByNonCreatorIsRejected(): void
    {
        $testModel = TestModel::createSample();
        Auth::login(User::find(2));
        $this->expectException(RuntimeException::class);
        $testModel->submit();
    }

    public function testSubmitChecksCreatorAgainstExplicitUser(): void
    {
        $testModel = TestModel::createSample();
        // Logged in as the creator, but submitting as another user
        $this->expectException(RuntimeException::class);
        $testModel->submit(User::find(2));
    }

    public function testApprovalActionsComponentUsesResolvedUser(): void
    {
        $submittedModel = TestModel::readyForApproval();
        $draftModel = TestModel::createSample();
        config(['process_approval.user_resolver' => FixedUserResolver::class]);

        FixedUserResolver::$user = User::find(1); // HOD: creator and first approver
        $this->assertTrue((new ApprovalActions($submittedModel))->userCanApprove);
        $this->assertTrue((new ApprovalActions($draftModel))->userCanSubmit);

        FixedUserResolver::$user = User::find(2); // Accountant
        $this->assertFalse((new ApprovalActions($submittedModel))->userCanApprove);
        $this->assertFalse((new ApprovalActions($draftModel))->userCanSubmit);

        FixedUserResolver::$user = null;
        $this->assertFalse((new ApprovalActions($submittedModel))->userCanApprove);
        $this->assertFalse((new ApprovalActions($draftModel))->userCanSubmit);
    }
}
