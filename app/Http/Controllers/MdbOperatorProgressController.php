<?php

namespace App\Http\Controllers;

use App\Services\Mdb\OperatorDailyProgress;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class MdbOperatorProgressController extends Controller
{
    public function index(Request $request, OperatorDailyProgress $progress)
    {
        Gate::authorize('mdb-workflow.view');
        $management = $request->user()->hasAnyRole(['super_admin', 'project_manager', 'management_viewer']);
        abort_unless($management || $request->user()->hasAnyRole(['survey_data_entry_operator', 'survey_data_verifier']), 403);
        $data = $request->validate(['date_from' => 'nullable|date_format:Y-m-d', 'date_to' => 'nullable|date_format:Y-m-d', 'operator_id' => 'nullable|integer|min:1', 'period' => 'nullable|in:overall']);
        $today = CarbonImmutable::now('Asia/Karachi');
        $selected = $management ? (isset($data['operator_id']) ? (int) $data['operator_id'] : null) : $request->user()->id;
        $overall = ($data['period'] ?? null) === 'overall';
        $from = isset($data['date_from']) ? CarbonImmutable::parse($data['date_from'], 'Asia/Karachi') : (isset($data['date_to']) ? CarbonImmutable::parse($data['date_to'], 'Asia/Karachi') : $today->subDay()->startOfDay());
        $to = isset($data['date_to']) ? CarbonImmutable::parse($data['date_to'], 'Asia/Karachi') : $from;
        if ($overall) {
            $from = $progress->firstCompletionDate($selected) ?? $today->startOfDay();
            $to = $today->startOfDay();
        }
        if ($to->lessThan($from)) {
            throw ValidationException::withMessages(['date_to' => 'To date must be on or after From date.']);
        }
        if (! $overall && $from->diffInDays($to) > 30) {
            throw ValidationException::withMessages(['date_to' => 'Choose a date range of 31 days or fewer.']);
        }
        $report = $progress->report($from, $to, $selected);
        abort_if($selected && ! $report['operators']->contains('id', $selected), 404);
        if (! $management) {
            $report['operators'] = $report['operators']->where('id', $selected);
        }

        return view('mdb-workflow.operator-progress', $report + compact('from', 'to', 'today', 'selected', 'management', 'overall'));
    }
}
