<?php

namespace RingleSoft\LaravelProcessApproval\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RingleSoft\LaravelProcessApproval\Enums\ApprovalStatusEnum;
use RingleSoft\LaravelProcessApproval\Exceptions\ApprovalFlowExistsException;
use RingleSoft\LaravelProcessApproval\Models\ProcessApprovalFlow;
use RingleSoft\LaravelProcessApproval\ProcessApproval;
use RingleSoft\LaravelProcessApproval\Tests\TestCase;
use Workbench\App\Models\GroupedTestModel;
use Workbench\App\Models\TestModel;

class FlowGroupTest extends TestCase
{
    use RefreshDatabase;

    // ---------- schema ----------

    public function testGroupColumnExistsAndIsNullable(): void
    {
        $this->assertTrue(Schema::hasColumn('process_approval_flows', 'group'));
        $flow = (new ProcessApproval())->createFlow('Plain', TestModel::class);
        $this->assertNull($flow->fresh()->group);
    }

    public function testDatabaseRejectsDuplicateNamedGroupsForAModel(): void
    {
        $row = ['name' => 'x', 'approvable_type' => TestModel::class, 'group' => 'g', 'created_at' => now(), 'updated_at' => now()];
        DB::table('process_approval_flows')->insert($row);
        $this->expectException(QueryException::class);
        DB::table('process_approval_flows')->insert($row);
    }

    public function testMigrationUpgradesExistingDataAndRollsBack(): void
    {
        $migration = include __DIR__ . '/../../database/migrations/6_add_group_to_process_approval_flows_table.php';
        // Simulate an installation from before this feature
        $migration->down();
        $this->assertFalse(Schema::hasColumn('process_approval_flows', 'group'));
        DB::table('process_approval_flows')->insert(['name' => 'Legacy', 'approvable_type' => TestModel::class, 'created_at' => now(), 'updated_at' => now()]);
        // Upgrade
        $migration->up();
        $this->assertTrue(Schema::hasColumn('process_approval_flows', 'group'));
        $legacy = TestModel::approvalFlow();
        $this->assertNotNull($legacy, 'Existing flow must remain the default flow');
        $this->assertSame('Legacy', $legacy->name);
        $this->assertNull($legacy->group);
        $this->assertTrue(TestModel::approvalFlow() !== null && TestModel::approvalFlow('anything') === null);
        // down() is repeatable/safe when the column is already gone
        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('process_approval_flows', 'group'));
        $migration->up();
    }

    // ---------- migration 6 has not run (1.1 schema) ----------

    private function migration6(): object
    {
        return include __DIR__ . '/../../database/migrations/6_add_group_to_process_approval_flows_table.php';
    }

    public function testBehavesLikeBeforeWhenGroupMigrationHasNotRun(): void
    {
        $this->login();
        Log::spy();
        $migration = $this->migration6();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('process_approval_flows', 'group'));

        // Default flows work (seeding, lookups, requiresApproval, duplicate guard)
        GroupedTestModel::seedDefault();
        $this->assertCount(3, GroupedTestModel::approvalFlow()->steps);
        $this->assertTrue(GroupedTestModel::requiresApproval());
        $this->assertNull(GroupedTestModel::approvalFlow('high-value'));
        try {
            (new ProcessApproval())->createFlow('dup', GroupedTestModel::class);
            $this->fail('Expected ApprovalFlowExistsException');
        } catch (ApprovalFlowExistsException) {
        }

        // A model whose hook asks for a group simply follows the default flow
        $big = GroupedTestModel::make(9000);
        $this->assertSame([1, 2, 3], $big->snapshotRoleIds());
        $this->assertSame([1, 2, 3], $big->approvalFlowSteps()->pluck('role_id')->all());

        // The whole lifecycle works
        $big->submit();
        $big = $big->fresh();
        foreach ([1, 2, 3] as $role) {
            $this->actingAsNextApprover($big);
            $big->approve();
            $big = $big->fresh();
        }
        $this->assertTrue($big->isApprovalCompleted());

        // Groups cannot be created yet and say why
        try {
            (new ProcessApproval())->createFlow('High', GroupedTestModel::class, 'high-value');
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('php artisan migrate', $e->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('process_approval_flows', 'group'));

        // One warning per process, not one per query
        Log::shouldHaveReceived('warning')->once();

        // Running the migration enables groups without a restart
        $migration->up();
        (new ProcessApproval())->createFlow('High', GroupedTestModel::class, 'high-value');
        $this->assertNotNull(GroupedTestModel::approvalFlow('high-value'));
        $this->assertNotNull(GroupedTestModel::approvalFlow(), 'Existing flow stays the default flow');
    }

    public function testGroupedFlowsAreIgnoredByPlainModelsWithoutMigrationToo(): void
    {
        $this->migration6()->down();
        TestModel::seedSteps();
        $model = TestModel::createSample()->refresh();
        $this->assertSame([1, 2, 3], collect($model->approvalStatus->steps)->pluck('role_id')->all());
        $this->migration6()->up();
    }

    // ---------- creating flows ----------

    public function testDefaultAndGroupedFlowsCoexist(): void
    {
        $service = new ProcessApproval();
        $default = $service->createFlow('Default', TestModel::class);
        $high = $service->createFlow('High', TestModel::class, 'high-value');
        $low = $service->createFlow('Low', TestModel::class, 'low-value');

        $this->assertNotEquals($default->id, $high->id);
        $this->assertSame($default->id, TestModel::approvalFlow()->id);
        $this->assertSame($high->id, TestModel::approvalFlow('high-value')->id);
        $this->assertSame($low->id, TestModel::approvalFlow('low-value')->id);
        $this->assertNull(TestModel::approvalFlow('missing'));
    }

    public function testDuplicateDefaultFlowStillRejected(): void
    {
        $service = new ProcessApproval();
        $service->createFlow('Default', TestModel::class);
        $this->expectException(ApprovalFlowExistsException::class);
        $service->createFlow('Default 2', TestModel::class);
    }

    public function testDuplicateDefaultFlowRejectedEvenWhenGroupsExist(): void
    {
        $service = new ProcessApproval();
        $service->createFlow('High', TestModel::class, 'high-value');
        $service->createFlow('Default', TestModel::class);
        $this->expectException(ApprovalFlowExistsException::class);
        $service->createFlow('Default 2', TestModel::class, '  ');
    }

    public function testDuplicateGroupRejected(): void
    {
        $service = new ProcessApproval();
        $service->createFlow('High', TestModel::class, 'high-value');
        $this->expectException(ApprovalFlowExistsException::class);
        $this->expectExceptionMessage('high-value');
        $service->createFlow('High 2', TestModel::class, ' high-value ');
    }

    public function testSameGroupAllowedForDifferentModels(): void
    {
        $service = new ProcessApproval();
        $service->createFlow('A', TestModel::class, 'high-value');
        $b = $service->createFlow('B', GroupedTestModel::class, 'high-value');
        $this->assertSame($b->id, GroupedTestModel::approvalFlow('high-value')->id);
    }

    public function testGroupIsTrimmedAndBlankMeansDefault(): void
    {
        $service = new ProcessApproval();
        $this->assertSame('g', $service->createFlow('G', TestModel::class, '  g ')->group);
        $this->assertNull($service->createFlow('D', TestModel::class, '   ')->group);
    }

    public function testStepsCanBeAddedToGroupedFlows(): void
    {
        $service = new ProcessApproval();
        $flow = $service->createFlow('High', TestModel::class, 'high-value');
        $service->createStep($flow->id, 4, 'APPROVE');
        $this->assertCount(1, TestModel::approvalFlow('high-value')->steps);
        $this->assertNull(TestModel::approvalFlow());
    }

    public function testMakeApprovableWithGroup(): void
    {
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $this->assertCount(3, GroupedTestModel::approvalFlow()->steps);
        $high = GroupedTestModel::approvalFlow('high-value');
        $this->assertCount(2, $high->steps);
        $this->assertSame('high-value', $high->group);
        $this->assertStringContainsString('(high-value)', $high->name);
        $this->assertStringNotContainsString('(', GroupedTestModel::approvalFlow()->name);
        GroupedTestModel::makeApprovable([1], 'Explicit name', 'other');
        $this->assertSame('Explicit name', GroupedTestModel::approvalFlow('other')->name);
    }

    public function testFailedMakeApprovableWithDuplicateGroupRollsBack(): void
    {
        GroupedTestModel::seedHighValue();
        try {
            GroupedTestModel::seedHighValue();
            $this->fail('Expected exception');
        } catch (ApprovalFlowExistsException) {
        }
        $this->assertSame(1, ProcessApprovalFlow::query()->where('group', 'high-value')->count());
        $this->assertCount(2, GroupedTestModel::approvalFlow('high-value')->steps);
    }

    // ---------- requiresApproval ----------

    public function testRequiresApproval(): void
    {
        $this->assertFalse(GroupedTestModel::requiresApproval());
        $this->assertFalse(GroupedTestModel::requiresApproval('high-value'));
        GroupedTestModel::seedHighValue();
        $this->assertFalse(GroupedTestModel::requiresApproval(), 'No default flow');
        $this->assertTrue(GroupedTestModel::requiresApproval('high-value'));
        $this->assertFalse(GroupedTestModel::requiresApproval('unknown'), 'Falls back to the (missing) default flow');
        GroupedTestModel::seedDefault();
        $this->assertTrue(GroupedTestModel::requiresApproval());
        $this->assertTrue(GroupedTestModel::requiresApproval('unknown'), 'Falls back to the default flow');
    }

    // ---------- step selection ----------

    public function testRecordsGetStepsOfTheirGroup(): void
    {
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();

        $small = GroupedTestModel::make(100);
        $big = GroupedTestModel::make(9000);

        $this->assertSame([1, 2, 3], $small->snapshotRoleIds());
        $this->assertSame([4, 3], $big->snapshotRoleIds());
        $this->assertSame([1, 2, 3], $small->approvalFlowSteps()->pluck('role_id')->all());
        $this->assertSame([4, 3], $big->approvalFlowSteps()->pluck('role_id')->all());

        // Snapshot step ids belong to the right flows
        $bigFlowStepIds = GroupedTestModel::approvalFlow('high-value')->steps->pluck('id')->all();
        $this->assertSame($bigFlowStepIds, collect($big->approvalStatus->steps)->pluck('id')->all());
        $smallFlowStepIds = GroupedTestModel::approvalFlow()->steps->pluck('id')->all();
        $this->assertSame($smallFlowStepIds, collect($small->approvalStatus->steps)->pluck('id')->all());
    }

    public function testModelWithoutHookIgnoresGroupedFlows(): void
    {
        // Backward compatibility: a model that doesn't override the hook only ever sees its default flow
        TestModel::seedSteps();
        (new ProcessApproval())->createFlow('Extra', TestModel::class, 'high-value');
        $extra = TestModel::approvalFlow('high-value');
        (new ProcessApproval())->createStep($extra->id, 4, 'APPROVE');

        $model = TestModel::createSample()->refresh();
        $this->assertSame([1, 2, 3], collect($model->approvalStatus->steps)->pluck('role_id')->all());
        $this->assertSame([1, 2, 3], $model->approvalFlowSteps()->pluck('role_id')->all());
        $this->assertNull($model->approvalFlowGroup());
    }

    public function testUnknownGroupFallsBackToDefaultFlow(): void
    {
        GroupedTestModel::seedDefault();
        $model = GroupedTestModel::make(100, 'unknown-group');
        $this->assertSame([1, 2, 3], $model->snapshotRoleIds());
    }

    public function testBlankGroupMeansDefaultFlow(): void
    {
        GroupedTestModel::seedDefault();
        $model = GroupedTestModel::make(100, 'blank-group');
        $this->assertSame([1, 2, 3], $model->snapshotRoleIds());
    }

    public function testUnknownGroupWithoutDefaultFlowHasNoSteps(): void
    {
        // Same as a model that has no flow at all
        $model = GroupedTestModel::make(100, 'unknown-group');
        $this->assertSame([], $model->snapshotRoleIds());
    }

    public function testExistingGroupWithoutStepsIsNotReplacedByDefault(): void
    {
        GroupedTestModel::seedDefault();
        GroupedTestModel::makeApprovable([], null, 'high-value'); // "no approval needed above the threshold"
        $model = GroupedTestModel::make(9000);
        $this->assertSame([], $model->snapshotRoleIds());
    }

    public function testGroupedStepsOnlyContainTheirOwnFlowWhenGroupMissingFromDefaultOnly(): void
    {
        GroupedTestModel::seedHighValue();       // only a grouped flow exists
        $small = GroupedTestModel::make(100);    // default group => no default flow => no steps
        $big = GroupedTestModel::make(9000);
        $this->assertSame([], $small->snapshotRoleIds());
        $this->assertSame([4, 3], $big->snapshotRoleIds());
    }

    public function testInFlightRecordsKeepTheirSnapshotWhenFlowsChange(): void
    {
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $big = GroupedTestModel::make(9000);
        $before = $big->approvalStatus->steps;

        (new ProcessApproval())->createStep(GroupedTestModel::approvalFlow('high-value')->id, 1, 'APPROVE');
        (new ProcessApproval())->createStep(GroupedTestModel::approvalFlow()->id, 1, 'APPROVE');

        $this->assertSame($before, $big->fresh()->approvalStatus->steps);
    }

    // ---------- lifecycle ----------

    public function testFullLifecycleOnGroupedFlow(): void
    {
        $this->login();
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $model = GroupedTestModel::make(9000);

        $this->assertSame(4, (int)$model->nextApprovalStep()->role_id);
        $model->submit();
        $model = $model->fresh();
        $this->assertTrue($model->isSubmitted());
        $this->assertFalse($model->isApprovalCompleted());

        $this->actingAsNextApprover($model);
        $model->approve('first');
        $model = $model->fresh();
        $this->assertSame(3, (int)$model->nextApprovalStep()->role_id);
        $this->assertFalse($model->isApprovalCompleted());

        $this->actingAsNextApprover($model);
        $model->approve('second');
        $model = $model->fresh();
        $this->assertTrue($model->isApprovalCompleted());
        $this->assertSame(ApprovalStatusEnum::APPROVED->value, $model->approvalStatus->status);
        $this->assertNull($model->nextApprovalStep());
    }

    public function testFullLifecycleOnDefaultFlowUnaffectedByGroupedFlow(): void
    {
        $this->login();
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $model = GroupedTestModel::make(100);
        $model->submit();
        $model = $model->fresh();
        foreach ([1, 2, 3] as $role) {
            $this->assertSame($role, (int)$model->nextApprovalStep()->role_id);
            $this->actingAsNextApprover($model);
            $model->approve();
            $model = $model->fresh();
        }
        $this->assertTrue($model->isApprovalCompleted());
    }

    public function testUserOfTheOtherGroupCannotApprove(): void
    {
        $this->login();
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $big = GroupedTestModel::make(9000);
        $big->submit();
        // Role 1 is the first step of the DEFAULT flow, not of the high-value flow (role 4)
        $user = \Workbench\App\Models\User::query()->create(['name' => 'HOD', 'email' => 'hod2@test.com', 'password' => bcrypt('x')]);
        $user->roles()->sync([1]);
        Auth::login($user);
        $this->expectException(\RingleSoft\LaravelProcessApproval\Exceptions\UnauthorizedApproverException::class);
        $big->fresh()->approve();
    }

    public function testSubmitRecordsAFirstStepOfTheRecordsFlow(): void
    {
        $this->login();
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $big = GroupedTestModel::make(9000);
        $approval = $big->submit();
        $this->assertSame(
            GroupedTestModel::approvalFlow('high-value')->steps->first()->id,
            $approval->process_approval_flow_step_id
        );
    }

    // ---------- refreshApprovalSteps ----------

    public function testRefreshApprovalStepsFollowsChangedAttributes(): void
    {
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $model = GroupedTestModel::make(100);
        $this->assertSame([1, 2, 3], $model->snapshotRoleIds());

        // Without a refresh the snapshot is kept
        $model->update(['amount' => 9000]);
        $this->assertSame([1, 2, 3], $model->fresh()->snapshotRoleIds());

        $this->assertTrue($model->refreshApprovalSteps());
        $this->assertSame([4, 3], $model->fresh()->snapshotRoleIds());
        $this->assertSame([4, 3], $model->snapshotRoleIds());

        $model->update(['amount' => 10]);
        $this->assertTrue($model->refreshApprovalSteps());
        $this->assertSame([1, 2, 3], $model->fresh()->snapshotRoleIds());
        $this->assertSame(ApprovalStatusEnum::CREATED->value, $model->fresh()->approvalStatus->status);
    }

    public function testRefreshApprovalStepsRefusedOnceSubmitted(): void
    {
        $this->login();
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $model = GroupedTestModel::make(100);
        $model->submit();
        $model->update(['amount' => 9000]);
        $this->assertFalse($model->fresh()->refreshApprovalSteps());
        $this->assertSame([1, 2, 3], $model->fresh()->snapshotRoleIds());
    }

    public function testRefreshApprovalStepsRefusedWithApprovalHistory(): void
    {
        $this->login();
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $model = GroupedTestModel::make(100);
        $model->submit();
        $model = $model->fresh();
        $this->actingAsNextApprover($model);
        $model->approve();
        $model = $model->fresh();
        $this->actingAsNextApprover($model);
        $model->return('back'); // returned: history remains
        $model = $model->fresh();
        $this->assertTrue($model->approvals()->exists());
        $model->update(['amount' => 9000]);
        $this->assertFalse($model->refreshApprovalSteps());
        $this->assertSame([1, 2, 3], $model->fresh()->snapshotRoleIds());
    }

    public function testRefreshApprovalStepsRefusedWhenReturnedToCreatorWithHistory(): void
    {
        $this->login();
        GroupedTestModel::seedDefault();
        GroupedTestModel::seedHighValue();
        $model = GroupedTestModel::make(100);
        $model->submit();
        $model = $model->fresh();
        $this->actingAsNextApprover($model);
        $model->return('back to creator'); // first step: no previous step, status goes back to Created
        $model = $model->fresh();
        $this->assertSame(ApprovalStatusEnum::CREATED->value, $model->approvalStatus->status);
        $this->assertTrue($model->approvals()->exists());
        $model->update(['amount' => 9000]);
        $this->assertFalse($model->refreshApprovalSteps());
        $this->assertSame([1, 2, 3], $model->fresh()->snapshotRoleIds());
    }

    public function testRefreshApprovalStepsRefusedWithoutStatus(): void
    {
        $model = new GroupedTestModel();
        $this->assertFalse($model->refreshApprovalSteps());
    }

    // ---------- command ----------

    public function testFlowCommandCreatesDefaultFlowAsBefore(): void
    {
        $this->artisan('process-approval:flow', ['action' => 'add', 'params' => GroupedTestModel::class])->assertSuccessful();
        $flow = GroupedTestModel::approvalFlow();
        $this->assertNotNull($flow);
        $this->assertNull($flow->group);
        $this->assertSame('Grouped Test Model', $flow->name);
    }

    public function testFlowCommandCreatesGroupedFlow(): void
    {
        $this->artisan('process-approval:flow', ['action' => 'add', 'params' => GroupedTestModel::class, '--group' => 'high-value'])->assertSuccessful();
        $flow = GroupedTestModel::approvalFlow('high-value');
        $this->assertNotNull($flow);
        $this->assertSame('Grouped Test Model (high-value)', $flow->name);
        $this->assertNull(GroupedTestModel::approvalFlow());
    }
}
