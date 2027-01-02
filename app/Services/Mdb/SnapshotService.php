<?php

namespace App\Services\Mdb;

use App\Models\Mdb\Configuration;
use App\Models\Mdb\Revision;
use App\Models\Mdb\SurveyBatch;
use App\Models\Mdb\Template;
use Illuminate\Support\Facades\DB;
use LogicException;

class SnapshotService
{
    public function capture(SurveyBatch $batch, int $actorId, ?int $transformerId = null): Revision
    {
        return DB::transaction(function () use ($batch, $actorId, $transformerId): Revision {
            $locked = SurveyBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            // Staged PDF verification approves observations. Legacy captures retain their original shape.
            $snapshot = $this->snapshot($locked, false, ! $locked->staged_workflow);
            if ($transformerId !== null) {
                $snapshot = app(TransformerSnapshotScope::class)->select($snapshot, $transformerId);
            }
            $snapshot = $this->model($snapshot);
            $hash = $this->hash($snapshot);
            $existing = $locked->revisions()->where('number', $locked->revision)->first();
            if ($existing) {
                if (! hash_equals($existing->sha256, $hash)) {
                    throw new LogicException('This revision has already been frozen with different data. Advance the batch revision before capturing edits.');
                }

                return $existing;
            }

            return Revision::create([
                'batch_id' => $locked->id, 'number' => $locked->revision,
                'snapshot' => $snapshot, 'sha256' => $hash,
                'created_by' => $actorId, 'frozen_at' => now('UTC'),
            ]);
        });
    }

    public function transformerSnapshot(SurveyBatch $batch, int $transformerId): array
    {
        $snapshot = app(TransformerSnapshotScope::class)->select($this->snapshot($batch, false), $transformerId);

        return $this->model($snapshot);
    }

    /** Replay the original defaults to check observations independently of current settings. */
    public function approvalView(SurveyBatch $batch, array $approved, ?int $transformerId): array
    {
        $survey = $this->snapshot($batch, false, false);
        $survey['configuration'] = $approved['configuration'] ?? null;
        $survey['template'] = $approved['template'] ?? null;
        if ($transformerId !== null) {
            $survey = app(TransformerSnapshotScope::class)->select($survey, $transformerId);
        }

        $survey = $this->model($survey);
        $this->matchLegacyCableDefaults($survey, $approved);

        return $survey;
    }

    /** The December 21 migration added false/null to existing cables. Only replay
     * that exact pair when both keys were absent from the verifier's copy.
     */
    private function matchLegacyCableDefaults(array &$live, array $approved): void
    {
        foreach ($live['service_cables'] ?? [] as $index => $cable) {
            $original = $approved['service_cables'][$index] ?? null;
            if (isset($original['id']) && $original['id'] === ($cable['id'] ?? null)
                && ! array_key_exists('phase_exception', $original)
                && ! array_key_exists('phase_exception_reason', $original)
                && ($cable['phase_exception'] ?? null) === false
                && array_key_exists('phase_exception_reason', $cable)
                && $cable['phase_exception_reason'] === null) {
                unset($live['service_cables'][$index]['phase_exception'], $live['service_cables'][$index]['phase_exception_reason']);
            }
        }
        foreach (['transformers', 'sections'] as $group) {
            foreach ($live[$group] ?? [] as $index => $child) {
                $this->matchLegacyCableDefaults($live[$group][$index], $approved[$group][$index] ?? []);
            }
        }
    }

    /** Called after approval checks. Start with entry values so old defaults cannot carry over. */
    public function exportView(SurveyBatch $batch, Revision $revision, ?int $transformerId): array
    {
        $data = $this->snapshot($batch, false);
        $data['batch']['revision'] = $revision->number;
        $data['generation_inputs'] = $revision->snapshot['generation_inputs'] ?? [];
        if ($transformerId !== null) {
            $data = app(TransformerSnapshotScope::class)->select($data, $transformerId);
        }

        return $this->model($data);
    }

    private function model(array $snapshot): array
    {
        $snapshot = app(EngineeringConfiguration::class)->apply($snapshot);

        return json_decode(json_encode($snapshot, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    /** An editing transaction owns revision advancement; this only revokes approval. */
    public function invalidate(SurveyBatch $batch): void
    {
        DB::transaction(function () use ($batch): void {
            $locked = SurveyBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $locked->forceFill(['approved_revision_id' => null, 'status' => 'draft'])->save();
            if ($locked->staged_workflow && $locked->survey_status === 'approved') {
                $locked->update(['survey_status' => 'returned',
                    'survey_verifier_id' => null, 'survey_verified_at' => null,
                    'survey_remarks' => 'Approval was invalidated because survey data changed. Submit the updated survey for verification.']);
            }
            $exports = $locked->exports()->whereNull('superseded_at');
            if ($locked->staged_workflow && $locked->survey_status === 'awaiting_verification') {
                app(TransformerApproval::class)->pruneInvalid($locked);
                // Individual exports recheck their own frozen scope. Corrections
                // to another transformer must not revoke an unchanged export.
                $exports->whereNotIn('revision_id', $locked->transformerApprovals()->whereNotNull('revision_id')->select('revision_id'));
            }
            $exports->update(['superseded_at' => now('UTC'), 'updated_at' => now('UTC')]);
            $batch->setRawAttributes($locked->getAttributes(), true);
        });
    }

    public function engineeringInputs(SurveyBatch $batch): array
    {
        $configuration = Configuration::where('project_id', $batch->project_id)->first();
        $templateId = $configuration?->settings['template_id'] ?? null;
        $templateQuery = Template::where('active', true);
        if (! GenerationMode::simple($configuration) || ! $templateId) {
            $templateQuery->whereNotNull('approved_at')->whereNotNull('approved_by');
        }
        $template = $templateId ? $templateQuery->whereKey($templateId)->first() : $templateQuery->orderByDesc('id')->first();
        if (GenerationMode::simple($configuration) && ! $templateId && ! $template) {
            $template = app(SchemaTemplate::class)->current();
        }

        return [
            'configuration' => $configuration?->only(['id', 'project_id', 'epsg', 'revision', 'settings', 'load_assumptions', 'approved_by', 'approved_at']),
            'template' => $template?->only(['id', 'code', 'version', 'sha256', 'synergee_version', 'metadata', 'approved_by', 'approved_at']),
        ];
    }

    public function snapshot(SurveyBatch $batch, bool $applyEngineering = true, bool $includeSettings = true): array
    {
        $batch->load(['sources', 'generationInputs', 'waypoints', 'transformers.sections.consumers', 'transformers.sections.pvRecords', 'transformers.pvRecords', 'transformers.entryRows', 'transformers.serviceCables']);
        $inputs = $includeSettings ? $this->engineeringInputs($batch) : ['configuration' => null, 'template' => null];
        $data = [
            'schema_version' => 1,
            'batch' => $batch->only(['id', 'project_id', 'feeder_id', 'survey_team_id', 'survey_date', 'revision']),
            'sources' => $batch->sources->sortBy('id')->values()->map(fn ($source) => $source->only(['id', 'kind', 'disk', 'path', 'original_name', 'sha256', 'bytes', 'mime', 'version', 'parent_source_id', 'uploaded_by', 'status', 'metadata']))->all(),
            'generation_inputs' => $batch->generationInputs->sortBy('id')->values()->map(fn ($input) => $input->only(['id', 'kind', 'original_name', 'sha256', 'bytes']))->all(),
            'waypoints' => $batch->waypoints->sortBy('id')->values()->map(function ($waypoint) {
                $point = $waypoint->only(['id', 'batch_id', 'source_file_id', 'generation_input_id', 'name', 'latitude', 'longitude', 'elevation', 'description', 'original_entry', 'correction', 'correction_approved_by']);
                $point['recorded_at'] = $waypoint->recorded_at?->utc()->toIso8601String();
                $point['correction_approved_at'] = $waypoint->correction_approved_at?->utc()->toIso8601String();

                return $point;
            })->all(),
            'transformers' => $batch->transformers->sortBy('id')->values()->map(function ($transformer) {
                $data = $transformer->only(['id', 'batch_id', 'code', 'capacity_kva', 'source_waypoint_id', 'header', 'original_header']);
                if ($transformer->service_cables_enabled || $transformer->serviceCables->isNotEmpty()) {
                    $data['service_cables_enabled'] = $transformer->service_cables_enabled;
                    $data['service_cables'] = $transformer->serviceCables->map->surveyData()->all();
                }
                // Leave legacy snapshots byte-for-byte compatible when no new rows exist.
                if ($transformer->entryRows->isNotEmpty()) {
                    $data['entry_rows'] = $transformer->entryRows->map->surveyData()->values()->all();
                }
                $data['sections'] = $transformer->sections->sortBy('id')->values()->map(function ($section) use ($transformer) {
                    $data = $section->only(['id', 'transformer_id', 'start_waypoint_id', 'end_waypoint_id', 'start_reference', 'end_reference', 'start_source_file_id', 'end_source_file_id', 'phases', 'conductors', 'equipment_ref', 'equipment_type', 'pole_class', 'pole_height', 'pole_height_unit', 'geometry', 'measured_length_m', 'measured_length_reason', 'length_approved_by', 'source_pdf_id', 'source_page', 'source_row', 'original_entry']);
                    $data['consumers'] = $section->consumers->sortBy('id')->values()->map(fn ($consumer) => $consumer->only(['id', 'section_id', 'category', 'count', 'original_value', 'demand']))->all();
                    $endRows = $transformer->entryRows->where('section_id', $section->id)->where('designation', 'E')->pluck('id');
                    $cables = $transformer->serviceCables->whereIn('entry_row_id', $endRows)->map->surveyData()->values()->all();
                    if ($cables) $data['service_cables'] = $cables;
                    $data['pv_records'] = $section->pvRecords->sortBy('id')->values()->map(fn ($pv) => $pv->only(array_merge(['id', 'transformer_id', 'section_id', 'reference', 'installed_capacity_kw', 'remarks', 'original_entry'], $pv->entry_row_id ? ['entry_row_id', 'service_load_kw'] : [], $pv->meter_number !== null ? ['meter_number'] : [])))->all();

                    return $data;
                })->all();
                $data['pv_records'] = $transformer->pvRecords->sortBy('id')->values()->map(fn ($pv) => $pv->only(array_merge(['id', 'transformer_id', 'section_id', 'reference', 'installed_capacity_kw', 'remarks', 'original_entry'], $pv->entry_row_id ? ['entry_row_id', 'service_load_kw'] : [], $pv->meter_number !== null ? ['meter_number'] : [])))->all();

                return app(\App\Services\TransformerRegistryService::class)->freeze($data, $transformer->batch->feeder_id);
            })->all(),
            'configuration' => $inputs['configuration'],
            'template' => $inputs['template'],
        ];
        $data['batch']['survey_date'] = $batch->survey_date->format('Y-m-d');
        // Resolve exact references only. Retain original text and source provenance;
        // no connection is inferred from waypoint names or observation times.
        foreach ($data['transformers'] as &$transformer) {
            $transformer = app(SurveyWaypoint::class)->transformerLocation($transformer, $data['waypoints']);
            foreach ($transformer['sections'] as &$section) {
                foreach (['start', 'end'] as $endpoint) {
                    if ($endpoint === 'start' && ($section['original_entry']['start_coordinate_source'] ?? null) === 'kmz' && empty($section['start_waypoint_id'])) {
                        continue; // A coincident GPX number must not replace KMZ coordinate evidence.
                    }
                    if (($section[$endpoint.'_waypoint_id'] ?? null) !== null) {
                        continue;
                    }
                    $reference = $section[$endpoint.'_reference'] ?? null;
                    $sourceId = $section[$endpoint.'_source_file_id'] ?? null;
                    if ($reference === null || trim((string) $reference) === '') {
                        continue;
                    }
                    $matches = app(SurveyWaypoint::class)->matches(['waypoint_reference' => $reference, 'gpx_source_id' => $sourceId,
                        'row_date' => $section['original_entry'][$endpoint.'_row_date'] ?? null], $data['waypoints']);
                    if (count($matches) === 1) {
                        $section[$endpoint.'_waypoint_id'] = $matches[0]['id'];
                        $section[$endpoint.'_source_file_id'] ??= $matches[0]['source_file_id'];
                    }
                }
            }
            unset($section);
            $transformer = app(SurveyWaypoint::class)->firstPairCoordinates($transformer, $data['waypoints']);
        }
        unset($transformer);

        // Remove Carbon instances before applying the engineering settings.
        $data = json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        if ($applyEngineering) {
            $data = app(EngineeringConfiguration::class)->apply($data);
        }
        // Derived demand introduces whole-number floats (for example 2.0 kVA).
        // Eloquent's JSON storage writes these as integers. Normalize the final
        // snapshot before hashing so the frozen checksum survives persistence.
        return json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    public function hash(array $snapshot): string
    {
        return hash('sha256', json_encode($this->canonicalize($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = $this->canonicalize($item);
            }
        }

        return $value;
    }
}
