<?php

namespace RingleSoft\LaravelProcessApproval\Traits;

use Exception;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RingleSoft\LaravelProcessApproval\Contracts\ApprovableModel;
use RingleSoft\LaravelProcessApproval\Contracts\RoleResolver;
use RingleSoft\LaravelProcessApproval\Contracts\UserResolver;
use RingleSoft\LaravelProcessApproval\DataObjects\ApprovalStatusStepData;
use RingleSoft\LaravelProcessApproval\Enums\ApprovalActionEnum;
use RingleSoft\LaravelProcessApproval\Enums\ApprovalStatusEnum;
use RingleSoft\LaravelProcessApproval\Enums\ApprovalTypeEnum;
use RingleSoft\LaravelProcessApproval\Events\ProcessApprovalCompletedEvent;
use RingleSoft\LaravelProcessApproval\Events\ProcessApprovedEvent;
use RingleSoft\LaravelProcessApproval\Events\ProcessDiscardedEvent;
use RingleSoft\LaravelProcessApproval\Events\ProcessRejectedEvent;
use RingleSoft\LaravelProcessApproval\Events\ProcessReturnedEvent;
use RingleSoft\LaravelProcessApproval\Events\ProcessSubmittedEvent;
use RingleSoft\LaravelProcessApproval\Exceptions\ApprovalCompletedCallbackFailedException;
use RingleSoft\LaravelProcessApproval\Exceptions\ApprovalsPausedException;
use RingleSoft\LaravelProcessApproval\Exceptions\NoFurtherApprovalStepsException;
use RingleSoft\LaravelProcessApproval\Exceptions\RequestAlreadySubmittedException;
use RingleSoft\LaravelProcessApproval\Exceptions\RequestNotSubmittedException;
use RingleSoft\LaravelProcessApproval\Exceptions\UnauthorizedApproverException;
use RingleSoft\LaravelProcessApproval\Models\ProcessApproval;
use RingleSoft\LaravelProcessApproval\Models\ProcessApprovalFlow;
use RingleSoft\LaravelProcessApproval\Models\ProcessApprovalFlowStep;
use RingleSoft\LaravelProcessApproval\Models\ProcessApprovalStatus;
use RingleSoft\LaravelProcessApproval\View\Components\ApprovalStatusSummary;
use RuntimeException;
use Throwable;

/**
 * @mixin ApprovableModel
 * @property bool approvalsPaused
 */
trait Approvable
{
    private Collection|null $_approvalSteps = null;


    protected static function bootApprovable(): void
    {
        static::created(static function ($model) {
            if (method_exists($model, 'bypassApprovalProcess') && $model->bypassApprovalProcess()) {
                return;
            }
            $model->approvalStatus()->create([
                'steps' => $model->approvalFlowSteps()->map(function ($item) {
                    return $item->toApprovalStatusArray();
                }),
                'status' => ((property_exists($model, 'autoSubmit') && $model->autoSubmit) || (method_exists($model, 'enableAutoSubmit') && $model->enableAutoSubmit())) ? ApprovalStatusEnum::SUBMITTED->value : ApprovalStatusEnum::CREATED->value,
                'creator_id' => static::resolveActingUser()?->getAuthIdentifier(),
            ]);
        });
    }

    /**
     * Initialize the trait.
     */
    protected function initializeApprovable(): void
    {
        /**
         * Eager loading the relation to improve performance
         */
        $this->with = array_merge($this->with ?? [], ['approvalStatus','lastApproval']);
    }


    /**
     * Bypass the approval process for this model instance
     * @return bool
     */
    public function bypassApprovalProcess(): bool
    {
        return false;
    }

    /**
     * Enable auto-submit for this model instance
     * @return bool
     */
    public function enableAutoSubmit(): bool
    {
        return false;
    }

    /**
     * Get the class of this approvable
     * @return string
     */
    public static function getApprovableType(): string
    {
        return static::class;
    }

    /**
     * The group of approval flows this record follows.
     * Override this method to give records of the same model different approval steps based on some condition.
     * The group is resolved once, when the record is created (the steps are then fixed for that record), and it must
     * match the `group` of a flow created for this model. A `null` group (default) means the default flow of the model.
     * If no flow exists for the returned group, the default flow is used.
     *
     * Call `refreshApprovalSteps()` if the values the group depends on change before the record is submitted.
     * @return string|null
     */
    public function approvalFlowGroup(): ?string
    {
        return null;
    }

    /**
     * Get the flow model of this approvable
     * @param string|null $group The group of the flow. `null` returns the default flow
     * @return ProcessApprovalFlow|null
     */
    public static function approvalFlow(?string $group = null): ProcessApprovalFlow|null
    {
        return ProcessApprovalFlow::query()
            ->where('approvable_type', static::getApprovableType())
            ->forGroup($group)
            ->with('steps.role')
            ->first();
    }

    /**
     * Check if this Model requires approval
     * @param string|null $group The group of the flow. When no flow exists for the group, the default flow is checked
     * @return bool
     */
    public static function requiresApproval(?string $group = null): bool
    {
        $group = ProcessApprovalFlow::normalizeGroup($group);
        $flow = $group === null ? static::approvalFlow() : static::approvalFlow($group);
        if (!$flow && $group !== null) {
            $flow = static::approvalFlow();
        }
        if (!$flow) {
            return false;
        }
        return $flow->steps->count() > 0;
    }

    public function approvalStatus(): MorphOne
    {
        return $this->morphOne(ProcessApprovalStatus::class, 'approvable');
    }

    /**
     * Approvals relation
     * @return MorphMany
     */
    public function approvals(): MorphMany
    {
        return $this->morphMany(ProcessApproval::class, 'approvable');
    }

    /**
     * Last approval relation
     * @return MorphOne
     */
    public function lastApproval(): MorphOne
    {
        return $this->morphOne(ProcessApproval::class, 'approvable')
            ->where('approval_action', '!=', ApprovalStatusEnum::RETURNED->value)
            ->latest();
    }

    /**
     * Get the steps of the flow that applies to this record (see `approvalFlowGroup()`)
     * @return array|Collection
     */
    public function approvalFlowSteps(): array|Collection
    {
        $group = $this->effectiveApprovalFlowGroup();
        return ProcessApprovalFlowStep::query()
            ->with(['role'])
            ->join('process_approval_flows', 'process_approval_flows.id', 'process_approval_flow_steps.process_approval_flow_id')
            ->where('process_approval_flows.approvable_type', static::getApprovableType())
            ->when(
                ProcessApprovalFlow::supportsGroups(),
                static fn($query) => $group === null
                    ? $query->whereNull('process_approval_flows.group')
                    : $query->where('process_approval_flows.group', $group)
            )
            ->select('process_approval_flow_steps.*')
            ->orderBy('order', 'asc')
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * The group of the flow to use for this record: the group returned by `approvalFlowGroup()`
     * or null (the default flow) when no flow exists for that group.
     * @return string|null
     */
    protected function effectiveApprovalFlowGroup(): ?string
    {
        $group = ProcessApprovalFlow::normalizeGroup($this->approvalFlowGroup());
        if ($group === null || !ProcessApprovalFlow::supportsGroups()) {
            return null;
        }
        $groupExists = ProcessApprovalFlow::query()
            ->where('approvable_type', static::getApprovableType())
            ->forGroup($group)
            ->exists();
        return $groupExists ? $group : null;
    }

    /**
     * Re-evaluate the flow group of this record and rebuild its approval steps.
     * The steps of a record are fixed when it is created. Use this when the values that decide
     * `approvalFlowGroup()` have changed. It is only possible while the record is not yet submitted
     * and has no approval history.
     * @return bool True if the steps were rebuilt
     */
    public function refreshApprovalSteps(): bool
    {
        $status = $this->approvalStatus;
        if (!$status || $status->status !== ApprovalStatusEnum::CREATED->value || $this->approvals()->exists()) {
            return false;
        }
        $steps = collect($this->approvalFlowSteps())
            ->map(static fn(ProcessApprovalFlowStep $step) => $step->toApprovalStatusArray())
            ->values()
            ->all();
        return $status->update(['steps' => $steps]);
    }

    public static function approved(): Builder
    {
        return static::query()->whereHas('approvalStatus', static function ($q) {
            return $q->where('status', ApprovalActionEnum::APPROVED->value);
        });
    }

    public static function rejected(): Builder
    {
        return static::query()->whereHas('approvalStatus', static function ($q) {
            return $q->where('status', ApprovalActionEnum::REJECTED->value);
        });
    }

    /**
     * @return Builder
     */
    public static function discarded(): Builder
    {
        return static::query()->whereHas('approvalStatus', static function ($q) {
            return $q->where('status', ApprovalActionEnum::DISCARDED->value);
        });
    }

    /**
     * @return Builder
     */
    public static function returned(): Builder
    {
        return static::query()->whereHas('approvalStatus', static function ($q) {
            return $q->where('status', ApprovalActionEnum::RETURNED->value);
        });
    }

    /**
     * @return Builder
     */
    public static function nonSubmitted(): Builder
    {
        return static::query()->whereHas('approvalStatus', static function ($q) {
            return $q->where('status', ApprovalActionEnum::CREATED->value);
        });
    }

    /**
     * @return Builder
     */
    public static function submitted(): Builder
    {
        return static::query()->whereHas('approvalStatus', static function ($q) {
            return $q->where('status', ApprovalActionEnum::SUBMITTED->value);
        });
    }


    /**
     * @param ProcessApprovalFlowStep $step
     * @return Builder
     * @removed This method is not fully functional. Reserved for future updates
     */
    public static function waitingForStep(ProcessApprovalFlowStep $step): Builder
    {
        // Getting Steps before
        $stepsBefore = ProcessApprovalFlowStep::query()
            ->where('process_approval_flow_id', $step->process_approval_flow_id)
            ->where('id', '!=', $step->id)
            ->when(($step->order === null), function ($q) use ($step) {
                $q->where('id', '<', $step->id);
            })
            ->orderBy('order', 'asc')
            ->orderBy('id', 'asc')
            ->get();
        return static::query()
            ->whereHas('approvalStatus', static function ($q) use ($step, $stepsBefore) {
                $q->where('status', '!=', ApprovalActionEnum::APPROVED->value)
                    ->where('status', '!=', ApprovalActionEnum::CREATED->value);
                foreach ($stepsBefore as $stepBefore) {
                    $q->whereJsonContains('steps', [
                        'id' => $stepBefore->id,
                        'process_approval_action' => ApprovalActionEnum::APPROVED->value,
                    ]);
                }
                return $q->where(function ($q2) use ($step) {
                    $q2->whereJsonContains('steps', [
                        'id' => $step->id,
                        'process_approval_id' => null,
                    ])->orWhere(function ($q3) use ($step) {
                        $q3->whereJsonDoesntContain('steps', [
                            'id' => $step->id,
                            'process_approval_id' => null,
                        ])->whereJsonContains('steps', [
                            'id' => $step->id,
                            'process_approval_action' => ApprovalActionEnum::RETURNED->value,
                        ]);
                    });
                });
            });
    }

    /**
     * Check if Approval process is completed
     * @param array|null $currentSteps
     * @return bool
     */
    public function isApprovalCompleted(?array $currentSteps = null): bool
    {
        $registeredSteps = $currentSteps ? collect($currentSteps) : collect($this->approvalStatus->steps ?? []);
        if ($registeredSteps->count() > 0) {
            foreach ($registeredSteps as $item) {
                if ($item['process_approval_action'] === null || $item['process_approval_id'] === null || $item['process_approval_action'] === ApprovalStatusEnum::RETURNED->value) {
                    return false;
                }
            }
            return $registeredSteps->last()['process_approval_action'] !== ApprovalActionEnum::REJECTED->value;
        }
        return true;
    }


    /**
     * Check if approval has started
     * @return bool
     */
    public function isSubmitted(): bool
    {
        return $this->approvalStatus?->status !== ApprovalStatusEnum::CREATED->value;
    }

    /**
     * Check if this request is rejected
     * @return bool
     */
    public function isRejected(): bool
    {
        return $this->approvalStatus?->status === ApprovalStatusEnum::REJECTED->value;

    }

    /**
     * Check if this request is discarded
     * @return bool
     */
    public function isDiscarded(): bool
    {
        return $this->approvalStatus?->status === ApprovalStatusEnum::DISCARDED->value;

    }

    public function isReturned(): bool
    {
        return $this->approvalStatus?->status === ApprovalStatusEnum::RETURNED->value;
    }

    public function isPending(): bool
    {
        return $this->approvalStatus?->status === ApprovalStatusEnum::PENDING->value;
    }

    /**
     * Check if approval has started
     * @return bool
     */
    public function isApprovalStarted(): bool
    {
        return !in_array($this->approvalStatus->status, [ApprovalStatusEnum::CREATED->value, ApprovalStatusEnum::SUBMITTED->value], true);
    }

    private function nextApprovalStepId(): string|int|null
    {
        foreach (collect($this->approvalStatus->steps ?? []) as $step) {
            // Break when the first discarded step is found (approval should not go further)
            if ($step['process_approval_action'] === ApprovalActionEnum::DISCARDED->value) {
                return null;
            }
            // Not yet approved or was returned to this step
            if (
                ($step['process_approval_id'] === null || $step['process_approval_action'] === ApprovalStatusEnum::RETURNED->value) ||
                ($step['process_approval_action'] !== ApprovalActionEnum::APPROVED->value)
            ) {
                return $step['id'];
            }
        }
        return null;
    }

    /**
     * Get the next approval Step
     * @return ProcessApprovalFlowStep|null
     */
    public function nextApprovalStep(): ProcessApprovalFlowStep|null
    {
        if ($nextStepId = $this->nextApprovalStepId()) {
            return ProcessApprovalFlowStep::query()->with('role')->find($nextStepId);
        }
        return null;
    }

    /**
     * Get the previous Approval Step
     * @return ProcessApprovalFlowStep|null
     */
    public function previousApprovalStep(): ProcessApprovalFlowStep|null
    {
        $previous_id = null;
        foreach (collect($this->approvalStatus->steps ?? []) as $step) {
            if ($step['process_approval_id'] === null || $step['process_approval_action'] === ApprovalStatusEnum::RETURNED->value) {
                return ProcessApprovalFlowStep::query()->find($previous_id);
            }
            $previous_id = $step['id'];
        }
        return null;
    }


    /**
     * It makes sense if approvable requests are edited before they are submitted for approvals
     * @param Authenticatable|null $user
     * @return ProcessApproval|bool|RedirectResponse
     * @throws RequestAlreadySubmittedException
     * @throws Throwable
     */
    public function submit(Authenticatable|null $user = null): ProcessApproval|bool|RedirectResponse
    {
        if ($this->isSubmitted()) {
            throw RequestAlreadySubmittedException::create($this);
        }
        $user = $user ?? static::resolveActingUser();
        if ($this->approvalStatus->creator_id && $this->approvalStatus->creator_id !== $user?->getAuthIdentifier()) {
            throw new RuntimeException('Only the creator can submit the record');
        }
        try {
            DB::beginTransaction();
            $approval = ProcessApproval::create([
                'approvable_type' => static::getApprovableType(),
                'approvable_id' => $this->id,
                'process_approval_flow_step_id' => $this->approvalFlowSteps()?->first()?->id ?? null, // Backward compatibility
                'approval_action' => ApprovalActionEnum::SUBMITTED->value,
                'comment' => '',
                'user_id' => $user?->id,
                'approver_name' => $user?->name ?? 'Unknown'
            ]);
            $this->approvalStatus()->update(['status' => ApprovalStatusEnum::SUBMITTED]);
            if ($this->isApprovalCompleted()) {
                if (method_exists($this, 'onApprovalCompleted') && $this->onApprovalCompleted($approval)) {
                    // Approval went well, no need to rollback
                } else {
                    throw new RuntimeException('Callback action after approval failed');
                }
            }
            DB::commit();
            if ($approval) {
                ProcessSubmittedEvent::dispatch($this);
            }
            return $approval;
        } catch (Throwable $e) {
            Log::debug('Process approval failure: ', [$e]);
            DB::rollBack();
            throw $e;
        }
    }


    /**
     * Approve a request
     * @param null $comment
     * @param Authenticatable|null $user
     * @return false|Builder|Model
     * @throws NoFurtherApprovalStepsException|ApprovalCompletedCallbackFailedException|RequestNotSubmittedException|ApprovalsPausedException|Throwable
     */
    public function approve($comment = null, Authenticatable|null $user = null): ProcessApproval|bool|RedirectResponse // TODO remove the redirectResponse
    {
        if (!$this->isSubmitted()) {
            throw RequestNotSubmittedException::create($this);
        }
        $nextStep = $this->nextApprovalStep();
        if (!$nextStep) {
            throw NoFurtherApprovalStepsException::create($this);
        }
        if ($this->approvalsPaused) {
            throw ApprovalsPausedException::create($this);
        }
        $user = $user ?? static::resolveActingUser();
        $this->ensureUserCanActOnStep($user, $nextStep);
        try {
            DB::beginTransaction();
            $approval = ProcessApproval::query()->updateOrCreate([
                'approvable_type' => static::getApprovableType(),
                'approvable_id' => $this->id,
                'process_approval_flow_step_id' => $nextStep->id,
                'approval_action' => ApprovalActionEnum::APPROVED,
                'comment' => $comment,
                'user_id' => $user?->id,
                'approver_name' => $user?->name ?? 'Unknown'
            ]);
            if ($approval) {
                $this->updateStatus($nextStep->id, $approval);
                if ($this->refresh()->isApprovalCompleted()) {
                    try {
                        $approvalCompleted = $this->onApprovalCompleted($approval);
                    } catch (Exception $e) {
                        throw ApprovalCompletedCallbackFailedException::create($this, $e->getMessage());
                    }
                    if (!$approvalCompleted) {
                        throw ApprovalCompletedCallbackFailedException::create($this);
                    }
                }
            }
            DB::commit();
            if ($approval) {
                ProcessApprovedEvent::dispatch($approval);
                if ($this->isApprovalCompleted()) {
                    ProcessApprovalCompletedEvent::dispatch($this);
                }
            }
            return $approval;
        } catch (Throwable $e) {
            Log::error('Process approval failure: ', [$e]);
            DB::rollBack();
            throw $e;
        }
    }


    /**
     * Reject a request
     * @param null $comment
     * @param Authenticatable|null $user
     * @return ProcessApproval|bool
     * @throws Throwable
     */
    public function reject($comment = null, Authenticatable|null $user = null): ProcessApproval|bool
    {
        if (!$this->isSubmitted()) {
            throw RequestNotSubmittedException::create($this);
        }
        if ($this->approvalsPaused) {
            throw ApprovalsPausedException::create($this);
        }
        $user = $user ?? static::resolveActingUser();
        $nextStep = $this->nextApprovalStep();
        $this->ensureUserCanActOnStep($user, $nextStep);
        try {
            DB::beginTransaction();
            $approval = ProcessApproval::create([
                'approvable_type' => static::getApprovableType(),
                'approvable_id' => $this->id,
                'process_approval_flow_step_id' => $nextStep?->id,
                'approval_action' => ApprovalActionEnum::REJECTED,
                'comment' => $comment,
                'user_id' => $user?->id,
                'approver_name' => $user?->name ?? 'Unknown'
            ]);
            DB::commit();
            if ($approval) {
                $this->updateStatus($nextStep?->id, $approval);
                ProcessRejectedEvent::dispatch($approval);
            }
            return $approval ?? false;
        } catch (Throwable $e) {
            Log::error('Process Approval - reject: ', [$e]);
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Discard a request
     * @param $comment
     * @param Authenticatable|null $user
     * @return ApprovableModel|bool
     * @throws Throwable
     */
    public function discard($comment = null, Authenticatable|null $user = null): ProcessApproval|bool
    {
        if (!$this->isSubmitted()) {
            throw RequestNotSubmittedException::create($this);
        }
        if ($this->approvalsPaused) {
            throw ApprovalsPausedException::create($this);
        }
        $user = $user ?? static::resolveActingUser();
        $nextStep = $this->nextApprovalStep();
        $this->ensureUserCanActOnStep($user, $nextStep);
        DB::beginTransaction();
        try {
            $approval = ProcessApproval::create([
                'approvable_type' => static::getApprovableType(),
                'approvable_id' => $this->id,
                'process_approval_flow_step_id' => $nextStep?->id,
                'approval_action' => ApprovalActionEnum::DISCARDED,
                'comment' => $comment,
                'user_id' => $user?->id,
                'approver_name' => $user?->name ?? 'Unknown'
            ]);
            $this->updateStatus($nextStep?->id, $approval);
            DB::commit();
            if ($approval) {
                ProcessDiscardedEvent::dispatch($approval);
            }
            return $approval ?? false;
        } catch (Exception $e) {
            Log::error('Process Approval - discard: ', [$e]);
            DB::rollBack();
            throw $e;
        }
    }


    /**
     * Send the record back to the previous step or a specific step
     * @param null $comment
     * @param Authenticatable|null $user
     * @return ProcessApproval|bool
     * @throws RequestNotSubmittedException
     * @throws Throwable
     */
    public function return($comment = null, Authenticatable|null $user = null): ProcessApproval|bool
    {
        if (!$this->isSubmitted()) {
            throw RequestNotSubmittedException::create($this);
        }
        if ($this->approvalsPaused) {
            throw ApprovalsPausedException::create($this);
        }
        $user = $user ?? static::resolveActingUser();
        $previousStep = $this->previousApprovalStep();
        $nextStep = $this->nextApprovalStep();
        $this->ensureUserCanActOnStep($user, $nextStep);
        try {
            DB::beginTransaction();
            $approval = ProcessApproval::create([
                'approvable_type' => static::getApprovableType(),
                'approvable_id' => $this->id,
                'process_approval_flow_step_id' => $nextStep?->id,
                'approval_action' => ApprovalActionEnum::RETURNED,
                'comment' => $comment,
                'user_id' => $user?->id,
                'approver_name' => $user?->name ?? 'Unknown'
            ]);
            if ($previousStep) {
                $flag = false;
                $approvalStatusSteps = ApprovalStatusStepData::collectionFromProcessApprovalStatus($this->approvalStatus);
                $approvalStatusSteps->map(function (ApprovalStatusStepData $item) use ($previousStep, &$flag) {
                    if ($item->belongsToStep($previousStep->id)) {
                        $item->makeReturned();
                        $flag = true;
                    } else if ($flag && $item->isReturned()) {
                        $item->reset();
                    }
                    return $item;
                });
                unset($flag);

                $this->approvalStatus()->update([
                    'steps' => ApprovalStatusStepData::collectionToArray($approvalStatusSteps),
                    'status' => ApprovalStatusEnum::RETURNED->value,
                ]);
            } else {
                $this->approvalStatus()->update([
                    'status' => ApprovalStatusEnum::CREATED->value,
                ]);
            }
            DB::commit();
            if ($approval) {
                Event::dispatch(new ProcessReturnedEvent($approval));
            }
            return $approval;
        } catch (Throwable $e) {
            Log::error('Process Approval - return: ', [$e]);
            DB::rollBack();
            throw $e;
        }
    }


    /**
     * Get list of users capable of approving this request next
     * @return mixed
     */
    public function getNextApprovers(): Collection
    {
        $nextStep = $this->nextApprovalStep();
        if (!$nextStep) {
            return new Collection();
        }
        return app(RoleResolver::class)->usersWithRole($nextStep, $this);
    }

    /**
     * Check if this request can be approved by a user
     * @param Authenticatable|null $user
     * @return bool|null
     */
    public function canBeApprovedBy(Authenticatable|null $user): bool|null
    {
        $nextStep = $this->nextApprovalStep();
        return !$this->approvalsPaused && $this->isSubmitted() && $nextStep && app(RoleResolver::class)->userHasRole($user, $nextStep, $this);
    }

    /**
     * Ensure the user holds the role applicable to the given step
     * @param Authenticatable|null $user
     * @param ProcessApprovalFlowStep|null $step
     * @return void
     * @throws UnauthorizedApproverException
     */
    private function ensureUserCanActOnStep(Authenticatable|null $user, ProcessApprovalFlowStep|null $step): void
    {
        if (!$step || !app(RoleResolver::class)->userHasRole($user, $step, $this)) {
            throw UnauthorizedApproverException::create($this);
        }
    }

    /**
     * Resolve the user acting on this request
     * @return Authenticatable|null
     */
    private static function resolveActingUser(): Authenticatable|null
    {
        return app(UserResolver::class)->resolve(request());
    }

    /**
     * Check if the request can be submitted by a user
     * @param Authenticatable $user
     * @return bool|null
     */
    public function canBeSubmittedBy(Authenticatable $user): bool|null
    {
        return !$this->isSubmitted() && ($this->approvalStatus->creator_id === null || $this->approvalStatus->creator_id === $user->id);
    }


    /**
     * @return void
     * @throws Throwable
     */
    public function undoLastApproval(): void
    {
        $lastApproval = $this->approvals()->latest()->latest('id')->get()->first();
        if ($lastApproval) {
            try {
                DB::beginTransaction();
                $lastApproval->delete();
                $statusesCollection = ApprovalStatusStepData::collectionFromApprovable($this);
                $updatedStatuses = $statusesCollection->map(function (ApprovalStatusStepData $item) use ($lastApproval) {
                    if ($item->belongsToApproval($lastApproval)) {
                        $item->reset();
                    }
                    return $item;
                });
                $lastDoneStatus = $updatedStatuses->filter(function (ApprovalStatusStepData $item) {
                    return $item->isDone();
                })?->last();
                if ($lastDoneStatus) {
                    $newStatus = ApprovalStatusEnum::PENDING->value;
                } else {
                    $newStatus = ApprovalStatusEnum::SUBMITTED->value;
                }
                $this->approvalStatus()->update(['steps' => ApprovalStatusStepData::collectionToArray($updatedStatuses), 'status' => $newStatus]);// Todo Improve
                DB::commit();
            } catch (Throwable $e) {
                Log::error('Process Approval - discard: ', [$e]);
                DB::rollBack();
            }
        }
    }

    /**
     * The link for viewing the request
     * @return string|null
     */
    public function getViewLink(): string|null
    {
        if (method_exists($this, 'viewLink')) {
            return $this->viewLink();
        }
        return null;
    }

    /**
     * @param $showRole
     * @return string
     * @deprecated Use the ui component `<x-ringlesoft-approval-status-summary>` instead
     */
    public function getApprovalSummaryUI($showRole = false): string
    {
        // This is only for backwards compatibility.
        // The component `x-ringlesoft-approval-status-summary` should be used instead
        $component = new ApprovalStatusSummary($this, $showRole);
        return ($component)
            ->render()
            ->with('showRole', $showRole)
            ->with('steps', $component->steps)
            ->with('map', $component->map)
            ->toHtml();
    }

    /**
     * @param $stepId
     * @param ProcessApproval $approval
     * @return int
     */
    private function updateStatus($stepId, ProcessApproval $approval): int
    {
        $steps = ApprovalStatusStepData::collectionFromProcessApprovalStatus($this->approvalStatus);
        $current = $steps->map(static function (ApprovalStatusStepData $step) use ($stepId, $approval) {
            if ($step->belongsToStep($stepId)) {
                return $step->updateApproval($approval);
            }
            return $step;
        });
        $action = $approval->approval_action;
        if (is_a($action, ApprovalActionEnum::class)) {
            $action = $action->value;
        }
        $currentSteps = ApprovalStatusStepData::collectionToArray($current);
        if ($action === ApprovalStatusEnum::APPROVED->value && !$this->isApprovalCompleted($currentSteps)) {
            $action = ApprovalStatusEnum::PENDING->value;
        }
        return $this->approvalStatus()->update([
            'steps' => $currentSteps,
            'status' => $action
        ]);
    }


    public function getCreatorAttribute()
    {
        return $this->morphToMany(
            config('process_approval.users_model'),
            'approvable',
            'process_approval_statuses',
            'approvable_id',
            'creator_id',
            'id'
        )->latest()?->first();
    }

    /**
     * Enables pausing the approval process for intermediate actions
     * @return mixed
     */
    public function getApprovalsPausedAttribute(): mixed
    {
        if (method_exists($this, 'pauseApprovals')) {
            return $this->pauseApprovals();
        }
        return false;
    }

    /**
     * Allow Desabling the approval process
     * @return mixed
     */
    public function getApprovalsDisabledAttribute(): mixed
    {
        if (method_exists($this, 'disableApprovals')) {
            return $this->disableApprovals();
        }
        return false;
    }

    /**
     * Create approval flow for this record
     * @param array|null $steps lit of roles that should be used as approval steps
     * @param string|null $name Name of the flow
     * @param string|null $group Group of the flow (see `approvalFlowGroup()`). `null` creates the default flow
     * @return  bool
     * @throws Throwable
     */
    public static function makeApprovable(array|null $steps = null, string|null $name = null, string|null $group = null): bool
    {
        try {
            DB::BeginTransaction();
            $group = ProcessApprovalFlow::normalizeGroup($group);
            $flowName = $name ?? Str::title(static::class) . ($group !== null ? " ({$group})" : '');
            $flow = \RingleSoft\LaravelProcessApproval\Facades\ProcessApproval::createFlow($flowName, static::class, $group);
            if ($steps && count($steps) > 0) {
                $rolesModel = config('process_approval.roles_model');
                foreach ($steps as $key => $step) {
                    $roleId = null;
                    $approvalActionType = ApprovalTypeEnum::APPROVE->value;

                    if (is_int($key) && (is_string($step) || $step instanceof ApprovalTypeEnum)) {
                        $actionEnum = $step instanceof ApprovalTypeEnum ? $step : ApprovalTypeEnum::tryFrom($step);
                        if ($actionEnum !== null) {
                            $roleId = ($rolesModel)::find($key)?->id;
                            $approvalActionType = $actionEnum->value;
                        }
                    }

                    if ($roleId === null) {
                        if (is_int($key) && (is_string($step) || is_int($step))) {
                            $roleId = ($rolesModel)::find($step)?->id;
                            $approvalActionType = ApprovalTypeEnum::APPROVE->value;
                        } elseif (is_int($key) && is_array($step)) {
                            $roleId = ($rolesModel)::find($step['role_id'])?->id;
                            $approvalActionType = ApprovalTypeEnum::from($step['action'])->value ?? ApprovalTypeEnum::APPROVE->value;
                        } else {
                            $field = (is_numeric($key) || Str::isUuid((string) $key)) ? 'id' : 'name';
                            $roleId = ($rolesModel)::where($field, $key)->first()?->id;
                            $approvalActionType = ApprovalTypeEnum::from($step)->value ?? ApprovalTypeEnum::APPROVE->value;
                        }
                    }
                    if ($roleId) {
                        \RingleSoft\LaravelProcessApproval\Facades\ProcessApproval::createStep($flow->id, $roleId, $approvalActionType);
                    }
                }
            }
            DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        return true;
    }

}

