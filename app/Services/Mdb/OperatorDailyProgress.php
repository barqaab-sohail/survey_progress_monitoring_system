<?php

namespace App\Services\Mdb;

use App\Models\AuditLog;
use App\Models\Mdb\NetworkTransformer;
use App\Models\User;
use Carbon\CarbonImmutable;

class OperatorDailyProgress
{
    public const ACTIONS = ['mdb.operator_review_saved', 'mdb.transformer_approved'];

    public function firstCompletionDate(?int $operatorId = null): ?CarbonImmutable
    {
        $first = AuditLog::whereIn('action', self::ACTIONS)
            ->where('auditable_type', (new NetworkTransformer)->getMorphClass())
            ->when($operatorId, fn ($query) => $query->where('user_id', $operatorId))->min('created_at');

        return $first ? CarbonImmutable::parse($first, config('app.timezone', 'UTC'))->timezone('Asia/Karachi')->startOfDay() : null;
    }

    public function report(CarbonImmutable $from, CarbonImmutable $to, ?int $operatorId = null): array
    {
        $storageTimezone = config('app.timezone', 'UTC');
        $events = AuditLog::query()->whereBetween('audit_logs.created_at', [$from->startOfDay()->timezone($storageTimezone), $to->endOfDay()->timezone($storageTimezone)])
            ->where('action', 'mdb.operator_review_saved')->whereNotNull('user_id');
        $operators = User::whereIn('role', ['survey_data_entry_operator', 'survey_data_verifier'])
            ->orWhereIn('id', AuditLog::whereIn('action', self::ACTIONS)
                ->where('auditable_type', (new NetworkTransformer)->getMorphClass())->whereNotNull('user_id')->select('user_id'))
            ->orderBy('name')->get(['id', 'name', 'status']);

        $firstCompletions = AuditLog::selectRaw('auditable_id, MIN(id) AS first_id')->where('action', 'mdb.operator_review_saved')
            ->where('auditable_type', (new NetworkTransformer)->getMorphClass())->groupBy('auditable_type', 'auditable_id');
        $events->when($operatorId, fn ($query) => $query->where('user_id', $operatorId))
            ->whereIn('user_id', $operators->modelKeys())
            ->joinSub($firstCompletions, 'initial_completion', fn ($join) => $join->on('audit_logs.id', '=', 'initial_completion.first_id'));

        $blank = fn () => ['completed' => 0, 'verified' => 0, 'last_completed_at' => null];
        $people = [];
        foreach ($operators as $operator) {
            if ($operatorId && (int) $operator->id !== $operatorId) {
                continue;
            }
            $people[$operator->id] = ['operator' => $operator, 'days' => [], 'completed_items' => []] + $blank();
        }
        $completionIds = [];
        foreach ($events->select(['audit_logs.id', 'user_id', 'action', 'audit_logs.auditable_id', 'auditable_type', 'audit_logs.created_at', 'initial_completion.first_id'])->orderBy('audit_logs.id')->cursor() as $event) {
            if (! isset($people[$event->user_id])) {
                continue;
            }
            $date = $event->created_at->timezone('Asia/Karachi')->format('Y-m-d');
            $person = &$people[$event->user_id];
            $person['days'][$date] ??= ['date' => $date] + $blank();
            $person['completed']++;
            $person['days'][$date]['completed']++;
            $person['completed_items'][] = ['transformer_id' => $event->auditable_id, 'date' => $date];
            $completionIds[] = $event->auditable_id;
            if (! $person['last_completed_at'] || $event->created_at->greaterThan($person['last_completed_at'])) {
                $person['last_completed_at'] = $event->created_at;
            }
            if (! $person['days'][$date]['last_completed_at'] || $event->created_at->greaterThan($person['days'][$date]['last_completed_at'])) {
                $person['days'][$date]['last_completed_at'] = $event->created_at;
            }
            unset($person);
        }
        $transformers = NetworkTransformer::with(['batch:id,feeder_id', 'batch.feeder:id,feeder_code,feeder_name'])
            ->whereIn('id', array_unique($completionIds))->get(['id', 'batch_id', 'code'])->keyBy('id');
        foreach ($people as &$person) {
            foreach ($person['completed_items'] as &$item) {
                $item['transformer'] = $transformers->get($item['transformer_id']);
            }
            unset($item);
            krsort($person['days']);
        }
        unset($person);
        $feederDays = [];
        foreach ($people as $person) {
            foreach ($person['completed_items'] as $item) {
                $transformer = $item['transformer'];
                $feeder = $transformer?->batch?->feeder;
                $key = $item['date'].':'.($feeder?->id ?? 'unknown');
                $feederDays[$key] ??= ['date' => $item['date'], 'feeder' => $feeder, 'entered' => 0, 'verified' => 0];
                $feederDays[$key]['entered']++;
            }
        }
        $firstApprovals = AuditLog::selectRaw('MIN(id) AS first_id')->where('action', 'mdb.transformer_approved')
            ->where('auditable_type', (new NetworkTransformer)->getMorphClass())->groupBy('auditable_type', 'auditable_id');
        $approvals = AuditLog::query()->joinSub($firstApprovals, 'first_approval', fn ($join) => $join->on('audit_logs.id', '=', 'first_approval.first_id'))
            ->whereBetween('audit_logs.created_at', [$from->startOfDay()->timezone($storageTimezone), $to->endOfDay()->timezone($storageTimezone)]);
        $approvals->when($operatorId, fn ($query) => $query->where('audit_logs.user_id', $operatorId))
            ->whereIn('audit_logs.user_id', $operators->modelKeys());
        $approvalEvents = $approvals->select('audit_logs.user_id', 'audit_logs.auditable_id', 'audit_logs.created_at')->get();
        $approvedTransformers = NetworkTransformer::with(['batch:id,feeder_id', 'batch.feeder:id,feeder_code,feeder_name'])
            ->whereIn('id', $approvalEvents->pluck('auditable_id'))->get(['id', 'batch_id'])->keyBy('id');
        foreach ($approvalEvents as $event) {
            $date = $event->created_at->timezone('Asia/Karachi')->format('Y-m-d');
            $person = &$people[$event->user_id];
            $person['days'][$date] ??= ['date' => $date] + $blank();
            $person['verified']++;
            $person['days'][$date]['verified']++;
            unset($person);
            $feeder = $approvedTransformers->get($event->auditable_id)?->batch?->feeder;
            $key = $date.':'.($feeder?->id ?? 'unknown');
            $feederDays[$key] ??= ['date' => $date, 'feeder' => $feeder, 'entered' => 0, 'verified' => 0];
            $feederDays[$key]['verified']++;
        }
        foreach ($people as &$person) {
            krsort($person['days']);
        }
        unset($person);
        $feederDays = collect($feederDays)->sortByDesc('date')->values();
        $people = collect($people)->sort(fn ($a, $b) => ($b['completed'] <=> $a['completed']) ?: strcasecmp($a['operator']->name, $b['operator']->name))->values();
        $totals = ['completed' => $people->sum('completed'), 'with_completions' => $people->where('completed', '>', 0)->count()];
        $totals['operators'] = $people->count();
        $totals['verified'] = $people->sum('verified');

        return compact('operators', 'people', 'totals', 'feederDays');
    }
}
