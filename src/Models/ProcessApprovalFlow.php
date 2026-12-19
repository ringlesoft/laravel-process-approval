<?php

namespace RingleSoft\LaravelProcessApproval\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Pagination\LengthAwarePaginator;
use RingleSoft\LaravelProcessApproval\Traits\UsesProcessApprovalUuids;

class ProcessApprovalFlow extends Model
{
    use UsesProcessApprovalUuids;

    protected $guarded = ['id'];
    protected $with = ['steps'];

    public static function getList(): \Illuminate\Contracts\Pagination\LengthAwarePaginator|LengthAwarePaginator|array
    {
        return self::query()->paginate();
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
        $column = $this->qualifyColumn('group');
        return $group === null ? $query->whereNull($column) : $query->where($column, $group);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ProcessApprovalFlowStep::class);
    }
}
