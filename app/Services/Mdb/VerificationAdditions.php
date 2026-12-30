<?php

namespace App\Services\Mdb;

use App\Http\Controllers\MdbOperatorEntryController;
use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\SurveyBatch;
use App\Models\Mdb\Waypoint;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VerificationAdditions
{
    public function __construct(private EntryService $entries, private SurveyWaypoint $identity) {}

    public function pole(Request $request, SurveyBatch $batch, NetworkTransformer $network): void
    {
        $input = $request->validate([
            'entry_row_id' => 'required|integer',
            'pole_waypoint_id' => 'required|integer',
            'group_number' => ['required', 'string', 'regex:/^\d{2}$/D'],
            'row_date' => 'required|date_format:Y-m-d',
            'source_pdf_id' => 'required|integer',
            'source_page' => 'required|integer|min:1',
            'start_pdf_row' => 'nullable|integer',
            'end_pdf_row' => 'nullable|integer',
            'conductors' => 'required|array:R,Y,B,N',
            'equipment_type' => 'required|string',
            'pole_class' => 'required|string',
            'pole_height' => 'required|numeric',
            'intersection' => 'required|boolean',
        ]);
        $origin = $network->entryRows()->where('designation', 'E')->findOrFail($input['entry_row_id']);
        $upstream = $network->entryRows()->where('pair_number', $origin->pair_number)->where('designation', 'S')->firstOrFail();
        $point = $this->point($batch, $input['pole_waypoint_id']);
        $reference = $this->identity->compose($input['group_number'], $input['row_date'], $point->name,
            $this->identity->settings($batch->project_id)['two_digit_year_start']);
        $rows = $network->entryRows()->get();
        $points = $batch->waypoints->toArray();
        $matches = $this->identity->matches($origin->surveyData(), $points);
        $selected = $this->identity->matches([
            'waypoint_reference' => $point->name, 'gpx_source_id' => $point->source_file_id, 'row_date' => $input['row_date'],
        ], $points);
        if (count($selected) !== 1 || $selected[0]['id'] !== $point->id) {
            throw ValidationException::withMessages(['pole_waypoint_id' => 'Select the GPX point matching the survey date and file.']);
        }
        if (count($matches) !== 1 || ! $this->identity->validCoordinates($matches[0])) {
            throw ValidationException::withMessages(['entry_row_id' => 'Resolve the starting pole GPX point first.']);
        }
        // A pole can appear in several spans. A meter endpoint cannot also be a pole.
        $sameGps = $rows->where('waypoint_reference', $point->name);
        $used = $network->serviceCables()->where(fn ($query) => $query->where('meter_waypoint_id', $point->id)
            ->orWhere('composite_identifier', $reference))->exists();
        if ($used || $rows->contains('composite_identifier', $reference)
            || $sameGps->contains(fn ($row) => collect($this->identity->matches($row->surveyData(), $points))->contains('id', $point->id))) {
            throw ValidationException::withMessages(['pole_waypoint_id' => 'This waypoint is already a pole or meter. Select an unused GPX point.']);
        }
        $available = EntryLookups::phase($upstream->conductors)['phases'];
        $span = EntryLookups::phase(array_map(fn ($code) => $code === '__none__' ? '' : $code, $input['conductors']))['phases'];
        if (! $span || array_diff($span, $available)) {
            throw ValidationException::withMessages(['conductors' => 'Choose at least one phase supplied by the starting pole.']);
        }

        $common = [
            'revision' => $batch->revision, 'pair_number' => $rows->max('pair_number') + 1,
            'identity_version' => 2, 'conductors' => $input['conductors'],
            'source_pdf_id' => $input['source_pdf_id'], 'source_page' => $input['source_page'],
            'consumers' => array_fill_keys(array_keys(EntryLookups::CONSUMERS), null),
            'correction_reason' => $request->input('correction_reason'),
        ];
        $start = $origin->only(['group_number', 'waypoint_reference', 'gpx_source_id', 'equipment_type', 'pole_class'])
            + ['row_date' => $origin->row_date?->format('Y-m-d'), 'intersection' => false,
                'pole_height' => $origin->pole_height_unit === 'm' ? round($origin->pole_height * 3.280839895, 4) : $origin->pole_height,
                'pdf_progress_row_id' => $input['start_pdf_row'] ?? null];
        $end = array_intersect_key($input, array_flip(['group_number', 'row_date', 'equipment_type', 'pole_class', 'pole_height', 'intersection']))
            + ['waypoint_reference' => $point->name, 'gpx_source_id' => $point->source_file_id,
                'pdf_progress_row_id' => $input['end_pdf_row'] ?? null];
        // The caller holds the batch lock and owns one revision for the entire correction.
        foreach (['S' => $start, 'E' => $end] as $designation => $fields) {
            $row = Request::create('/', 'POST', $common + $fields + [
                'designation' => $designation, 'client_uuid' => (string) Str::uuid(), 'save_uuid' => (string) Str::uuid(),
            ]);
            $row->setUserResolver($request->getUserResolver());
            $row->attributes->set('mdb_verifier_correction', true);
            app(MdbOperatorEntryController::class)->persistRow($row, $batch, $network, withinPair: true);
        }
    }

    public function deleteCable(NetworkTransformer $network, int $cableId): void
    {
        $cable = $network->serviceCables()->lockForUpdate()->findOrFail($cableId);
        $pole = $network->entryRows()->where('designation', 'E')->findOrFail($cable->entry_row_id);
        $cable->delete();
        $this->entries->synchronizePair($network, $pole->pair_number);
    }

    public function cable(Request $request, SurveyBatch $batch, NetworkTransformer $network): void
    {
        $cable = null;
        if ($request->input('action') === 'edit_cable') {
            $input = $request->validate(['cable_id' => 'required|integer']);
            $cable = $network->serviceCables()->lockForUpdate()->findOrFail($input['cable_id']);
            $changes = $request->only([
                'revision', 'meter_waypoint_id', 'category', 'consumer_number', 'consumer_reference',
                'meter_number', 'phase', 'phase_exception', 'phase_exception_reason', 'conductor_code',
                'measured_length_m', 'length_evidence', 'source_page', 'source_row', 'remarks', 'route_points',
            ]);
            if (isset($changes['meter_waypoint_id']) && (int) $changes['meter_waypoint_id'] !== $cable->meter_waypoint_id
                && $cable->route_points && ! array_key_exists('route_points', $changes)) {
                throw ValidationException::withMessages(['route_points' => 'Review the route when changing the meter waypoint.']);
            }
            $request = Request::create('/', 'POST', array_replace($cable->surveyData(), $changes));
        }
        $ids = $request->validate(['meter_waypoint_id' => 'required|integer', 'entry_row_id' => 'required|integer']);
        $point = $this->point($batch, $ids['meter_waypoint_id']);
        $request->merge(['waypoint_reference' => $point->name]);
        $entry = app(ServiceCableEntry::class);
        $data = $entry->validated($request, $batch, $network);
        $pole = $network->entryRows()->findOrFail($data['entry_row_id']);
        if ($point->source_file_id != $pole->gpx_source_id || $point->name === $pole->waypoint_reference) {
            throw ValidationException::withMessages(['meter_waypoint_id' => 'Select a separate meter waypoint from this pole GPX file.']);
        }
        if (! $network->service_cables_enabled) {
            $network->update(['service_cables_enabled' => true]);
        }
        $entry->store($batch, $network, $data, $cable);
        $this->entries->synchronizePair($network, $pole->pair_number);
    }

    private function point(SurveyBatch $batch, int $id): Waypoint
    {
        $point = $batch->waypoints()->findOrFail($id);
        if (! preg_match('/^\d{3}$/D', (string) $point->name) || ! $this->identity->validCoordinates($point->toArray())
            || ! $batch->sources()->where('kind', 'gpx')->where('status', 'ready')->whereKey($point->source_file_id)->exists()
            || $point->generation_input_id || $point->gpx_waypoint_id) {
            throw ValidationException::withMessages(['waypoint' => 'Select a valid three-digit GPX waypoint in this batch.']);
        }

        return $point;
    }
}