<?php

namespace RingleSoft\LaravelProcessApproval\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RingleSoft\LaravelProcessApproval\Exceptions\ApprovalFlowExistsException;
use RingleSoft\LaravelProcessApproval\ProcessApproval;
use RingleSoft\LaravelProcessApproval\Tests\TestCase;
use RingleSoft\LaravelProcessApproval\Traits\Approvable;

class FlowGroupUuidTest extends TestCase
{
    use RefreshDatabase;

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('process_approval.use_uuids', true);
        $app['config']->set('process_approval.load_migrations', true);
    }

    public function testGroupsWorkWithUuidMigrations(): void
    {
        $this->assertTrue(Schema::hasColumn('process_approval_flows', 'group'));
        $service = new ProcessApproval();
        $default = $service->createFlow('Default', UuidGroupedModel::class);
        $high = $service->createFlow('High', UuidGroupedModel::class, 'high-value');
        $this->assertTrue(Str::isUuid((string)$high->id));
        $service->createStep($default->id, (string)Str::uuid(), 'APPROVE');
        $service->createStep($high->id, (string)Str::uuid(), 'APPROVE');
        $service->createStep($high->id, (string)Str::uuid(), 'CHECK');

        $this->assertSame($default->id, UuidGroupedModel::approvalFlow()->id);
        $this->assertSame($high->id, UuidGroupedModel::approvalFlow('high-value')->id);

        $this->assertCount(1, (new UuidGroupedModel(['amount' => 1]))->approvalFlowSteps());
        $this->assertCount(2, (new UuidGroupedModel(['amount' => 9000]))->approvalFlowSteps());
        $this->assertTrue(UuidGroupedModel::requiresApproval('high-value'));

        $this->expectException(ApprovalFlowExistsException::class);
        $service->createFlow('High again', UuidGroupedModel::class, 'high-value');
    }
}

class UuidGroupedModel extends Model
{
    use Approvable;

    protected $table = 'uuid_grouped';
    protected $guarded = [];

    public function approvalFlowGroup(): ?string
    {
        return $this->amount >= 5000 ? 'high-value' : null;
    }
}
