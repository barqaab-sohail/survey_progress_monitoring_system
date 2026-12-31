<?php

namespace App\Http\Controllers;

use App\Services\Mdb\DataEntryProgress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class MdbDataEntryProgressController extends Controller
{
    public function index(Request $request, DataEntryProgress $progress)
    {
        Gate::authorize('mdb-workflow.view');
        $data = $request->validate(['feeder_id' => 'nullable|integer|min:1']);
        $feeders = $progress->feeders($request->user())->orderBy('feeder_code')->get();
        $selected = $data['feeder_id'] ?? null;
        abort_if($selected && ! $feeders->contains('id', $selected), 404);
        return view('mdb-workflow.data-entry-progress', $progress->report($request->user(), $selected) + compact('feeders', 'selected'));
    }

    public function balance(Request $request, DataEntryProgress $progress)
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        Gate::authorize('mdb-workflow.view');
        $data = $request->validate(['feeder_id' => 'nullable|integer|min:1']);
        $selected = isset($data['feeder_id']) ? (int) $data['feeder_id'] : null;
        $feeders = $progress->balanceFeeders()->get();
        abort_if($selected && ! $feeders->contains('id', $selected), 404);

        return view('mdb-workflow.transformer-balance', $progress->balance($request->user(), $selected) + compact('feeders', 'selected'));
    }

    public function summary(Request $request, DataEntryProgress $progress)
    {
        Gate::authorize('mdb-workflow.view');
        $data = $request->validate(['feeder_id' => 'nullable|integer|min:1']);
        $selected = isset($data['feeder_id']) ? (int) $data['feeder_id'] : null;
        $feeders = $progress->summaryFeeders($request->user())->get();
        abort_if($selected && ! $feeders->contains('id', $selected), 404);

        return view('mdb-workflow.data-entry-summary', $progress->summary($request->user(), $selected) + compact('feeders', 'selected'));
    }
}
