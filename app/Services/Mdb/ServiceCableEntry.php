<?php

namespace App\Services\Mdb;

use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\ServiceCable;
use App\Models\Mdb\SurveyBatch;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ServiceCableEntry
{
    public function validated(Request $request, SurveyBatch $batch, NetworkTransformer $transformer): array
    {
        $request->validate(['entry_row_id' => 'required|integer']);
        $pole = $transformer->entryRows()->where('designation', 'E')->find($request->input('entry_row_id'));
        if (! $pole) {
            throw ValidationException::withMessages(['entry_row_id' => 'Select an E pole belonging to this transformer.']);
        }
        // Meter survey identity and uploaded sources come from its starting pole.
        $request->merge(['group_number' => $pole->group_number, 'row_date' => $pole->row_date?->format('Y-m-d'),
            'gpx_source_id' => $pole->gpx_source_id, 'source_pdf_id' => $pole->source_pdf_id]);
        $data = $request->validate(['revision' => 'required|integer'] + app(ServiceCableService::class)->rules(requirePhase: true),
            ['phase.required' => 'Select the recorded meter phase before saving this service cable.']);
        unset($data['revision']);
        // Omission on an update must not preserve a previously checked exception.
        $data['phase_exception'] = $request->boolean('phase_exception');
        if (! $data['phase_exception']) $data['phase_exception_reason'] = null;
        $data = app(\App\Services\ServiceCableRoute::class)->normalize($data);
        $data['composite_identifier'] = app(SurveyWaypoint::class)->compose($data['group_number'], $data['row_date'], $data['waypoint_reference'],
            app(SurveyWaypoint::class)->settings($batch->project_id)['two_digit_year_start']);

        return $data;
    }

    public function store(SurveyBatch $batch, NetworkTransformer $transformer, array $data, ?ServiceCable $cable = null): void
    {
        if (! $transformer->service_cables_enabled) {
            throw ValidationException::withMessages(['enabled' => 'Enable meter waypoint entry for this transformer first.']);
        }
        $end = $transformer->entryRows()->findOrFail($data['entry_row_id']);
        $start = $transformer->entryRows()->where('pair_number', $end->pair_number)->where('designation', 'S')->first();
        if (app(SurveyPhaseConsistency::class)->availability($start?->conductors['N'] ?? null) !== true) {
            throw ValidationException::withMessages(['entry_row_id' => 'Record a neutral conductor on this pair’s S row before entering meter records on E.']);
        }
        $points = $batch->waypoints()->get()->toArray();
        $sources = $batch->sources()->get()->toArray();
        $proposed = $transformer->serviceCables()->when($cable, fn ($q) => $q->whereKeyNot($cable->id))->get()->map->surveyData()->all();
        $proposed[] = $data;
        app(ServiceCableService::class)->assertValid(['id' => $transformer->id, 'service_cables_enabled' => true,
            'entry_rows' => $transformer->entryRows()->get()->map->surveyData()->all(), 'service_cables' => $proposed], $points, $sources);
        // A batch waypoint is one physical endpoint, even when different survey text is entered.
        if (ServiceCable::whereIn('transformer_id', $batch->transformers()->pluck('id'))
            ->when($cable, fn ($q) => $q->whereKeyNot($cable->id))
            ->where(fn ($q) => $q->where('meter_waypoint_id', $data['meter_waypoint_id'])->orWhere('composite_identifier', $data['composite_identifier']))->exists()) {
            throw ValidationException::withMessages(['meter_waypoint_id' => 'This meter waypoint is already linked to a consumer in this batch.']);
        }
        $cable ? $cable->update($data) : $transformer->serviceCables()->create($data);
    }
}
