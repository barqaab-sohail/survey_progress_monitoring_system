<?php

namespace App\Http\Controllers;

use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\ServiceCable;
use App\Models\Mdb\SurveyBatch;
use App\Services\AuditService;
use App\Services\Mdb\EntryService;
use App\Services\Mdb\SnapshotService;
use App\Services\Mdb\WorkflowAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MdbServiceCableController extends Controller
{
    public function configure(Request $request, SurveyBatch $batch, NetworkTransformer $transformer)
    {
        $this->authorizeFeature($request, $batch, $transformer);
        $data = $request->validate(['revision' => 'required|integer', 'enabled' => 'required|boolean']);

        return $this->mutate($request, $batch, $transformer, function () use ($transformer, $data) {
            if (! $data['enabled'] && $transformer->serviceCables()->exists()) {
                throw ValidationException::withMessages(['enabled' => 'Remove the meter records before disabling service-cable entry.']);
            }
            $transformer->update(['service_cables_enabled' => $data['enabled']]);
        });
    }

    public function save(Request $request, SurveyBatch $batch, NetworkTransformer $transformer, ?ServiceCable $cable = null)
    {
        $this->authorizeFeature($request, $batch, $transformer);
        abort_unless(! $cable || $cable->transformer_id === $transformer->id, 404);
        $entry = app(\App\Services\Mdb\ServiceCableEntry::class);
        $data = $entry->validated($request, $batch, $transformer);

        return $this->mutate($request, $batch, $transformer, fn () => $entry->store($batch, $transformer, $data, $cable));
    }

    public function destroy(Request $request, SurveyBatch $batch, NetworkTransformer $transformer, ServiceCable $cable)
    {
        $this->authorizeFeature($request, $batch, $transformer);
        abort_unless($cable->transformer_id === $transformer->id, 404);
        $request->validate(['revision' => 'required|integer']);

        return $this->mutate($request, $batch, $transformer, fn () => $cable->delete());
    }

    private function authorizeFeature(Request $request, SurveyBatch $batch, NetworkTransformer $transformer): void
    {
        abort_unless($request->user()->canEnterConsumerServiceCables(), 403);
        app(WorkflowAccess::class)->authorize($request->user(), $batch, 'edit');
        abort_unless($transformer->batch_id === $batch->id, 404);
    }

    private function mutate(Request $request, SurveyBatch $batch, NetworkTransformer $transformer, callable $change)
    {
        $this->authorizeFeature($request, $batch, $transformer);
        DB::transaction(function () use ($request, $batch, $transformer, $change) {
            $locked = SurveyBatch::lockForUpdate()->findOrFail($batch->id);
            $this->authorizeFeature($request, $locked, $transformer);
            abort_unless($locked->revision === $request->integer('revision'), 409, 'Saved data changed. Refresh records before saving.');
            $transformer->refresh();
            $before = ['enabled' => $transformer->service_cables_enabled, 'cables' => $transformer->serviceCables()->get()->map->surveyData()->all()];
            $change();
            // Keep derived counts current after additions, edits, moves and deletions.
            foreach ($transformer->entryRows()->distinct()->pluck('pair_number') as $pairNumber) {
                app(EntryService::class)->synchronizePair($transformer, (int) $pairNumber);
            }
            app(WorkflowAccess::class)->recordEntry($locked, $request->user());
            app(SnapshotService::class)->invalidate($locked);
            $header = $transformer->header ?? [];
            $header['manually_verified'] = false;
            $transformer->update(['header' => $header]);
            DB::table('mdb_review_checks')->where('transformer_id', $transformer->id)->delete();
            $locked->increment('revision');
            app(AuditService::class)->record($request->user(), 'mdb.service_cables_changed', $transformer, $before,
                ['enabled' => $transformer->service_cables_enabled, 'cables' => $transformer->serviceCables()->get()->map->surveyData()->all()]);
        });

        return response()->json(app(EntryService::class)->editorData($batch->fresh()));
    }
}
