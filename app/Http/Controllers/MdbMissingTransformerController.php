<?php

namespace App\Http\Controllers;

use App\Models\Mdb\MissingTransformer;
use App\Models\Mdb\SurveyBatch;
use App\Services\AuditService;
use App\Services\Mdb\WorkflowAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MdbMissingTransformerController extends Controller
{
    public function __construct(private WorkflowAccess $access, private AuditService $audit) {}

    public function index(Request $request)
    {
        abort_unless($this->access->allows($request->user(), 'view'), 403);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'completed', 'all'])],
            'recorded_user' => 'nullable|string|max:255',
            'feeder_id' => 'nullable|integer|min:1',
            'batch_id' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:255',
        ]);

        $visibleBatches = $this->access->visible($request->user());
        $query = MissingTransformer::whereIn('batch_id', (clone $visibleBatches)->select('id'));
        $recordedUsers = (clone $query)->distinct()->orderBy('recorder_name')->pluck('recorder_name');
        $batches = $visibleBatches->whereHas('missingTransformers')->with('feeder:id,feeder_code,feeder_name')
            ->latest('id')->get(['id', 'feeder_id']);
        $feeders = $batches->pluck('feeder')->filter()->unique('id')->sortBy('feeder_code', SORT_NATURAL);

        $status = $filters['status'] ?? 'pending';
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        if (isset($filters['recorded_user'])) {
            $query->where('recorder_name', $filters['recorded_user']);
        }
        if (isset($filters['feeder_id'])) {
            $query->whereHas('batch', fn ($batch) => $batch->where('feeder_id', $filters['feeder_id']));
        }
        if (isset($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }
        if (isset($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                foreach (['feeder_code', 'transformer_code', 'pdf_name', 'gpx_name', 'recorder_name'] as $field) {
                    $q->orWhere($field, 'like', '%'.$search.'%');
                }
            });
        }

        return view('mdb-workflow.missing-transformers', [
            'records' => $query->latest('id')->paginate(30)->withQueryString(),
            'status' => $status,
            'filters' => $filters,
            'recordedUsers' => $recordedUsers,
            'feeders' => $feeders,
            'batches' => $batches,
        ]);
    }

    public function store(Request $request, SurveyBatch $batch)
    {
        $this->access->authorize($request->user(), $batch, 'upload');
        $data = $request->validate(['client_uuid' => 'required|uuid', 'transformer_code' => 'required|string|max:100',
            'pdf_name' => 'required|string|max:255', 'gpx_name' => 'required|string|max:255', 'notes' => 'nullable|string|max:4000']);
        $record = DB::transaction(function () use ($request, $batch, $data) {
            $locked = SurveyBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $this->access->authorize($request->user(), $locked, 'upload');
            abort_unless($locked->staged_workflow ? in_array($locked->survey_status, ['entry', 'returned'], true)
                : in_array($locked->status, ['draft', 'returned'], true), 403, 'Entry is locked.');
            $existing = MissingTransformer::where('client_uuid', $data['client_uuid'])->first();
            if ($existing) {
                abort_unless((int) $existing->batch_id === (int) $locked->id && (int) $existing->recorded_by === (int) $request->user()->id, 409);
                foreach (['transformer_code', 'pdf_name', 'gpx_name', 'notes'] as $field) {
                    abort_unless((string) $existing->$field === (string) ($data[$field] ?? ''), 409, 'Refresh before saving a changed report.');
                }

                return $existing;
            }
            $record = $locked->missingTransformers()->create($data + ['feeder_code' => $locked->feeder->feeder_code,
                'recorded_by' => $request->user()->id, 'recorder_name' => $request->user()->name, 'status' => 'pending']);
            $this->audit->record($request->user(), 'mdb.missing_transformer_recorded', $record, [], $record->toArray());

            return $record;
        });

        return response()->json(['message' => 'Missing transformer saved for follow-up.', 'record' => $record]);
    }

    public function complete(Request $request, SurveyBatch $batch, MissingTransformer $missingTransformer)
    {
        $this->access->authorize($request->user(), $batch);
        abort_unless($request->user()->hasRole('super_admin'), 403);
        abort_unless((int) $missingTransformer->batch_id === (int) $batch->id, 404);
        $data = $request->validate(['completion_notes' => 'required|string|min:5|max:4000']);
        DB::transaction(function () use ($request, $missingTransformer, $data) {
            $record = MissingTransformer::whereKey($missingTransformer->id)->lockForUpdate()->firstOrFail();
            abort_unless($record->status === 'pending', 409, 'This report is already completed.');
            $before = $record->toArray();
            $record->update($data + ['status' => 'completed', 'completed_by' => $request->user()->id,
                'completer_name' => $request->user()->name, 'completed_at' => now('UTC')]);
            $this->audit->record($request->user(), 'mdb.missing_transformer_completed', $record, $before, $record->toArray());
        });

        return back()->with('success', 'Missing transformer follow-up marked completed.');
    }
}
