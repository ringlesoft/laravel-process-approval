<?php

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;
use RingleSoft\LaravelProcessApproval\Contracts\ApprovableModel;
use RingleSoft\LaravelProcessApproval\Enums\ApprovalTypeEnum;
use RingleSoft\LaravelProcessApproval\Models\ProcessApproval;
use RingleSoft\LaravelProcessApproval\Traits\Approvable;

/**
 * Approvable whose flow depends on the amount
 */
class GroupedTestModel extends Model implements ApprovableModel
{
    use Approvable;

    protected $table = 'test_models';
    protected $guarded = [];

    public function approvalFlowGroup(): ?string
    {
        return match (true) {
            $this->description === 'unknown-group' => 'does-not-exist',
            $this->description === 'blank-group' => '   ',
            (float)$this->amount >= 5000 => 'high-value',
            default => null,
        };
    }

    public function onApprovalCompleted(ProcessApproval $approval): bool
    {
        return true;
    }

    public static function seedDefault(): void
    {
        self::makeApprovable([
            ['role_id' => 1, 'action' => ApprovalTypeEnum::CHECK->value],
            ['role_id' => 2, 'action' => ApprovalTypeEnum::CHECK->value],
            ['role_id' => 3, 'action' => ApprovalTypeEnum::APPROVE->value],
        ]);
    }

    public static function seedHighValue(): void
    {
        self::makeApprovable([
            ['role_id' => 4, 'action' => ApprovalTypeEnum::APPROVE->value],
            ['role_id' => 3, 'action' => ApprovalTypeEnum::APPROVE->value],
        ], group: 'high-value');
    }

    public static function make(float $amount, string $description = 'sample'): static
    {
        return self::create(['description' => $description, 'amount' => $amount, 'status' => 'pending'])->refresh();
    }

    public function snapshotRoleIds(): array
    {
        return collect($this->approvalStatus->steps)->map(fn($s) => $s['role_id'])->all();
    }
}
