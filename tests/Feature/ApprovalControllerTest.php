<?php

namespace RingleSoft\LaravelProcessApproval\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use RingleSoft\LaravelProcessApproval\Enums\ApprovalActionEnum;
use RingleSoft\LaravelProcessApproval\Tests\TestCase;
use Workbench\App\Models\TestModel;
use Workbench\App\Models\User;

class ApprovalControllerTest extends TestCase
{
    use RefreshDatabase;

    public TestModel $testModel;

    protected function setUp(): void
    {
        parent::setUp();
        TestModel::seedSteps();
        $this->login(true);
        $this->testModel = TestModel::readyForApproval();
    }

    public function testUnauthenticatedRequestIsRejected(): void
    {
        Auth::logout();

        $this->postJson(route('ringlesoft.process-approval.approve', $this->testModel->id), [
            'model_name' => TestModel::class,
            'user_id' => 1,
        ])->assertUnauthorized();

        $this->assertEquals(0, $this->approvedCount());
    }

    public function testApproverCanApprove(): void
    {
        $this->actingAs(User::find(1));

        $this->postJson(route('ringlesoft.process-approval.approve', $this->testModel->id), [
            'model_name' => TestModel::class,
            'comment' => 'Approved over HTTP',
        ])->assertOk()->assertJson(['success' => true]);

        $approval = $this->testModel->approvals()->where('approval_action', ApprovalActionEnum::APPROVED->value)->first();
        $this->assertNotNull($approval);
        $this->assertEquals(1, $approval->user_id);
    }

    public function testUserIdInRequestIsIgnored(): void
    {
        // The Accountant can't approve the HOD's step, even when claiming to be the HOD
        $this->actingAs(User::find(2));

        $this->postJson(route('ringlesoft.process-approval.approve', $this->testModel->id), [
            'model_name' => TestModel::class,
            'user_id' => 1,
        ])->assertStatus(400)->assertJson(['success' => false]);

        $this->assertEquals(0, $this->approvedCount());
    }

    public function testRejectIsRecordedForAuthenticatedUser(): void
    {
        $this->actingAs(User::find(1));

        $this->postJson(route('ringlesoft.process-approval.reject', $this->testModel->id), [
            'model_name' => TestModel::class,
            'comment' => 'Rejected over HTTP',
            'user_id' => 2,
        ])->assertOk();

        $approval = $this->testModel->approvals()->where('approval_action', ApprovalActionEnum::REJECTED->value)->first();
        $this->assertEquals(1, $approval->user_id);
    }

    public function testNonApprovableModelNameIsRejected(): void
    {
        $this->actingAs(User::find(1));

        foreach ([User::class, 'Workbench\\App\\Models\\DoesNotExist'] as $modelName) {
            $this->postJson(route('ringlesoft.process-approval.approve', $this->testModel->id), [
                'model_name' => $modelName,
            ])->assertUnprocessable()->assertJsonValidationErrors('model_name');
        }

        $this->assertEquals(0, $this->approvedCount());
    }

    private function approvedCount(): int
    {
        return $this->testModel->approvals()->where('approval_action', ApprovalActionEnum::APPROVED->value)->count();
    }
}
