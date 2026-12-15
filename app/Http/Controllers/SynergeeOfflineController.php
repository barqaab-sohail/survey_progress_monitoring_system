<?php

namespace App\Http\Controllers;

use App\Models\Mdb\SurveyBatch;
use App\Services\AuditService;
use App\Services\Mdb\SynergeeTransfer;
use App\Services\Mdb\WorkflowAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SynergeeOfflineController extends Controller
{
    public function export(Request $request, SurveyBatch $batch, WorkflowAccess $access, SynergeeTransfer $transfer)
    {
        $data = $request->validate(['transformer_id' => 'nullable|integer|min:1', 'revision_sha256' => 'required|regex:/^[a-f0-9]{64}$/D',
            'survey_node_mode' => \App\Services\Mdb\SurveyNodeMode::RULE]);
        $transformerId = isset($data['transformer_id']) ? (int) $data['transformer_id'] : null;
        $access->authorize($request->user(), $batch, 'export', $transformerId);
        if ($batch->staged_workflow) {
            $access->authorize($request->user(), $batch, 'generate', $transformerId);
        }
        $package = DB::transaction(function () use ($request, $batch, $access, $transfer, $data, $transformerId) {
            $locked = SurveyBatch::lockForUpdate()->findOrFail($batch->id);
            $access->authorize($request->user(), $locked, 'export', $transformerId);
            if ($locked->staged_workflow) {
                $access->authorize($request->user(), $locked, 'generate', $transformerId);
            }
            $revision = app(\App\Services\Mdb\ExportService::class)->assertApprovedSnapshot($locked, $transformerId);
            abort_unless(hash_equals($revision->sha256, $data['revision_sha256']), 409, 'Transformer approval changed. Reload and export its current verified revision.');
            $package = $transfer->export($locked, isset($data['transformer_id']) ? (int) $data['transformer_id'] : null, $data['survey_node_mode'] ?? null);
            app(AuditService::class)->record($request->user(), 'mdb.synergee_json_exported', $locked, [], [
                'revision_sha256' => $package['source']['revision_sha256'], 'snapshot_sha256' => $package['snapshot_sha256'] ?? $package['source']['revision_sha256'],
                'scope' => $package['scope'], 'package_sha256' => $package['sha256']]);

            return $package;
        });
        $json = json_encode($package, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($json) > SynergeeTransfer::MAX_BYTES) {
            throw ValidationException::withMessages(['file' => 'SynerGEE JSON exceeds 30 MB. Export a smaller survey batch or template.']);
        }
        $code = count($package['scope']['transformer_codes']) === 1 ? Str::slug($package['scope']['transformer_codes'][0]) : 'feeder';

        if ($request->routeIs('*.save-drive')) {
            $saved = app(\App\Services\DriveStorage\SurveyJsonExport::class)->save($request->user(), $batch->feeder, $json,
                'synergee_'.$code.'_batch-'.$batch->id.'_r'.$package['source']['revision_number'].'.json',
                ['kind' => 'synergee', 'batch_id' => $batch->id, 'revision' => $package['source']['revision_number']]);
            return to_route('mdb-workflow.review', $batch)->with('success', 'JSON saved to the feeder folder in Google Drive.')->with('drive_json', $saved);
        }

        return response()->streamDownload(fn () => print ($json), 'synergee_'.$code.'_batch-'.$batch->id.'_r'.$package['source']['revision_number'].'.json',
            ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
    }

    public function index()
    {
        $this->authorizeLocal();

        return view('mdb-workflow.offline-synergee');
    }

    public function preview(Request $request, SynergeeTransfer $transfer)
    {
        $this->authorizeLocal();
        try {
            $request->validate(['file' => 'required|file|extensions:json|max:30720', 'gpx' => 'nullable|file|extensions:gpx|max:10240',
                'survey_node_mode' => \App\Services\Mdb\SurveyNodeMode::RULE]);
            $json = $request->file('file')->get();
            $package = $transfer->read($json);
            $inspection = $transfer->inspect($package, $request->file('gpx')?->get(), $request->input('survey_node_mode'));
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('mdb-workflow.offline-synergee.index'));
        }

        return view('mdb-workflow.offline-synergee', $inspection + ['packageJson' => $json, 'gpxChecked' => $request->hasFile('gpx')]);
    }

    public function download(Request $request, SynergeeTransfer $transfer)
    {
        $this->authorizeLocal();
        try {
            $request->validate(['package' => 'required|string|max:31457280',
                'meter_inputs' => 'sometimes|array',
                'meter_inputs.*' => 'array:method,Phase1Value,Phase2Value,Phase3Value,Phase1Value2,Phase2Value2,Phase3Value2',
                'meter_inputs.*.*' => 'nullable|string',
                'conductor_inputs' => 'sometimes|array',
                'conductor_inputs.*' => 'nullable|string|max:100',
                'conductor_confirmed' => 'sometimes|accepted',
                'survey_node_mode' => \App\Services\Mdb\SurveyNodeMode::RULE]);
            $package = $transfer->read($request->string('package')->toString());
            $path = $transfer->generate($package, $request->input('survey_node_mode'), $request->input('meter_inputs', []),
                $request->input('conductor_inputs', []), $request->boolean('conductor_confirmed'));
        } catch (ValidationException $exception) {
            if (isset($package) && ($request->has('meter_inputs') || $request->has('conductor_inputs') || $request->has('conductor_confirmed')
                || isset($exception->errors()['conductor_confirmed']))) {
                $inspection = $transfer->inspect($package, null, $request->input('survey_node_mode'));

                return response()->view('mdb-workflow.offline-synergee', $inspection + [
                    'packageJson' => $request->input('package'), 'gpxChecked' => false,
                    'meterInputs' => $request->input('meter_inputs', []),
                    'conductorInputs' => $request->input('conductor_inputs', []),
                    'conductorConfirmed' => $request->boolean('conductor_confirmed'),
                    'meterErrors' => array_merge(...array_values($exception->errors())),
                ], 422);
            }
            throw $exception->redirectTo(route('mdb-workflow.offline-synergee.index'));
        }
        $code = count($package['scope']['transformer_codes']) === 1 ? Str::slug($package['scope']['transformer_codes'][0]) : 'feeder';

        $feederCode = Str::slug((string) ($package['source']['feeder_code'] ?? ''));
        if ($feederCode === '') {
            $feederCode = Str::slug((string) ($package['snapshot']['transformers'][0]['header']['feeder_identifier'] ?? '')) ?: 'feeder';
        }

        return response()->download($path, $feederCode.'_'.$code.'_batch-'.$package['source']['batch_id'].'_r'.$package['source']['revision_number'].'.mdb',
            ['Content-Type' => 'application/x-msaccess', 'Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
    }

    private function authorizeLocal(): void
    {
        Gate::authorize('mdb-workflow.export');
        abort_unless(PHP_OS_FAMILY === 'Windows' && config('mdb_workflow.offline_enabled'), 404);
    }
}
