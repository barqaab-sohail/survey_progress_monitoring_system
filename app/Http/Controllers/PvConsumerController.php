<?php

namespace App\Http\Controllers;

use App\Models\Mdb\NetworkTransformer;
use App\Services\Mdb\WorkflowAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class PvConsumerController extends Controller
{
    public function index(Request $request, WorkflowAccess $access)
    {
        $user = $request->user();
        abort_unless($access->allows($user, 'view'), 403);
        $data = $request->validate(['transformer_id' => 'nullable|integer|min:1']);
        $transformers = NetworkTransformer::query()
            ->whereIn('batch_id', $access->visible($user)->select('mdb_workflow_batches.id'))
            ->whereHas('batch', function (Builder $batch): void {
                $batch->where(function (Builder $staged): void {
                    $staged->where('staged_workflow', true)->whereNotNull('entry_completed_at')
                        ->whereIn('survey_status', ['submitted', 'awaiting_verification', 'approved']);
                })->orWhere(function (Builder $legacy): void {
                    $legacy->where('staged_workflow', false)
                        ->whereIn('status', ['submitted', 'awaiting_verification', 'approved']);
                });
            })
            ->with('batch.feeder')->orderBy('code')->orderBy('batch_id')->get()
            ->filter(fn ($transformer) => $access->allowsForBatch($user, $transformer->batch, 'view'));
        $selected = isset($data['transformer_id']) ? $transformers->firstWhere('id', (int) $data['transformer_id']) : null;
        abort_if(isset($data['transformer_id']) && ! $selected, 404);
        $records = collect();
        if ($selected) {
            $selected->load(['pvRecords', 'entryRows']);
            // Row details are the saved PDF observations. Synchronized PV records
            // are represented by these rows once, with older standalone records added.
            $rows = $selected->entryRows->keyBy('id');
            foreach ($rows as $row) {
                foreach ($row->pv_details ?? [] as $pv) {
                    $records->push($pv + ['source_page' => $row->source_page,
                        'source_row' => $row->source_row, 'waypoint' => $row->composite_identifier ?? $row->waypoint_reference]);
                }
            }
            foreach ($selected->pvRecords as $pv) {
                if ($pv->entry_row_id && ! empty($rows->get($pv->entry_row_id)?->pv_details)) {
                    continue;
                }
                $records->push($pv->only(['reference', 'meter_number', 'installed_capacity_kw', 'service_load_kw', 'remarks']) + [
                    'source_page' => $pv->original_entry['source_page'] ?? null,
                    'source_row' => $pv->original_entry['source_row'] ?? null, 'waypoint' => null,
                ]);
            }
        }

        return view('pv-consumers.index', compact('transformers', 'selected', 'records'));
    }
}
