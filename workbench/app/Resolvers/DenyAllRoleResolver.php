<?php

namespace Workbench\App\Resolvers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use RingleSoft\LaravelProcessApproval\Contracts\ApprovableModel;
use RingleSoft\LaravelProcessApproval\Models\ProcessApprovalFlowStep;
use RingleSoft\LaravelProcessApproval\Resolvers\DefaultRoleResolver;

class DenyAllRoleResolver extends DefaultRoleResolver
{
    public function userHasRole(Authenticatable|null $user, ProcessApprovalFlowStep $step, ApprovableModel $model): bool
    {
        return false;
    }

    public function usersWithRole(ProcessApprovalFlowStep $step, ApprovableModel $model): Collection
    {
        return new Collection();
    }
}
