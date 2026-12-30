<?php

namespace App\Services\Mdb;

use App\Models\Mdb\SurveyBatch;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class WorkflowAccess
{
    private const REVIEW_SECONDS = 120;

    public const ABILITIES = ['view', 'upload', 'edit', 'submit', 'verify', 'configure', 'analyze', 'export', 'surveyVerify', 'process', 'generate', 'prepare'];

    public const SURVEY_ROLE_ABILITIES = [
        'surveyor' => [],
        'mobile_survey_user' => [],
        'data_entry_verification_team_leader' => ['view'],
        'mdb_creation_team_leader' => ['view', 'prepare', 'export', 'generate'],
        'management_viewer' => ['view'],
        'survey_data_entry_operator' => ['view', 'upload', 'edit', 'submit'],
        'survey_data_verifier' => ['view', 'surveyVerify'],
        'mdb_generator' => ['view', 'prepare', 'export', 'generate'],
    ];

    public function allows(User $user, string $ability): bool
    {
        if (! $user->isActive() || ($user->organization_id && $user->organization?->status->value !== 'active')) {
            return false;
        }
        if ($user->hasRole('super_admin')) {
            return true;
        }
        if ($user->hasRole('project_manager') && in_array($ability, ['view', 'upload'], true)) {
            return true;
        }
        if ($ability === 'configure') {
            return false;
        }
        // Supplemental roles or direct grants cannot expand a dedicated survey role.
        // Multiple dedicated roles retain only their shared abilities.
        foreach (self::SURVEY_ROLE_ABILITIES as $role => $abilities) {
            if ($user->hasRole($role) && ! in_array($ability, $abilities, true)) {
                return false;
            }
        }

        return $user->checkPermissionTo('MdbWorkflow:'.ucfirst($ability));
    }

    public function canEdit(User $user, SurveyBatch $batch): bool
    {
        return $this->allowsForBatch($user, $batch, 'edit') && (! $batch->staged_workflow || in_array($batch->survey_status, ['entry', 'returned'], true));
    }

    public function canUpload(User $user, SurveyBatch $batch): bool
    {
        return $this->allowsForBatch($user, $batch, 'upload') && (! $batch->staged_workflow || in_array($batch->survey_status, ['entry', 'returned'], true));
    }

    public function allowsForBatch(User $user, SurveyBatch $batch, string $ability): bool
    {
        if (! $this->allows($user, $ability)) {
            return false;
        }
        if (! $batch->staged_workflow || $user->hasRole('super_admin')) {
            return true;
        }
        if ($batch->entry_assigned_to && $user->hasRole('survey_data_entry_operator') && in_array($ability, ['view', 'upload', 'edit', 'submit'], true)
            && (int) $batch->entry_assigned_to !== (int) $user->id) {
            return false;
        }
        if ($batch->survey_status !== 'awaiting_verification' && $batch->verification_assigned_to && $user->hasRole('survey_data_verifier') && in_array($ability, ['view', 'surveyVerify'], true)
            && (int) $batch->verification_assigned_to !== (int) $user->id) {
            return false;
        }
        if ($batch->mdb_assigned_to && $user->hasRole('mdb_generator') && in_array($ability, ['view', 'prepare', 'export', 'generate'], true)
            && (int) $batch->mdb_assigned_to !== (int) $user->id) {
            return false;
        }
        $role = match ($ability) {
            'edit', 'upload', 'submit' => 'survey_data_entry_operator',
            'surveyVerify' => 'survey_data_verifier',
            'generate', 'export', 'prepare' => $user->hasRole('mdb_creation_team_leader') ? 'mdb_creation_team_leader' : 'mdb_generator',
            'verify', 'process' => 'super_admin',
            default => null,
        };

        return $role === null || $user->hasRole($role);
    }

    public function visible(User $user): Builder
    {
        $query = SurveyBatch::query();
        if ($user->hasAnyRole(['super_admin', 'project_manager', 'management_viewer'])) {
            return $query;
        }

        if ($user->hasRole('survey_data_entry_operator')) {
            return $query->where(function (Builder $scope) use ($user): void {
                $scope->where('entry_assigned_to', $user->id)
                    ->orWhere(function (Builder $legacy) use ($user): void {
                        $legacy->whereNull('entry_assigned_to')->where(function (Builder $teams) use ($user): void {
                            $teams->whereHas('surveyTeam.members', fn (Builder $members) => $members->where('users.id', $user->id))
                                ->orWhereIn('project_id', $user->mdbTeams()->where('status', 'active')->select('mdb_teams.project_id'))
                                ->orWhereIn('project_id', $user->processingTeams()->where('status', 'active')->select('processing_teams.project_id'));
                        });
                    });
            });
        }
        if ($user->hasRole('survey_data_verifier')) {
            return $query->where(function (Builder $scope) use ($user): void {
                $scope->where(function (Builder $pending): void {
                    $pending->where('staged_workflow', true)->where('survey_status', 'awaiting_verification');
                })->orWhere('verification_assigned_to', $user->id)
                    ->orWhere(function (Builder $legacy) use ($user): void {
                        $legacy->whereNull('verification_assigned_to')->where(function (Builder $teams) use ($user): void {
                            $teams->whereHas('surveyTeam.members', fn (Builder $members) => $members->where('users.id', $user->id))
                                ->orWhereIn('project_id', $user->mdbTeams()->where('status', 'active')->select('mdb_teams.project_id'))
                                ->orWhereIn('project_id', $user->processingTeams()->where('status', 'active')->select('processing_teams.project_id'));
                        });
                    });
            });
        }
        if ($user->hasRole('mdb_generator')) {
            return $query->where(function (Builder $scope) use ($user): void {
                $scope->where('mdb_assigned_to', $user->id)
                    ->orWhere(function (Builder $legacy) use ($user): void {
                        $legacy->whereNull('mdb_assigned_to')->where(function (Builder $teams) use ($user): void {
                            $teams->whereHas('surveyTeam.members', fn (Builder $members) => $members->where('users.id', $user->id))
                                ->orWhereIn('project_id', $user->mdbTeams()->where('status', 'active')->select('mdb_teams.project_id'))
                                ->orWhereIn('project_id', $user->processingTeams()->where('status', 'active')->select('processing_teams.project_id'));
                        });
                    });
            });
        }

        return $query->where(function (Builder $scope) use ($user): void {
            $scope->whereHas('surveyTeam.members', fn (Builder $members) => $members->where('users.id', $user->id))
                ->orWhereIn('project_id', $user->mdbTeams()->where('status', 'active')->select('mdb_teams.project_id'))
                ->orWhereIn('project_id', $user->processingTeams()->where('status', 'active')->select('processing_teams.project_id'));
        });
    }

    public function authorize(User $user, SurveyBatch $batch, string $ability = 'view', ?int $transformerId = null, bool $renewOnly = false): void
    {
        abort_unless($this->allowsForBatch($user, $batch, $ability) && $this->visible($user)->whereKey($batch->id)->exists(), 403);
        if ($batch->staged_workflow) {
            if (in_array($ability, ['edit', 'upload', 'submit'], true)) {
                abort_unless(in_array($batch->survey_status, ['entry', 'returned'], true), 403, 'Survey entry is locked.');
                if (in_array($ability, ['edit', 'submit'], true)) {
                    $this->assertSourcesReady($batch);
                }
            }
            if ($ability === 'surveyVerify') {
                abort_if(in_array($user->id, $batch->entry_actor_ids ?? [], true), 403, 'Entry contributors cannot verify their survey.');
            }
            if ($this->reviewing($user, $batch)) {
                $this->claimReview($user, $batch, $renewOnly);
            }
            if (in_array($ability, ['process', 'verify', 'export', 'generate', 'prepare'], true)) {
                $ready = $batch->survey_status === 'approved';
                if (! $ready && in_array($ability, ['export', 'generate', 'prepare'], true)) {
                    $approvals = app(TransformerApproval::class);
                    $ready = $transformerId !== null ? $approvals->revision($batch, $transformerId) !== null
                        : ($ability === 'prepare' && $approvals->hasReadyTransformer($batch));
                }
                abort_unless($ready, 403, 'Approve the selected transformer before MDB generation.');
            }
        }
    }

    public function reviewing(User $user, SurveyBatch $batch): bool
    {
        return $batch->staged_workflow && $batch->survey_status === 'awaiting_verification'
            && $user->hasRole('survey_data_verifier') && ! $user->hasRole('super_admin')
            && ! in_array($user->id, $batch->entry_actor_ids ?? [], true);
    }

    public function eligibleVerifier(User $user, SurveyBatch $batch): bool
    {
        return $this->reviewing($user, $batch) && $this->allowsForBatch($user, $batch, 'surveyVerify')
            && ! in_array($user->id, [(int) $batch->entry_operator_id, (int) $batch->entry_assigned_to], true);
    }

    private function reviewKey(SurveyBatch $batch): string
    {
        return "survey-review-holder:{$batch->id}:{$batch->entry_completed_at?->timestamp}";
    }

    /** @return array{id:int, name:string, pending:bool}|null */
    public function reviewHolder(SurveyBatch $batch): ?array
    {
        $holder = Cache::get($this->reviewKey($batch));
        if (! $holder || $holder['pending']) {
            return $holder;
        }

        return Cache::lock("survey-review:{$batch->id}")->isOwnedBy((string) $holder['id']) ? $holder : null;
    }

    private function claimReview(User $user, SurveyBatch $batch, bool $renewOnly): void
    {
        // Serialize claims and handovers with corrections that already lock this batch.
        DB::transaction(function () use ($user, $batch, $renewOnly) {
            $locked = SurveyBatch::lockForUpdate()->findOrFail($batch->id);
            abort_unless($this->reviewing($user, $locked), 409, 'This batch is no longer available for review.');
            $holder = Cache::get($this->reviewKey($locked));
            abort_if(($holder['pending'] ?? false) && $holder['id'] !== $user->id, 423, 'Another verifier has this batch.');
            $lock = $this->reviewLock($user, $locked);
            abort_unless((! $renewOnly && $lock->get()) || $lock->refresh() || $lock->isOwnedByCurrentProcess(), 423,
                'Another verifier is reviewing this batch. Please try again later.');
            Cache::put($this->reviewKey($locked), ['id' => $user->id, 'name' => $user->name, 'pending' => false], self::REVIEW_SECONDS);
        });
    }

    public function changeReview(SurveyBatch $locked, ?User $recipient): void
    {
        $key = $this->reviewKey($locked);
        if ($recipient) {
            // Reserve the next opening even if the recipient is away for longer than the heartbeat timeout.
            Cache::forever($key, ['id' => $recipient->id, 'name' => $recipient->name, 'pending' => true]);
        } else {
            Cache::forget($key);
        }
        Cache::lock("survey-review:{$locked->id}")->forceRelease();
    }

    public function leaveReview(User $user, SurveyBatch $batch): void
    {
        DB::transaction(function () use ($user, $batch) {
            $locked = SurveyBatch::lockForUpdate()->findOrFail($batch->id);
            if ($this->reviewLock($user, $locked)->release()) {
                Cache::forget($this->reviewKey($locked));
            }
        });
    }

    private function reviewLock(User $user, SurveyBatch $batch): \Illuminate\Cache\Lock
    {
        return Cache::lock("survey-review:{$batch->id}", self::REVIEW_SECONDS, (string) $user->id);
    }

    public function authorizeReviewChecks(User $user, SurveyBatch $batch): void
    {
        if ($this->canEdit($user, $batch)) {
            $this->authorize($user, $batch, 'edit');

            return;
        }

        $this->authorizeCorrection($user, $batch);
    }

    public function authorizeCorrection(User $user, SurveyBatch $batch): void
    {
        $this->authorize($user, $batch, 'surveyVerify');
        abort_unless($batch->staged_workflow ? $batch->survey_status === 'awaiting_verification' : in_array($batch->status, ['draft', 'submitted', 'returned', 'awaiting_verification'], true), 403,
            'Corrections and verification checks are available while the survey is pending verification.');
        $this->assertSourcesReady($batch);
    }

    public function assertSourcesReady(SurveyBatch $batch): void
    {
        foreach (['pdf', 'gpx'] as $kind) {
            abort_unless($batch->sources()->where('kind', $kind)->where('status', 'ready')->exists(), 422, 'Both PDF and GPX must finish processing before entry.');
        }
        abort_if($batch->sources()->where('status', '!=', 'ready')->exists(), 422, 'Source processing is incomplete.');
    }

    public function recordEntry(SurveyBatch $batch, User $actor): void
    {
        if ($batch->staged_workflow) {
            $batch->update(['entry_actor_ids' => array_values(array_unique([...($batch->entry_actor_ids ?? []), $actor->id])), 'entry_operator_id' => $actor->id]);
        }
    }
}
