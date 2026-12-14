<?php

namespace Tests\Unit;

use App\Models\Mdb\Waypoint;
use App\Services\Mdb\NetworkValidator;
use App\Services\Mdb\ProjectionService;
use App\Services\Mdb\SnapshotService;
use PHPUnit\Framework\TestCase;

class MdbNetworkValidatorTest extends TestCase
{
    private function validator(): NetworkValidator
    {
        $projection = new class extends ProjectionService
        {
            public function projectMany(array $points, int $epsg): array
            {
                return array_map(fn ($point) => ['x' => $point['longitude'] * 100000, 'y' => $point['latitude'] * 100000], $points);
            }
        };

        return new NetworkValidator($projection, new SnapshotService);
    }

    private function fixture(): array
    {
        $row = fn ($id, $from, $to) => [
            'id' => $id, 'start_reference' => $from, 'end_reference' => $to, 'start_source_file_id' => 1, 'end_source_file_id' => 1,
            'phases' => ['R', 'N'], 'conductors' => ['R' => 'DOG', 'N' => 'DOG'], 'equipment_type' => 'pole', 'equipment_ref' => 'POLE',
            'pole_class' => 'concrete', 'pole_height' => 11, 'pole_height_unit' => 'm', 'source_pdf_id' => 2, 'source_page' => 1, 'source_row' => (string) $id,
            'original_entry' => ['manually_verified' => true],
            'consumers' => array_map(fn ($category) => ['category' => $category, 'count' => 0, 'original_value' => '0', 'demand' => null], ['rs', 'rl', 'sc', 'lc', 'si', 'li', 'pb', 'ag', 'st']),
        ];

        return [
            'batch' => ['id' => 1, 'project_id' => 1],
            'configuration' => ['epsg' => 32643, 'approved_by' => 1, 'approved_at' => '2026-10-09T00:00:00Z', 'load_assumptions' => ['method' => 'measured'], 'settings' => [
                'frequency_hz' => 50, 'nominal_voltage_kv' => 0.415, 'conductor_library_revision' => 'v1', 'transformer_library_revision' => 'v1',
                'mapping' => ['version' => 'v1', 'reviewed_by' => 1, 'reviewed_at' => '2026-10-09T00:00:00Z', 'networks' => ['T1' => ['source_nodes' => [['key' => 'source']], 'source_sections' => [['key' => 'supply']], 'transformer_fields' => ['TransformerType' => '100KVA']]]],
            ]],
            'template' => ['approved_by' => 1, 'approved_at' => '2026-10-09T00:00:00Z', 'metadata' => ['equipment_references' => ['conductors' => ['DOG'], 'configurations' => ['POLE'], 'transformers' => ['100KVA']]]],
            'sources' => [
                ['id' => 1, 'kind' => 'gpx', 'status' => 'ready', 'original_name' => 'points.gpx', 'sha256' => str_repeat('a', 64)],
                ['id' => 2, 'kind' => 'pdf', 'status' => 'ready', 'original_name' => 'survey.pdf', 'sha256' => str_repeat('b', 64), 'metadata' => ['page_count' => 27]],
            ],
            'waypoints' => [
                ['id' => 1, 'batch_id' => 1, 'source_file_id' => 1, 'name' => '001', 'latitude' => 31.7, 'longitude' => 73.5],
                ['id' => 2, 'batch_id' => 1, 'source_file_id' => 1, 'name' => '10', 'latitude' => 31.7, 'longitude' => 73.501],
                ['id' => 3, 'batch_id' => 1, 'source_file_id' => 1, 'name' => 'SSS', 'latitude' => 31.701, 'longitude' => 73.5],
            ],
            'transformers' => [['id' => 1, 'code' => 'T1', 'capacity_kva' => 100, 'source_waypoint_id' => 1, 'header' => ['manually_verified' => true,
                'feeder_identifier' => 'F1', 'feeder_name' => 'Survey feeder', 'substation_identifier' => 'G1', 'substation_name' => 'Survey substation',
                'make' => 'Surveyed make', 'location' => 'Verified location', 'mounting' => 'Double pole', 'survey_date' => '2026-10-09', 'team_group' => 'S1', 'inspector' => 'Survey inspector',
                'pages' => [['source_pdf_id' => 2, 'page' => 1, 'role' => 'header', 'confirmed' => true]],
            ], 'sections' => [$row(1, '001', '10'), $row(2, '001', 'SSS')]]],
        ];
    }

    public function test_meter_number_can_identify_pv_without_consumer_reference(): void
    {
        $data = $this->fixture();
        $data['transformers'][0]['pv_records'] = [['reference' => '', 'meter_number' => '001-AB/09', 'installed_capacity_kw' => 5, 'original_entry' => []]];
        $codes = array_column($this->validator()->validate($data)['errors'], 'code');
        self::assertNotContains('incomplete_pv_record', $codes);
        $data['transformers'][0]['pv_records'][0]['meter_number'] = '';
        self::assertContains('incomplete_pv_record', array_column($this->validator()->validate($data)['errors'], 'code'));
    }

    public function test_pdf_entry_pv_capacity_is_optional_but_identifier_is_required(): void
    {
        $data = $this->fixture();
        $data['transformers'][0]['pv_records'] = [['entry_row_id' => 1, 'reference' => 'C-01', 'installed_capacity_kw' => null, 'original_entry' => []]];
        self::assertNotContains('incomplete_pv_record', array_column($this->validator()->validate($data)['errors'], 'code'));
        $data['transformers'][0]['pv_records'][0]['reference'] = '';
        self::assertContains('incomplete_pv_record', array_column($this->validator()->validate($data)['errors'], 'code'));
        $data['transformers'][0]['pv_records'][0]['meter_number'] = 'M-01';
        self::assertNotContains('incomplete_pv_record', array_column($this->validator()->validate($data)['errors'], 'code'));
        $data['transformers'][0]['pv_records'][0]['installed_capacity_kw'] = -1;
        self::assertContains('incomplete_pv_record', array_column($this->validator()->validate($data)['errors'], 'code'));
    }

    public function test_kmz_start_requires_its_own_coordinates_for_generation(): void
    {
        $data = $this->fixture();
        $data['transformers'][0]['sections'][0]['original_entry']['start_coordinate_source'] = 'kmz';
        $result = $this->validator()->validate($data);
        self::assertContains('missing_kmz_coordinates', array_column($result['errors'], 'code'));
    }

    public function test_branches_follow_exact_pairs_preserving_text_names(): void
    {
        $result = $this->validator()->validate($this->fixture());
        self::assertTrue($result['valid'], json_encode($result['errors']));
        self::assertCount(3, $result['topology'][0]['nodes']);
        self::assertSame([1, 1], array_column($result['topology'][0]['sections'], 'start_waypoint_id'));
        self::assertSame([2, 3], array_column($result['topology'][0]['sections'], 'end_waypoint_id'));
        self::assertEqualsWithDelta(100.0, $result['topology'][0]['sections'][0]['estimated_length_m'], 0.001);
        self::assertSame('endpoint_estimate', $result['topology'][0]['sections'][0]['length_kind']);
        self::assertSame($result['topology'], $this->validator()->validate($this->fixture())['topology']);
    }

    public function test_validation_reports_elevation_adjusted_length_and_missing_elevation_fallback(): void
    {
        $data = $this->fixture();
        $data['waypoints'][0]['elevation'] = 0;
        $data['waypoints'][1]['elevation'] = 10;
        $result = $this->validator()->validate($data);
        self::assertTrue($result['valid'], json_encode($result['errors']));
        $edges = $result['topology'][0]['sections'];
        self::assertEqualsWithDelta(100, $edges[0]['horizontal_length_m'], 0.001);
        self::assertEqualsWithDelta(hypot(100, 10), $edges[0]['length_m'], 0.001);
        self::assertSame('elevation_adjusted', $edges[0]['elevation_status']);
        self::assertSame('horizontal_missing_elevation', $edges[1]['elevation_status']);
        self::assertContains('length_elevation_unavailable', array_column($result['warnings'], 'code'));

        $data['transformers'][0]['sections'][0] += ['measured_length_m' => 120, 'measured_length_reason' => 'Verified tape measurement', 'length_approved_by' => 1];
        self::assertSame(120.0, $this->validator()->validate($data)['topology'][0]['sections'][0]['length_m']);
    }

    public function test_validation_preserves_elevation_for_geometry_and_approved_coordinate_corrections(): void
    {
        $data = $this->fixture();
        $data['waypoints'][0]['elevation'] = 0;
        $data['waypoints'][1]['elevation'] = 0;
        $data['waypoints'][1] += ['correction' => ['latitude' => 31.7, 'longitude' => 73.501, 'elevation' => 10, 'reason' => 'Verified correction'],
            'correction_approved_by' => 1, 'correction_approved_at' => '2026-10-20T00:00:00Z'];
        $data['transformers'][0]['sections'][0]['geometry'] = [['latitude' => 31.7, 'longitude' => 73.5005, 'elevation' => 20]];
        $edge = $this->validator()->validate($data)['topology'][0]['sections'][0];
        self::assertEqualsWithDelta(hypot(50, 20) + hypot(50, 10), $edge['length_m'], 0.001);
        self::assertSame('elevation_adjusted', $edge['elevation_status']);
    }

    public function test_horizontal_policy_keeps_geometry_sag_and_measurements_and_demotes_elevation_conflicts(): void
    {
        $data = $this->fixture();
        $data['configuration']['settings']['engineering'] = ['length_method' => 'horizontal', 'sag_allowance_percent' => 2.5];
        $data['waypoints'][0]['elevation'] = 20000;
        $data['waypoints'][1]['elevation'] = 13715;
        $data['transformers'][0]['sections'][0]['geometry'] = [['latitude' => 31.7005, 'longitude' => 73.5005, 'elevation' => 40000]];
        $result = $this->validator()->validate($data);
        self::assertTrue($result['valid'], json_encode($result['errors']));
        self::assertContains('span_elevation_conflict', array_column($result['warnings'], 'code'));
        $edge = $result['topology'][0]['sections'][0];
        self::assertEqualsWithDelta(2 * hypot(50, 50) * 1.025, $edge['length_m'], 0.001);
        self::assertSame('horizontal_configured', $edge['elevation_status']);
        self::assertSame('horizontal', $edge['length_method']);
        $data['transformers'][0]['sections'][0] += ['measured_length_m' => 120, 'measured_length_reason' => 'Verified measurement', 'length_approved_by' => 1];
        self::assertSame(120.0, $this->validator()->validate($data)['topology'][0]['sections'][0]['length_m']);
    }

    public function test_optional_admin_sag_allowance_is_applied_after_elevation_and_measured_lengths_take_priority(): void
    {
        $data = $this->fixture();
        $data['waypoints'][0]['elevation'] = 0;
        $data['waypoints'][1]['elevation'] = 10;
        $data['configuration']['settings']['engineering']['sag_allowance_percent'] = 2.5;
        $result = $this->validator()->validate($data);
        $edges = $result['topology'][0]['sections'];
        self::assertEqualsWithDelta(hypot(100, 10), $edges[0]['span_length_m'], 0.001);
        self::assertEqualsWithDelta(hypot(100, 10) * 1.025, $edges[0]['length_m'], 0.001);
        self::assertSame('applied', $edges[0]['sag_status']);
        self::assertEqualsWithDelta(102.5, $edges[1]['length_m'], 0.001);
        $data['transformers'][0]['sections'][0] += ['measured_length_m' => 120, 'measured_length_reason' => 'Verified measurement', 'length_approved_by' => 1];
        $edge = $this->validator()->validate($data)['topology'][0]['sections'][0];
        self::assertSame(120.0, $edge['length_m']);
        self::assertSame('measured_override', $edge['sag_status']);
        self::assertSame(0.0, $edge['sag_addition_m']);

        $data['configuration']['settings']['engineering']['sag_allowance_percent'] = -1;
        self::assertContains('invalid_sag_allowance', array_column($this->validator()->validate($data)['errors'], 'code'));
    }

    public function test_missing_sample_waypoints_878_879_link_to_pdf_row(): void
    {
        $data = $this->fixture();
        $data['transformers'][0]['sections'][0]['start_reference'] = '878';
        $data['transformers'][0]['sections'][0]['end_reference'] = '879';
        $errors = array_values(array_filter($this->validator()->validate($data)['errors'], fn ($error) => $error['code'] === 'missing_waypoint'));
        self::assertCount(2, $errors);
        self::assertStringContainsString('878', $errors[0]['message']);
        self::assertStringContainsString('879', $errors[1]['message']);
        self::assertSame(1, $errors[0]['source_page']);
        self::assertSame('1', $errors[0]['source_row']);
    }

    public function test_duplicate_names_conflicting_coordinates_and_ambiguity_block(): void
    {
        $data = $this->fixture();
        $duplicate = $data['waypoints'][0];
        $duplicate['id'] = 4;
        $duplicate['latitude'] = 31.705;
        $data['waypoints'][] = $duplicate;
        $codes = array_column($this->validator()->validate($data)['errors'], 'code');
        self::assertContains('conflicting_coordinates', $codes);
        self::assertContains('ambiguous_waypoint', $codes);
    }

    public function test_scoping_same_name_to_different_sources_resolves_exact_point(): void
    {
        $data = $this->fixture();
        $source = $data['sources'][0];
        $source['id'] = 3;
        $data['sources'][] = $source;
        $point = $data['waypoints'][0];
        $point['id'] = 4;
        $point['source_file_id'] = 3;
        $data['waypoints'][] = $point;
        self::assertTrue($this->validator()->validate($data)['valid']);
        $data['transformers'][0]['sections'][0]['start_source_file_id'] = null;
        self::assertContains('ambiguous_waypoint', array_column($this->validator()->validate($data)['errors'], 'code'));
    }

    public function test_cycle_disconnected_and_duplicate_sections_are_reported(): void
    {
        $data = $this->fixture();
        $extra = $data['transformers'][0]['sections'][0];
        $extra['id'] = 3;
        $extra['start_reference'] = '10';
        $extra['end_reference'] = 'SSS';
        $data['transformers'][0]['sections'][] = $extra;
        self::assertContains('cycle_detected', array_column($this->validator()->validate($data)['errors'], 'code'));
        $data = $this->fixture();
        unset($data['transformers'][0]['sections'][0]);
        $data['transformers'][0]['source_waypoint_id'] = 2;
        self::assertContains('disconnected_network', array_column($this->validator()->validate($data)['errors'], 'code'));
        $data = $this->fixture();
        $duplicate = $data['transformers'][0]['sections'][0];
        $duplicate['id'] = 3;
        $data['transformers'][0]['sections'][] = $duplicate;
        self::assertContains('duplicate_section', array_column($this->validator()->validate($data)['errors'], 'code'));
    }

    public function test_count_is_separate_from_load_and_null_is_not_zero(): void
    {
        $data = $this->fixture();
        $data['transformers'][0]['sections'][0]['consumers'][0]['count'] = 5;
        self::assertContains('unapproved_demand', array_column($this->validator()->validate($data)['errors'], 'code'));
        $data['transformers'][0]['sections'][0]['consumers'][0]['count'] = null;
        self::assertContains('unverified_consumer_count', array_column($this->validator()->validate($data)['errors'], 'code'));
        $data['transformers'][0]['sections'][0]['consumers'] = [];
        self::assertContains('missing_consumer_category', array_column($this->validator()->validate($data)['errors'], 'code'));
    }

    public function test_unverified_rows_missing_units_and_length_override_block(): void
    {
        $data = $this->fixture();
        $data['transformers'][0]['sections'][0]['original_entry'] = [];
        $data['transformers'][0]['sections'][0]['pole_height_unit'] = null;
        $data['transformers'][0]['sections'][0]['measured_length_m'] = 123;
        $codes = array_column($this->validator()->validate($data)['errors'], 'code');
        self::assertContains('unverified_survey_row', $codes);
        self::assertContains('missing_pole_units', $codes);
        self::assertContains('unapproved_measured_length', $codes);
    }

    public function test_correction_preserves_original_coordinates_and_needs_approval(): void
    {
        $data = $this->fixture();
        $data['waypoints'][1]['correction'] = ['latitude' => 31.7, 'longitude' => 73.502, 'reason' => 'Verified return survey'];
        self::assertContains('unapproved_coordinate_correction', array_column($this->validator()->validate($data)['errors'], 'code'));
        $data['waypoints'][1]['correction_approved_by'] = 1;
        $data['waypoints'][1]['correction_approved_at'] = '2026-10-09T00:00:00Z';
        $result = $this->validator()->validate($data);
        self::assertTrue($result['valid'], json_encode($result['errors']));
        self::assertEqualsWithDelta(200, $result['topology'][0]['sections'][0]['length_m'], 0.001);
        self::assertSame(73.501, $data['waypoints'][1]['longitude']);
    }

    public function test_snapshot_hash_is_independent_of_associative_key_order(): void
    {
        $snapshots = new SnapshotService;
        self::assertSame($snapshots->hash(['z' => 2, 'a' => ['y' => 3, 'x' => 4]]), $snapshots->hash(['a' => ['x' => 4, 'y' => 3], 'z' => 2]));
        self::assertNotSame($snapshots->hash(['sources' => [['sha256' => str_repeat('a', 64)]]]), $snapshots->hash(['sources' => [['sha256' => str_repeat('b', 64)]]]));
    }

    public function test_approved_phase_demand_allocation_is_checked_separately_from_counts(): void
    {
        $data = $this->fixture();
        $consumer = &$data['transformers'][0]['sections'][0]['consumers'][0];
        $consumer['count'] = 5;
        $consumer['demand'] = ['method' => 'measured', 'evidence' => 'Meter report', 'approved_by' => 1, 'phase_values' => ['R' => ['customers' => 5, 'kw' => 3, 'kvar' => 4, 'kva' => 5]]];
        self::assertTrue($this->validator()->validate($data)['valid']);
        $consumer['demand']['phase_values']['R']['customers'] = 4;
        self::assertContains('customer_allocation_mismatch', array_column($this->validator()->validate($data)['errors'], 'code'));
        $consumer['demand']['phase_values']['R']['customers'] = 5;
        $consumer['demand']['phase_values']['R']['kva'] = 10;
        self::assertContains('inconsistent_demand', array_column($this->validator()->validate($data)['errors'], 'code'));
    }

    public function test_fractional_model_allocations_preserve_integer_survey_counts_and_still_detect_mismatches(): void
    {
        $data = $this->fixture();
        $section = &$data['transformers'][0]['sections'][0];
        $section['phases'] = ['R', 'Y', 'B', 'N'];
        $section['conductors'] = ['R' => 'DOG', 'Y' => 'DOG', 'B' => 'DOG', 'N' => 'DOG'];
        $consumer = &$section['consumers'][0];
        $consumer['count'] = 10;
        $consumer['demand'] = ['method' => 'Approved equal allocation', 'evidence' => 'Paired reference allocation; user 2 kVA rate',
            'approved_by' => 1, 'quantity' => 'kva',
            'phase_values' => array_fill_keys(['R', 'Y', 'B'], ['customers' => 10 / 3, 'kva' => 20 / 3, 'kw' => null, 'kvar' => null])];
        self::assertTrue($this->validator()->validate($data)['valid']);
        $consumer['demand']['phase_values']['R']['customers'] += 0.5;
        self::assertContains('customer_allocation_mismatch', array_column($this->validator()->validate($data)['errors'], 'code'));
        $consumer['count'] = 10.5;
        self::assertContains('unverified_consumer_count', array_column($this->validator()->validate($data)['errors'], 'code'));
    }

    public function test_headers_and_continuation_pages_require_verified_source_associations(): void
    {
        $data = $this->fixture();
        $data['transformers'][0]['header']['mounting'] = null;
        $data['transformers'][0]['header']['survey_date'] = '2026-02-31';
        $data['transformers'][0]['header']['pages'] = [];
        $codes = array_column($this->validator()->validate($data)['errors'], 'code');
        self::assertContains('incomplete_transformer_header', $codes);
        self::assertContains('invalid_header_survey_date', $codes);
        self::assertContains('missing_header_provenance', $codes);
        self::assertContains('unassociated_section_page', $codes);
        $data = $this->fixture();
        $data['transformers'][0]['sections'][0]['source_page'] = 2;
        self::assertContains('unassociated_section_page', array_column($this->validator()->validate($data)['errors'], 'code'));
        $data['transformers'][0]['header']['pages'][] = ['source_pdf_id' => 2, 'page' => 2, 'role' => 'continuation', 'confirmed' => true];
        self::assertTrue($this->validator()->validate($data)['valid']);
        $data['transformers'][0]['header']['pages'][] = ['source_pdf_id' => 2, 'page' => 1, 'role' => 'pv', 'confirmed' => true];
        self::assertTrue($this->validator()->validate($data)['valid']);
    }

    public function test_malformed_engineering_library_metadata_has_readable_errors(): void
    {
        $data = $this->fixture();
        $data['template']['metadata']['equipment_references']['conductors'] = 'DOG';
        $data['template']['metadata']['equipment_references']['configurations'] = true;
        $data['configuration']['settings']['mapping']['networks']['T1'] = 'unreviewed';
        $codes = array_column($this->validator()->validate($data)['errors'], 'code');
        self::assertContains('missing_equipment_library', $codes);
        self::assertContains('unknown_conductor', $codes);
        self::assertContains('missing_source_mapping', $codes);
    }

    public function test_missing_template_library_and_unverified_pv_provenance_block(): void
    {
        $data = $this->fixture();
        $data['template']['metadata']['equipment_references']['transformers'] = [];
        $data['transformers'][0]['pv_records'] = [['reference' => '000123', 'installed_capacity_kw' => 5, 'original_entry' => []]];
        $codes = array_column($this->validator()->validate($data)['errors'], 'code');
        self::assertContains('missing_equipment_library', $codes);
        self::assertContains('unverified_pv_record', $codes);
        self::assertContains('missing_pv_provenance', $codes);
        self::assertContains('pv_model_unmapped', $codes);
        $data = $this->fixture();
        $data['transformers'][0]['pv_records'] = [['reference' => '000123', 'installed_capacity_kw' => 5, 'original_entry' => ['manually_verified' => true, 'source_pdf_id' => 2, 'source_page' => 1, 'source_row' => 'PV1']]];
        $data['configuration']['settings']['mapping']['pv_exclusion'] = ['reason' => 'Engineer-authorized base case without PV', 'reviewed_by' => 1, 'reviewed_at' => '2026-10-09T00:00:00Z'];
        self::assertTrue($this->validator()->validate($data)['valid']);
        $data['configuration']['settings']['mapping']['pv_exclusion']['reviewed_by'] = 2;
        self::assertContains('pv_model_unmapped', array_column($this->validator()->validate($data)['errors'], 'code'));
    }

    public function test_gpx_timestamp_sql_values_remain_utc_with_karachi_default(): void
    {
        $previous = date_default_timezone_get();
        try {
            date_default_timezone_set('Asia/Karachi');
            $point = new Waypoint;
            $point->setRawAttributes(['recorded_at' => '2026-10-09 06:30:00']);
            self::assertSame('2026-10-09T06:30:00+00:00', $point->recorded_at->toIso8601String());
            self::assertSame('2026-10-09T06:30:00+00:00', $point->toArray()['recorded_at']);
            self::assertSame('11:30', $point->recorded_at->setTimezone('Asia/Karachi')->format('H:i'));
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function test_simple_mode_allows_missing_engineering_but_keeps_verified_network(): void
    {
        $data = $this->fixture();
        $data['configuration'] = ['settings' => ['simple_mdb_generation' => true]];
        $data['template'] = [];
        $data['transformers'][0]['capacity_kva'] = null;
        unset($data['transformers'][0]['header']['make'], $data['transformers'][0]['header']['mounting']);
        foreach ($data['transformers'][0]['sections'] as &$section) {
            $section['phases'] = $section['conductors'] = [];
            foreach (['equipment_type', 'equipment_ref', 'pole_class', 'pole_height', 'pole_height_unit'] as $key) {
                $section[$key] = null;
            }
            $section['consumers'][0]['count'] = 3;
        }
        unset($section);
        $result = $this->validator()->validate($data);
        self::assertTrue($result['valid'], json_encode($result['errors']));
        self::assertNotEmpty($result['warnings']);
        self::assertCount(2, $result['topology'][0]['sections']);
        self::assertNull($result['topology'][0]['nodes'][0]['projected']);
        $data['configuration']['settings']['simple_mdb_generation'] = false;
        self::assertFalse($this->validator()->validate($data)['valid']);
    }

    public function test_simple_mode_rejects_disconnection_cycles_missing_ids_and_invalid_values(): void
    {
        foreach (['disconnected_network', 'cycle_detected', 'missing_transformer_code', 'invalid_waypoint_selection', 'unverified_consumer_count', 'invalid_phases'] as $problem) {
            $data = $this->fixture();
            $data['configuration']['settings']['simple_mdb_generation'] = true;
            match ($problem) {
                'disconnected_network' => $data['transformers'][0]['source_waypoint_id'] = 4,
                'cycle_detected' => $data['transformers'][0]['sections'][] = array_replace($data['transformers'][0]['sections'][0], ['id' => 3, 'start_reference' => '10', 'end_reference' => 'SSS']),
                'missing_transformer_code' => $data['transformers'][0]['code'] = '',
                'invalid_waypoint_selection' => $data['transformers'][0]['sections'][0]['start_waypoint_id'] = 999,
                'unverified_consumer_count' => $data['transformers'][0]['sections'][0]['consumers'][0]['count'] = -1,
                'invalid_phases' => $data['transformers'][0]['sections'][0]['phases'] = ['invalid'],
            };
            if ($problem === 'disconnected_network') {
                $data['waypoints'][] = array_replace($data['waypoints'][0], ['id' => 4, 'name' => '004']);
            }
            $result = $this->validator()->validate($data);
            self::assertFalse($result['valid'], $problem);
            self::assertContains($problem, array_column($result['errors'], 'code'));
        }
    }
}
