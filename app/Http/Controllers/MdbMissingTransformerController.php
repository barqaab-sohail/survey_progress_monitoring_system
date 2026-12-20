<?php

namespace App\Http\Controllers;

use App\Models\Mdb\MissingTransformer;
use App\Models\Mdb\SurveyBatch;
use App\Services\AuditService;
use App\Services\Mdb\WorkflowAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MdbMissingTransformerController extends Controller
{
    public function __construct(private WorkflowAccess $access, private AuditService $audit) {}

    public function index(Request $request)
    {
        $filters = $this->registerFilters($request);
        $visibleBatches = $this->access->visible($request->user());
        $query = $this->registerQuery($visibleBatches, $filters);
        $recordedUsers = $this->registerQuery($visibleBatches, ['status' => 'all'])
            ->distinct()->orderBy('recorder_name')->pluck('recorder_name');
        $batches = $visibleBatches->whereHas('missingTransformers')->with('feeder:id,feeder_code,feeder_name')
            ->latest('id')->get(['id', 'feeder_id']);
        $feeders = $batches->pluck('feeder')->filter()->unique('id')->sortBy('feeder_code', SORT_NATURAL);

        return view('mdb-workflow.missing-transformers', [
            'records' => $query->latest('id')->paginate(30)->withQueryString(),
            'status' => $filters['status'],
            'filters' => $filters,
            'recordedUsers' => $recordedUsers,
            'feeders' => $feeders,
            'batches' => $batches,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = $this->registerFilters($request);
        $query = $this->registerQuery($this->access->visible($request->user()), $filters);

        return response()->streamDownload(function () use ($query): void {
            $workbook = new Spreadsheet;
            try {
                $sheet = $workbook->getActiveSheet();
                $sheet->setTitle('Missing transformers');
                $sheet->fromArray([
                    'Feeder code', 'Transformer code', 'Batch ID', 'PDF file name', 'GPX file name',
                    'Recorded by', 'Recorded at (PKT)', 'Status', 'Operator notes',
                    'Completed by', 'Completed at (PKT)', 'Completion notes',
                ]);

                $row = 1;
                foreach ($query->lazyByIdDesc() as $record) {
                    $row++;
                    $values = [
                        'A' => $record->feeder_code,
                        'B' => $record->transformer_code,
                        'C' => (int) $record->batch_id,
                        'D' => $record->pdf_name,
                        'E' => $record->gpx_name,
                        'F' => $record->recorder_name,
                        'G' => $record->created_at ? Date::dateTimeToExcel($record->created_at->timezone('Asia/Karachi')) : null,
                        'H' => ucfirst($record->status),
                        'I' => $record->notes,
                        'J' => $record->completer_name,
                        'K' => $record->completed_at ? Date::dateTimeToExcel($record->completed_at->timezone('Asia/Karachi')) : null,
                        'L' => $record->completion_notes,
                    ];
                    foreach ($values as $column => $value) {
                        if ($value !== null) {
                            $type = is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING;
                            $sheet->setCellValueExplicit($column.$row, $value, $type);
                        }
                    }
                }

                foreach (['A' => 16, 'B' => 22, 'C' => 13, 'D' => 34, 'E' => 34, 'F' => 24,
                    'G' => 23, 'H' => 15, 'I' => 46, 'J' => 24, 'K' => 23, 'L' => 46] as $column => $width) {
                    $sheet->getColumnDimension($column)->setWidth($width);
                }
                $sheet->getStyle('A1:L1')->getFont()->setBold(true);
                $sheet->freezePane('A2');
                $sheet->setAutoFilter('A1:L'.$row);
                if ($row > 1) {
                    foreach (['G', 'K'] as $column) {
                        $sheet->getStyle($column.'2:'.$column.$row)->getNumberFormat()->setFormatCode('yyyy-mm-dd hh:mm');
                    }
                    foreach (['D', 'E', 'I', 'L'] as $column) {
                        $sheet->getStyle($column.'2:'.$column.$row)->getAlignment()->setWrapText(true);
                    }
                }

                (new Xlsx($workbook))->save('php://output');
            } finally {
                $workbook->disconnectWorksheets();
            }
        }, 'missing-transformer-register.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function registerFilters(Request $request): array
    {
        abort_unless($this->access->allows($request->user(), 'view'), 403);
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'completed', 'all'])],
            'recorded_user' => 'nullable|string|max:255',
            'feeder_id' => 'nullable|integer|min:1',
            'batch_id' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:255',
        ]);
        $filters['status'] ??= 'pending';

        return $filters;
    }

    private function registerQuery(Builder $visibleBatches, array $filters): Builder
    {
        $query = MissingTransformer::whereIn('batch_id', (clone $visibleBatches)->select('id'));
        if ($filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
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

        return $query;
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
