<?php

namespace App\Services\Mdb;

use App\Models\Mdb\PdfRow;
use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\SurveyBatch;
use Illuminate\Support\Facades\DB;

class ReviewService
{
    public function state(SurveyBatch $batch, NetworkTransformer $transformer, int $reviewerId): array
    {
        $batch->loadMissing('sources', 'waypoints');
        $transformer->load('entryRows', 'serviceCables');
        $canViewCables = auth()->user()?->canViewConsumerServiceCables() ?? false;
        $canConnect = auth()->user() && app(WorkflowAccess::class)->allowsForBatch(auth()->user(), $batch, 'surveyVerify');
        $lookups = app(EntryLookups::class)->options();
        $pdfs = $batch->sources->where('kind', 'pdf')->mapWithKeys(fn ($s) => [$s->id => $s->original_name])->all();
        $gpx = $batch->sources->where('kind', 'gpx')->mapWithKeys(fn ($s) => [$s->id => $s->original_name])->all();
        $field = function ($path, $label, $value, $type = 'text', $options = [], $group = 'Identity', $editable = true) {
            return compact('path', 'label', 'value', 'type', 'options', 'group', 'editable');
        };
        $fields = [$field('code', 'Transformer number', $transformer->code, 'text', [], 'Header', false),
            $field('capacity_kva', 'Capacity (kVA)', $transformer->capacity_kva, 'capacity', [], 'Header')];
        foreach (['substation_name'=>'Substation', 'feeder_name'=>'Feeder', 'feeder_identifier'=>'Feeder code', 'division'=>'Division',
            'subdivision'=>'Subdivision', 'subdivision_code'=>'Subdivision code', 'make'=>'Make', 'inspector'=>'Inspector',
            'location'=>'Location', 'survey_date'=>'Survey date', 'team_group'=>'Group / team', 'client_transformer_information'=>'Client transformer information'] as $key => $label) {
            $fields[] = $field('header.'.$key, $label, $transformer->header[$key] ?? null, $key === 'survey_date' ? 'date' : 'text', [], 'Header');
        }
        $fields[] = $field('header.mounting', 'Mounting', $transformer->header['mounting'] ?? null, 'select', array_combine(['Single Pole', 'Double Pole', 'Pad'], ['Single Pole', 'Double Pole', 'Pad']), 'Header');
        $fields[] = $field('header.service_category', 'Service category', $transformer->header['service_category'] ?? null, 'select', ['General Duty'=>'General Duty','Dedicated'=>'Dedicated'], 'Header');
        $page = collect($transformer->header['pages'] ?? [])->firstWhere('role', 'header');
        $fields[] = $field('source_pdf_id', 'Source PDF', $transformer->header['pdf_source_id'] ?? $page['source_pdf_id'] ?? null, 'select', $pdfs, 'Header');
        $fields[] = $field('source_page', 'Starting PDF page', $transformer->header['pdf_start_page'] ?? $page['page'] ?? null, 'number', [], 'Header');
        $location = app(SurveyWaypoint::class)->transformerLocation(['header'=>$transformer->header, 'entry_rows'=>$transformer->entryRows->map->surveyData()->all()], $batch->waypoints->toArray());
        $point = $batch->waypoints->firstWhere('id', $location['source_waypoint_id'] ?? null);
        $registeredStart = app(StartingPoleCoordinates::class)->registered(['header' => $transformer->header]);
        $fields[] = $field('transformer_gps', $registeredStart ? 'First E GPS' : 'Transformer GPS (first E)', $point?->name, 'text', [], 'Header', false);
        if ($registeredStart) {
            $fields[] = $field('header.starting_pole_coordinates.latitude', 'First S latitude (registered transformer)', $registeredStart['latitude'], 'text', [], 'Header', false);
            $fields[] = $field('header.starting_pole_coordinates.longitude', 'First S longitude (registered transformer)', $registeredStart['longitude'], 'text', [], 'Header', false);
            $fields[] = $field('header.starting_pole_coordinates.elevation', 'First S elevation (m; blank means unknown)', $registeredStart['elevation'] ?? null, 'text', [], 'Header', false);
            $modelStart = app(StartingPoleCoordinates::class)->modelPoint($registeredStart, $point?->toArray());
            if (! empty($modelStart['elevation_assumption'])) {
                $fields[] = $field('model_first_s_elevation', 'Model first S elevation (m; assumed level with first E)', $modelStart['elevation'], 'text', [], 'Header', false);
            }
            if (! empty($registeredStart['elevation_correction'])) {
                $fields[] = $field('header.starting_pole_coordinates.elevation_correction.evidence', 'Starting elevation correction evidence', $registeredStart['elevation_correction']['evidence'] ?? null, 'text', [], 'Header', false);
            }
        }
        $registration = app(\App\Services\TransformerRegistryService::class)->freeze($transformer->toArray(), $batch->feeder_id)['registry_verification'] ?? [];
        foreach (['registration_id' => 'Permanent transformer ID', 'code_status' => 'Client code verification', 'capacity_status' => 'Field capacity verification',
            'confirmed_code' => 'Current registered code', 'confirmed_capacity_kva' => 'Current registered capacity (kVA)', 'original_source_code' => 'Original client code'] as $key => $label) {
            if ($registration) $fields[] = $field('registry_verification.'.$key, $label, $registration[$key] ?? null, 'text', [], 'Reference verification', false);
        }
        $header = ['title'=>$transformer->code.' — transformer header', 'fields'=>$this->identify('header', $fields)];
        $pairs = [];
        foreach ($transformer->entryRows->groupBy('pair_number') as $number => $rows) {
            $pair = ['number'=>$number, 'rows'=>[]];
            foreach ($rows as $row) {
                $data = $row->surveyData();
                $fields = [$field('group_number','Group',$row->group_number), $field('row_date','Date (DDMMYY)',$data['row_date'],'survey-date'),
                    $field('waypoint_reference','GPS number',$row->waypoint_reference),
                    $field('source_pdf_id','Source PDF',$row->source_pdf_id,'select',$pdfs), $field('source_page','PDF page',$row->source_page,'number'),
                    $field('gpx_source_id','GPX source',$row->gpx_source_id,'select',$gpx)];
                if ($row->designation === 'S' && $row->pair_number == $transformer->entryRows->min('pair_number')) {
                    $fields[5]['label'] = 'Coordinate source (same as first E)';
                    $fields[5]['value'] = $point?->source_file_id;
                    $fields[5]['empty_label'] = 'Awaiting first E GPX coordinates';
                    $fields[5]['editable'] = false;
                    if ($registeredStart) {
                        $fields[5]['label'] = 'Coordinate source (registered transformer)';
                        $fields[5]['type'] = 'text';
                        $fields[5]['value'] = 'Latitude '.$registeredStart['latitude'].', longitude '.$registeredStart['longitude'];
                    }
                }
                $fields[] = $field('source_row', 'PDF row / reference', $row->source_row);
                foreach (['R','Y','B','N'] as $phase) {
                    $value = $row->conductors[$phase] ?? null;
                    $fields[] = $field('conductors.'.$phase, $phase === 'N' ? 'Neutral' : $phase, $value === '' ? '__none__' : $value,
                        'select', ['__none__'=>'None / Not Present'] + $lookups['conductors'], 'Electrical');
                }
                $fields[] = $field('equipment_type','Type',$row->equipment_type,'select',$lookups['equipment_types'],'Electrical');
                $fields[] = $field('pole_class','Pole class',$row->pole_class,'select',$lookups['pole_classes'],'Electrical');
                $heightInFeet = $row->pole_height === null ? null : round((float) $row->pole_height * ($row->pole_height_unit === 'm' ? 3.280839895 : 1), 4);
                $fields[] = $field('pole_height','Pole / tower height (ft)',$heightInFeet,'height',[],'Electrical');
                $fields[] = $field('pole_height_unit','Height unit','ft','text',[],'Electrical',false);
                $canEditConsumers = $row->designation === 'E';
                foreach (EntryLookups::CONSUMERS as $key => $description) {
                    $fields[] = $field('consumers.'.$key,strtoupper($key).' — '.$description,$row->consumers[$key] ?? null,'number',[],'Consumers',$canEditConsumers);
                    if (in_array($key, EntryLookups::SINGLE_PHASE_CONSUMERS, true)) {
                        foreach (['R', 'Y', 'B'] as $phase) {
                            $fields[] = $field('consumer_phases.'.$key.'.'.$phase, strtoupper($key).' '.$phase.' phase customers',
                                $data['consumer_phases'][$key][$phase] ?? null, 'number', [], 'Consumers', $canEditConsumers);
                        }
                    }
                }
                $fields[] = $field('intersection','Intersection',$row->intersection,'boolean',[],'Consumers');
                foreach ($row->pv_details ?? [] as $index => $pv) {
                    foreach (['reference'=>'Consumer reference','service_load_kw'=>'Service load (kW)','installed_capacity_kw'=>'Solar capacity (kW)','meter_number'=>'Meter Number','remarks'=>'Remarks'] as $key=>$label) {
                        $fields[] = $field('pv_details.'.$index.'.'.$key,'PV '.($index+1).' '.$label,$pv[$key] ?? null,str_ends_with($key,'_kw') ? 'number' : 'text',[],'PV',$canEditConsumers);
                    }
                }
                if ($canViewCables) {
                    foreach ($transformer->serviceCables->where('entry_row_id', $row->id) as $cable) {
                        foreach (['composite_identifier' => 'Meter waypoint', 'category' => 'Category', 'consumer_number' => 'Consumer number',
                            'consumer_reference' => 'Consumer reference', 'meter_number' => 'Meter number', 'phase' => 'Recorded phase',
                            'conductor_code' => 'Cable library code', 'measured_length_m' => 'Measured length (m)', 'length_evidence' => 'Length evidence',
                            'source_pdf_id' => 'PDF source', 'source_page' => 'PDF page', 'source_row' => 'PDF row', 'remarks' => 'Remarks'] as $key => $label) {
                            $fields[] = $field('service_cables.'.$cable->id.'.'.$key, 'Meter '.$cable->consumer_number.' '.$label, $cable->$key,
                                'text', [], 'Service cables', $canConnect && $key !== 'source_pdf_id');
                            if ($key === 'composite_identifier' && $canConnect) {
                                $fields[array_key_last($fields)] += $cable->only(['meter_waypoint_id', 'phase_exception', 'phase_exception_reason', 'route_points']);
                            }
                        }
                        $point = $batch->waypoints->firstWhere('id', $cable->meter_waypoint_id);
                        if ($cable->phase_exception) {
                            $fields[] = $field('service_cables.'.$cable->id.'.phase_exception', 'Meter '.$cable->consumer_number.' Supply exception',
                                'Confirmed: equal load allocation across '.$cable->phase, 'text', [], 'Service cables', false);
                            $fields[] = $field('service_cables.'.$cable->id.'.phase_exception_reason', 'Meter '.$cable->consumer_number.' Supply exception reason',
                                $cable->phase_exception_reason, 'text', [], 'Service cables', $canConnect);
                        }
                        foreach (['latitude', 'longitude'] as $axis) {
                            $fields[] = $field('service_cables.'.$cable->id.'.'.$axis, 'Meter '.$cable->consumer_number.' '.$axis, $point?->$axis,
                                'text', [], 'Service cables', false);
                        }
                    }
                }
                $pair['rows'][$row->designation] = ['id'=>$row->id, 'designation'=>$row->designation, 'data'=>$data,
                    'fields'=>$this->identify('row.'.$row->id, $fields)];
            }
            $pairs[] = $pair;
        }
        $checks = DB::table('mdb_review_checks')->where('transformer_id',$transformer->id)->where('reviewer_id',$reviewerId)->pluck('value_hash','field_key');
        $all = collect($header['fields'])->concat(collect($pairs)->flatMap(fn ($pair) => collect($pair['rows'])->flatMap(fn ($row) => $row['fields'])));
        $checked = $all->filter(fn ($field) => ($checks[$field['key']] ?? null) === $field['hash'])->pluck('key')->values()->all();

        return ['batch_id'=>$batch->id,'transformer_id'=>$transformer->id,'revision'=>$batch->revision,'header'=>$header,'pairs'=>$pairs,
            'connection_options' => $canConnect ? $this->connectionOptions($batch, $pdfs, $gpx, $canViewCables) : null,
            'can_view_service_cables' => $canViewCables,
            'transformer_approvals' => $batch->staged_workflow ? app(TransformerApproval::class)->state($batch) : null,
            'checked'=>$checked,'total'=>$all->count(), 'issues'=>array_values(array_filter(app(EntryService::class)->issues($batch), fn ($issue) => $issue['transformer_id'] === $transformer->id)), 'entry_settings'=>app(SurveyWaypoint::class)->settings($batch->project_id)];
    }

    private function connectionOptions(SurveyBatch $batch, array $pdfs, array $gpx, bool $canViewCables): array
    {
        $ready = array_intersect_key($gpx, $batch->sources->where('status', 'ready')->keyBy('id')->all());
        $identity = app(SurveyWaypoint::class);

        return [
            'consumers' => EntryLookups::CONSUMERS,
            'conductors' => $canViewCables ? ApprovedWarehouse::conductors() : [],
            'points' => $batch->waypoints->filter(fn ($point) => isset($ready[$point->source_file_id])
                && ! $point->generation_input_id && ! $point->gpx_waypoint_id
                && preg_match('/^\d{3}$/D', (string) $point->name)
                && $identity->validCoordinates($point->toArray()))
                ->map->only(['id', 'name', 'source_file_id', 'latitude', 'longitude'])->values()->all(),
            'pdf_rows' => PdfRow::whereIn('source_file_id', array_keys($pdfs))->whereNull('entry_row_id')
                ->orderBy('page')->orderBy('row_number')->get(['id', 'source_file_id', 'page', 'row_number'])->toArray(),
        ];
    }

    private function identify(string $prefix, array $fields): array
    {
        // A correction makes this complete header/row require a fresh check.
        $hash = hash('sha256', json_encode(array_column($fields, 'value', 'path'), JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE));
        foreach ($fields as &$field) {
            $field['key'] = $prefix.'.'.$field['path'];
            $field['hash'] = $hash;
        }

        return $fields;
    }
}
