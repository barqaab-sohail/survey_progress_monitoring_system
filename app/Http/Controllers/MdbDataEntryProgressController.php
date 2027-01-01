<?php

namespace App\Http\Controllers;

use App\Services\Mdb\DataEntryProgress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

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
        [$feeders, $selected] = $this->balanceSelection($request, $progress);

        return view('mdb-workflow.transformer-balance', $progress->balance($request->user(), $selected) + compact('feeders', 'selected'));
    }

    private function balanceSelection(Request $request, DataEntryProgress $progress): array
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        Gate::authorize('mdb-workflow.view');
        $data = $request->validate(['feeder_id' => 'nullable|integer|min:1']);
        $selected = isset($data['feeder_id']) ? (int) $data['feeder_id'] : null;
        $feeders = $progress->balanceFeeders()->get();
        abort_if($selected && ! $feeders->contains('id', $selected), 404);

        return [$feeders, $selected];
    }

    public function exportBalance(Request $request, DataEntryProgress $progress)
    {
        [, $selected] = $this->balanceSelection($request, $progress);
        $rows = $progress->balance($request->user(), $selected)['rows'];

        return response()->streamDownload(function () use ($rows): void {
            $book = new Spreadsheet;
            try {
                $sheet = $book->getActiveSheet();
                $sheet->setTitle('Transformer balance');
                $sheet->fromArray(['Project', 'Feeder code', 'Feeder name', 'Status', 'Transformer code', 'Batch no.',
                    'Source code', 'Temporary reference', 'Pole number', 'GPS waypoint', 'Capacity (kVA)', 'Latitude', 'Longitude']);
                $line = 1;
                foreach ($rows as $row) {
                    foreach (['pending' => 'Data entry pending', 'review' => 'Verification pending', 'verifiedTransformers' => 'Verified'] as $key => $status) {
                        foreach ($row[$key] as $transformer) {
                            $line++;
                            $values = [$row['feeder']->project->code, $row['feeder']->feeder_code, $row['feeder']->feeder_name,
                                $status, $transformer->transformer_code, $transformer->balance_batch_id,
                                $transformer->source_transformer_code, $transformer->temporary_reference, $transformer->pole_number,
                                $transformer->gps_waypoint_number, $transformer->capacity_kva, $transformer->latitude, $transformer->longitude];
                            foreach ($values as $index => $value) {
                                if ($value !== null) {
                                    $sheet->setCellValueExplicit([ $index + 1, $line ], (string) $value, DataType::TYPE_STRING);
                                }
                            }
                        }
                    }
                }
                foreach (range('A', 'M') as $column) $sheet->getColumnDimension($column)->setAutoSize(true);
                $sheet->getStyle('A1:M1')->getFont()->setBold(true);
                $sheet->freezePane('A2');
                $sheet->setAutoFilter('A1:M'.$line);
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, 'transformer-balance.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ]);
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
