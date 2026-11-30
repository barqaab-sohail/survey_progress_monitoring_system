<?php

namespace App\Services\Mdb;

use App\Models\AuditLog;
use App\Models\Mdb\NetworkTransformer;
use App\Models\User;
use Carbon\CarbonImmutable;

class OperatorDailyProgress
{
    public const ACTIONS = ['mdb.operator_review_saved'];

    public function firstCompletionDate(?int $operatorId = null): ?CarbonImmutable
    {
        $first = AuditLog::where('action', 'mdb.operator_review_saved')
            ->where('auditable_type', (new NetworkTransformer)->getMorphClass())
            ->whereIn('user_id', User::where('role', 'survey_data_entry_operator')->select('id'))
            ->when($operatorId, fn ($query) => $query->where('user_id', $operatorId))->min('created_at');

        return $first ? CarbonImmutable::parse($first, config('app.timezone', 'UTC'))->timezone('Asia/Karachi')->startOfDay() : null;
    }

    public function report(CarbonImmutable $from, CarbonImmutable $to, ?int $operatorId = null): array
    {
        $storageTimezone = config('app.timezone', 'UTC');
        $events = AuditLog::query()->whereBetween('audit_logs.created_at', [$from->startOfDay()->timezone($storageTimezone), $to->endOfDay()->timezone($storageTimezone)])
            ->whereIn('action', self::ACTIONS)->whereNotNull('user_id');
        $operators = User::where('role', 'survey_data_entry_operator')->orderBy('name')->get(['id', 'name', 'status']);

        $firstCompletions = AuditLog::selectRaw('MIN(id) AS first_id')->where('action', 'mdb.operator_review_saved')
            ->where('auditable_type', (new NetworkTransformer)->getMorphClass())->groupBy('auditable_type', 'auditable_id');
        $events->when($operatorId, fn ($query) => $query->where('user_id', $operatorId))
            ->whereIn('user_id', $operators->modelKeys())
            ->joinSub($firstCompletions, 'initial_completion', fn ($join) => $join->on('audit_logs.id', '=', 'initial_completion.first_id'));

        $blank = fn () => ['completed' => 0, 'last_completed_at' => null];
        $people = [];
        foreach ($operators as $operator) {
            if ($operatorId && (int) $operator->id !== $operatorId) {
                continue;
            }
            $people[$operator->id] = ['operator' => $operator, 'days' => [], 'completed_items' => []] + $blank();
        }
        $completionIds = [];
        foreach ($events->select(['audit_logs.id', 'user_id', 'action', 'auditable_id', 'auditable_type', 'audit_logs.created_at', 'initial_completion.first_id'])->orderBy('audit_logs.id')->cursor() as $event) {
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
        $people = collect($people)->sort(fn ($a, $b) => ($b['completed'] <=> $a['completed']) ?: strcasecmp($a['operator']->name, $b['operator']->name))->values();
        $totals = ['completed' => $people->sum('completed'), 'with_completions' => $people->where('completed', '>', 0)->count()];
        $totals['operators'] = $people->count();

        return compact('operators', 'people', 'totals');
    }
}
