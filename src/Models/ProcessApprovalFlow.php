<?php

namespace RingleSoft\LaravelProcessApproval\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Pagination\LengthAwarePaginator;
use RingleSoft\LaravelProcessApproval\Traits\UsesProcessApprovalUuids;

class ProcessApprovalFlow extends Model
{
    use UsesProcessApprovalUuids;

    protected $guarded = ['id'];
    protected $with = ['steps'];

    private static bool $groupsSupported = false;
    private static bool $warned = false;

    public static function getList(): \Illuminate\Contracts\Pagination\LengthAwarePaginator|LengthAwarePaginator|array
    {
        return self::query()->paginate();
    }
    /**
     * Check if the `group` column exists, i.e. the flow groups migration has run.
     * Until it has, flows behave as before groups were introduced (only the default flow exists).
     * Only a positive result is cached, so running the migration takes effect without restarting workers.
     * @return bool
     */
    public static function supportsGroups(): bool
    {
        if (self::$groupsSupported) {
            return true;
        }
        $model = new static();
        $supported = Schema::connection($model->getConnectionName())->hasColumn($model->getTable(), 'group');
        if (!$supported && !self::$warned) {
            self::$warned = true;
            Log::warning('Process Approval: the `group` column is missing on `' . $model->getTable() . '`, so flow groups are disabled. Run `php artisan migrate` (publish the migrations again if you published them).');
        }
        return self::$groupsSupported = $supported;
    }

    /**
     * Forget the cached result of `supportsGroups()`
     * @return void
     */
    public static function flushGroupSupport(): void
    {
        self::$groupsSupported = false;
        self::$warned = false;
    }

    /**
     * Normalize a flow group. Blank values mean "no group", which is the default flow of a model.
     * Groups are compared as given (after trimming), so keep the casing consistent.
     * @param string|null $group
     * @return string|null
     */
    public static function normalizeGroup(?string $group): ?string
    {
        $group = $group === null ? null : trim($group);
        return $group === '' ? null : $group;
    }

    /**
     * Limit the query to the flows of a group. A null (or blank) group selects the default flows (no group)
     * @param Builder $query
     * @param string|null $group
     * @return Builder
     */
    public function scopeForGroup(Builder $query, ?string $group): Builder
    {
        $group = static::normalizeGroup($group);
        if (!static::supportsGroups()) {
            // Only the default flow exists until the migration runs
            return $group === null ? $query : $query->whereRaw('1 = 0');
        }
        $column = $this->qualifyColumn('group');
        return $group === null ? $query->whereNull($column) : $query->where($column, $group);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ProcessApprovalFlowStep::class);
    }
}
