<?php

namespace Tests\Unit;

use App\Models\Mdb\Revision;
use App\Models\Mdb\Template;
use App\Services\Mdb\ExportPayloadBuilder;
use App\Services\Mdb\SurveyNodeMode;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MdbServiceCableExportTest extends TestCase
{
    private function snapshot(): array
    {
        $s = MdbInstSectionGenerationTest::snapshot();
        $s['waypoints'][] = ['id' => 3, 'batch_id' => 1, 'source_file_id' => 1, 'name' => '026', 'latitude' => 34.164, 'longitude' => 73.258, 'elevation' => 10];
        $s['transformers'][0]['entry_rows'][1]['consumers'] = ['rs' => 3];

        return $s;
    }

    private function cable(array $changes = []): array
    {
        return array_replace(['id' => 1, 'entry_row_id' => 2, 'category' => 'rs', 'consumer_number' => 1, 'group_number' => '02',
            'row_date' => '2026-10-08', 'waypoint_reference' => '026', 'composite_identifier' => '02081026026',
            'gpx_source_id' => 1, 'meter_waypoint_id' => 3, 'source_pdf_id' => 2, 'source_page' => 1,
            'phase' => null, 'measured_length_m' => null, 'length_evidence' => null], $changes);
    }

    private function build(array $snapshot, ?string $mode = null, array $meterInputs = []): array
    {
        return app(ExportPayloadBuilder::class)->build(new Revision(['batch_id' => 1, 'number' => 1, 'sha256' => str_repeat('a', 64), 'snapshot' => $snapshot]),
            new Template($snapshot['template'] + ['active' => true]), 1, str_repeat('b', 64), $mode, $meterInputs);
    }

    public function test_pole_only_export_matches_the_approved_root_chain_and_keeps_counts_on_pole_sections(): void
    {
        $tables = $this->build($this->snapshot(), SurveyNodeMode::POLES)['tables'];
        $nodes = array_column($tables['Node'], null, 'NodeId');
        $this->assertCount(5, $nodes);
        $feeder = $nodes['Synthetic feeder'];
        $this->assertSame($feeder['X'] + 1.0, $nodes['11131222104.1']['X']);
        $this->assertSame($feeder['X'] + 2.0, $nodes['11131222104.2']['X']);
        $this->assertSame($feeder['Y'], $nodes['11131222104.1']['Y']);
        $this->assertSame($feeder['Y'], $nodes['11131222104.2']['Y']);
        $sections = array_column($tables['InstSection'], 'FromNodeId', 'ToNodeId');
        $this->assertSame('Synthetic feeder', $sections['11131222104.1']);
        $this->assertSame('11131222104.1', $sections['11131222104.2']);
        $this->assertSame('11131222104.2', $sections['1081026001']);
        $sectionsByEnd = array_column($tables['InstSection'], null, 'ToNodeId');
        $this->assertSame(1.0, $sectionsByEnd['11131222104.1']['SectionLength_MUL']);
        $this->assertSame(1.0, $sectionsByEnd['11131222104.2']['SectionLength_MUL']);
        $this->assertSame('Secondary Distribution', $sectionsByEnd['1081026001']['Description']);
        $this->assertPrimaryTransformerOnFeederSide($tables);
        $this->assertAnnualBaseYearMatchesLoads($tables);
        $this->assertArrayNotHasKey('81026001', $nodes);
        $this->assertArrayHasKey('1081026002', $nodes);
        $loads = array_column($tables['Loads'], null, 'SectionId');
        $firstPole = $loads['00040701081026001'];
        $this->assertEquals(3, $firstPole['Phase1Customers'] + $firstPole['Phase2Customers'] + $firstPole['Phase3Customers']);
    }

    public function test_first_pole_span_uses_approved_measurement_or_a_reviewed_fallback(): void
    {
        $snapshot = $this->snapshot();
        $fallback = $this->build($snapshot, SurveyNodeMode::POLES);
        $this->assertSame('workbook_static', $fallback['provenance'][0]['length_source']);
        $this->assertStringContainsString('positive surveyed or approved measured length is unavailable', implode(' ', $fallback['engineering_omissions']));

        $snapshot['transformers'][0]['sections'][0] = array_replace($snapshot['transformers'][0]['sections'][0], [
            'measured_length_m' => 7.25, 'measured_length_reason' => 'Measured pole span', 'length_approved_by' => 1,
        ]);
        $payload = $this->build($snapshot, SurveyNodeMode::POLES);
        $section = collect($payload['tables']['InstSection'])->sole('ToNodeId', '1081026001');
        $this->assertSame(7.25, $section['SectionLength_MUL']);
        $this->assertSame('approved_measured', $payload['provenance'][0]['length_source']);
    }

    public function test_pole_loads_hold_recorded_phase_counts_or_share_an_unallocated_total_equally(): void
    {
        $snapshot = $this->snapshot();
        $transformer = &$snapshot['transformers'][0];
        $transformer['entry_rows'][1]['consumers']['rs'] = 4;
        $transformer['sections'][0]['consumers'] = [[
            'category' => 'rs', 'count' => 4,
            'demand' => ['quantity' => 'kva', 'allocation_basis' => 'equal',
                'phase_values' => array_fill_keys(['R', 'Y', 'B'], ['customers' => 4 / 3, 'kva' => 4.0, 'kw' => 2.0, 'kvar' => 1.5])],
        ]];
        foreach ([null, ['R' => 1, 'Y' => 3, 'B' => 0]] as $recorded) {
            $transformer['entry_rows'][1]['consumer_phases'] = $recorded === null ? [] : ['rs' => $recorded];
            $tables = $this->build($snapshot, SurveyNodeMode::POLES)['tables'];
            $row = collect($tables['Loads'])->sole('SectionId', '00040701081026001');
            $this->assertEquals($recorded === null ? [4 / 3, 4 / 3, 4 / 3] : [1, 3, 0],
                [$row['Phase1Customers'], $row['Phase2Customers'], $row['Phase3Customers']]);
            $this->assertEquals($recorded === null ? [4, 4, 4] : [3, 9, 0],
                [$row['Phase1Kva'], $row['Phase2Kva'], $row['Phase3Kva']]);
            $annual = collect($tables['InstMymLoads'])->where('SectionId', $row['SectionId']);
            $yearZero = $annual->sole('YearNumber', 0);
            $yearOne = $annual->sole('YearNumber', 1);
            $this->assertSame(2.0, $yearZero['Phase1Kw']);
            $this->assertSame(1.5, $yearZero['Phase1Kvar']);
            $this->assertSame(0.0, $yearOne['Phase1Kw']);
            $this->assertSame(0.0, $yearOne['Phase1Kvar']);
            $this->assertSame($row['Phase1Customers'], $yearOne['Phase1Customers']);
            $this->assertSame($row['Phase1Kva'], $yearOne['Phase1Kva']);
        }
    }

    public function test_customer_waypoint_export_uses_one_suffix_per_customer_and_preserves_gpx_coordinates(): void
    {
        $s = $this->snapshot();
        $t = &$s['transformers'][0];
        $t['service_cables_enabled'] = true;
        $s['waypoints'][] = array_replace($s['waypoints'][2], ['id' => 4, 'name' => '027', 'longitude' => 73.259]);
        $t['service_cables'] = [
            $this->cable(['id' => 2, 'waypoint_reference' => '027', 'composite_identifier' => '02081026027',
                'meter_waypoint_id' => 4, 'phase' => 'R']),
            $this->cable(['category' => 'rl', 'phase' => 'RYB']),
        ];
        $t['sections'][0]['consumers'] = [
            ['category' => 'rl', 'count' => 1, 'demand' => ['quantity' => 'kva', 'allocation_basis' => 'equal',
                'phase_values' => array_fill_keys(['R', 'Y', 'B'], ['customers' => 1 / 3, 'kva' => 5 / 3])]],
            ['category' => 'rs', 'count' => 1],
        ];
        $t['entry_rows'][1]['consumers'] = ['rl' => 1, 'rs' => 1];
        $t['sections'][1]['consumers'] = [];

        $tables = $this->build($s, SurveyNodeMode::CUSTOMERS)['tables'];
        $this->assertPrimaryTransformerOnFeederSide($tables);
        $this->assertAnnualBaseYearMatchesLoads($tables);
        $nodes = array_column($tables['Node'], null, 'NodeId');
        $this->assertCount(7, $nodes);
        foreach (['1081026001.1' => '02081026026', '1081026001.2' => '02081026027'] as $nodeId => $waypointId) {
            $index = $nodeId === '1081026001.1' ? 2 : 3;
            $point = app(\App\Services\Mdb\ServiceCableService::class)->previewCoordinates($s['waypoints'][$index]);
            $meter = $nodes[$nodeId];
            $this->assertSame($point['x'], $meter['X']);
            $this->assertSame($point['y'], $meter['Y']);
            $this->assertSame($waypointId, $meter['Description']);
            $this->assertArrayNotHasKey($waypointId, $nodes);
            $this->assertSame('1081026001', collect($tables['InstSection'])->sole('ToNodeId', $nodeId)['FromNodeId']);
        }
        $section = collect($tables['InstSection'])->sole('ToNodeId', '1081026001.1');
        $this->assertSame('1081026001', $section['FromNodeId']);
        $this->assertSame('RYBN', $section['SectionPhases']);
        $this->assertSame('Service Cable', $section['Description']);
        $loads = array_column($tables['Loads'], null, 'SectionId');
        $meterLoad = $loads[$section['SectionId']];
        $this->assertEquals(1, $meterLoad['Phase1Customers'] + $meterLoad['Phase2Customers'] + $meterLoad['Phase3Customers']);
        foreach (['Phase1Kva', 'Phase2Kva', 'Phase3Kva'] as $field) {
            $this->assertEqualsWithDelta(5 / 3, $meterLoad[$field], 1e-9);
        }
        $yearZero = collect($tables['InstMymLoads'])->where('SectionId', $section['SectionId'])->sole('YearNumber', 0);
        $this->assertEquals(1, $yearZero['Phase1Customers'] + $yearZero['Phase2Customers'] + $yearZero['Phase3Customers']);
        $this->assertEquals(0, $loads['00040701081026001']['Phase1Customers']);
    }

    public function test_missing_customer_phases_rotate_without_using_slots_of_recorded_phases(): void
    {
        $snapshot = $this->snapshot();
        $t = &$snapshot['transformers'][0];
        $t['service_cables_enabled'] = true;
        $t['entry_rows'][1]['consumers'] = ['rs' => 4];
        $t['sections'][0]['consumers'] = [['category' => 'rs', 'count' => 4]];
        $t['sections'][1]['consumers'] = [];
        foreach (range(1, 4) as $number) {
            $waypoint = (string) (25 + $number);
            if ($number !== 1) {
                $snapshot['waypoints'][] = array_replace($snapshot['waypoints'][2], ['id' => $number + 2, 'name' => '0'.$waypoint]);
            }
            $t['service_cables'][] = $this->cable([
                'id' => $number, 'consumer_number' => $number, 'waypoint_reference' => '0'.$waypoint,
                'composite_identifier' => '020810260'.$waypoint, 'meter_waypoint_id' => $number + 2,
                'phase' => $number === 2 ? 'Y' : null,
            ]);
        }
        $tables = $this->build($snapshot, SurveyNodeMode::CUSTOMERS)['tables'];
        $sections = array_column($tables['InstSection'], 'SectionPhases', 'ToNodeId');
        $this->assertSame(['RN', 'YN', 'YN', 'BN'], array_map(fn ($n) => $sections['1081026001.'.$n], range(1, 4)));
    }

    public function test_supply_exceptions_export_actual_phases_without_losing_customers_or_demand(): void
    {
        foreach (['R', 'RY', 'RB', 'YB', 'Y', 'B'] as $phase) {
            foreach (['RYB', $phase] as $supply) {
                $snapshot = $this->snapshot();
                $t = &$snapshot['transformers'][0];
                $t['service_cables_enabled'] = true;
                $t['service_cables'] = [$this->cable(['category' => 'rl', 'phase' => $phase, 'phase_exception' => true,
                    'phase_exception_reason' => 'Observed partial supply; equal allocation confirmed.'])];
                $t['entry_rows'][1]['consumers'] = ['rl' => 1];
                $t['sections'][0]['consumers'] = [['category' => 'rl', 'count' => 1,
                    'demand' => ['quantity' => 'kva', 'allocation_basis' => 'equal',
                        'phase_values' => array_combine(['R', 'Y', 'B'], array_map(fn ($p) => [
                            'customers' => str_contains($supply, $p) ? 1 / strlen($supply) : 0,
                            'kva' => str_contains($supply, $p) ? 5 / strlen($supply) : 0,
                            'kw' => str_contains($supply, $p) ? 3 / strlen($supply) : 0,
                            'kvar' => str_contains($supply, $p) ? 1.5 / strlen($supply) : 0,
                        ], ['R', 'Y', 'B']))]]];
                $t['sections'][1]['consumers'] = [];
                foreach ($t['sections'] as &$surveySection) {
                    $surveySection['phases'] = str_split($supply.'N');
                    $surveySection['conductors'] = array_combine(['R', 'Y', 'B', 'N'], array_map(fn ($p) => str_contains($supply.'N', $p) ? 'ANT' : '', ['R', 'Y', 'B', 'N']));
                }
                unset($surveySection);
                foreach ($t['entry_rows'] as &$entry) {
                    if ($entry['designation'] === 'S') $entry['conductors'] = $t['sections'][0]['conductors'];
                }
                unset($entry);
                foreach ([SurveyNodeMode::CUSTOMERS, SurveyNodeMode::POLES] as $mode) {
                    $payload = $this->build($snapshot, $mode);
                    $tables = $payload['tables'];
                    $id = '00040701081026001';
                    if ($mode === SurveyNodeMode::CUSTOMERS) {
                        $section = collect($tables['InstSection'])->sole('ToNodeId', '1081026001.1');
                        $this->assertSame($phase.'N', $section['SectionPhases']);
                        $id = $section['SectionId'];
                        foreach (['R' => 'PhaseConductorId', 'Y' => 'PhaseConductor2Id', 'B' => 'PhaseConductor3Id'] as $p => $field) {
                            $this->assertSame(str_contains($phase, $p), !empty($section[$field]));
                        }
                    }
                    $load = collect($tables['Loads'])->sole('SectionId', $id);
                    foreach (['R', 'Y', 'B'] as $index => $p) {
                        $share = str_contains($phase, $p) ? 1 / strlen($phase) : 0;
                        foreach (['Customers' => 1, 'Kva' => 5, 'Kw' => 3, 'Kvar' => 1.5] as $quantity => $total) {
                            $this->assertEqualsWithDelta($share * $total, $load['Phase'.($index + 1).$quantity], 1e-7, $mode.' '.$phase.' '.$quantity);
                        }
                    }
                    $this->assertSame('rl', $payload['service_cable_phase_exceptions'][0]['category']);
                    $this->assertAnnualBaseYearMatchesLoads($tables);
                }
                unset($t);
            }
        }
    }

    public function test_export_rejects_supply_exception_without_a_reason(): void
    {
        $s = $this->snapshot();
        $t = &$s['transformers'][0];
        $t['service_cables_enabled'] = true;
        $t['entry_rows'][1]['consumers'] = ['rl' => 1];
        $t['sections'][0]['consumers'] = [['category' => 'rl', 'count' => 1]];
        $t['sections'][1]['consumers'] = [];
        $t['service_cables'] = [$this->cable(['category' => 'rl', 'phase' => 'R', 'phase_exception' => true])];
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('reason');
        $this->build($s, SurveyNodeMode::CUSTOMERS);
    }

    private function assertPrimaryTransformerOnFeederSide(array $tables): void
    {
        $sections = array_column($tables['InstSection'], null, 'ToNodeId');
        $feederSide = $sections['11131222104.1']['SectionId'];
        $this->assertSame($feederSide, $tables['InstPrimaryTransformers'][0]['SectionId']);
        $secondary = $sections['11131222104.2']['SectionId'];
        $this->assertSame('00040711131222104.1', $feederSide);
        $this->assertSame('00040711131222104.2', $secondary);
        $meterPoints = array_column($tables['InstMeterPoints'], null, 'SectionId');
        $this->assertSame([$feederSide, $secondary], array_keys($meterPoints));
        $positions = collect($tables['InstMymSwDevPos'])->groupBy('SectionId');
        $this->assertSame([$feederSide, $secondary], $positions->keys()->all());
        foreach ($positions as $rows) {
            $this->assertSame(range(0, 10), $rows->pluck('YearNumber')->all());
            $this->assertSame(['M'], $rows->pluck('DeviceCode')->unique()->values()->all());
            $this->assertSame([0], $rows->pluck('IsOpen')->unique()->values()->all());
        }
        $this->assertSame('W', $meterPoints[$feederSide]['Type']);
        $this->assertSame(0, $meterPoints[$feederSide]['Enabled']);
        foreach ([1, 2, 3] as $phase) {
            $this->assertSame(0, $meterPoints[$feederSide]['Phase'.$phase.'Value']);
            $this->assertSame(100, $meterPoints[$feederSide]['Phase'.$phase.'Value2']);
        }
        $this->assertSame(1, $meterPoints[$feederSide]['NearFromNode']);
        $this->assertSame('Synthetic feeder', $meterPoints[$feederSide]['Description']);
        $this->assertSame('I', $meterPoints[$secondary]['Type']);
        $this->assertSame(1, $meterPoints[$secondary]['Enabled']);
        $this->assertSame(0, $meterPoints[$secondary]['NearFromNode']);
        $this->assertNull($meterPoints[$secondary]['Phase1Value']);
        $annual = collect($tables['InstMymMeter'])->groupBy('SectionId');
        $this->assertSame([0], $annual[$feederSide]->pluck('YearNumber')->all());
        $this->assertSame([0, 1], $annual[$secondary]->pluck('YearNumber')->all());
        $this->assertNull($annual[$secondary]->first()['Phase1Value']);
        $demand = collect($tables['InstMeterDmd'])->countBy('SectionId');
        $this->assertSame([$feederSide => 48, $secondary => 48], $demand->all());
    }

    public function test_secondary_meter_records_receive_the_selected_currents_and_power_factors(): void
    {
        $id = '00040711131222104.2';
        $measured = ['method' => 'measured', 'Phase1Value' => 9, 'Phase2Value' => 6, 'Phase3Value' => 3,
            'Phase1Value2' => 90, 'Phase2Value2' => 85, 'Phase3Value2' => 80];
        $snapshot = $this->snapshot();
        foreach ($snapshot['transformers'][0]['sections'] as &$section) {
            foreach ($section['consumers'] as &$consumer) {
                $consumer['demand']['phase_values'] = array_fill_keys(['R', 'Y', 'B'], ['kva' => (float) $consumer['count']]);
            }
            unset($consumer);
        }
        unset($section);
        foreach ([$measured, ['method' => 'calculated']] as $input) {
            $tables = $this->build($snapshot, SurveyNodeMode::POLES, [$id => $input])['tables'];
            $meter = collect($tables['InstMeterPoints'])->sole('SectionId', $id);
            $annual = collect($tables['InstMymMeter'])->where('SectionId', $id);
            $base = collect($tables['InstMymLoads'])->where('YearNumber', 0);
            $this->assertSame([0, 1], $annual->pluck('YearNumber')->all());
            foreach ([1, 2, 3] as $i) {
                $amps = 'Phase'.$i.'Value';
                $pf = $amps.'2';
                $this->assertEquals($input[$amps] ?? round($base->sum('Phase'.$i.'Kva') * 1.44, 2), $meter[$amps]);
                $this->assertEquals($input[$pf] ?? 80, $meter[$pf]);
                foreach ($annual as $row) {
                    $this->assertSame($meter[$amps], $row[$amps]);
                    $this->assertSame($meter[$pf], $row[$pf]);
                }
            }
        }
    }

    private function assertAnnualBaseYearMatchesLoads(array $tables): void
    {
        $annual = collect($tables['InstMymLoads']);
        $this->assertCount(count($tables['Loads']), $annual->where('YearNumber', 0));
        $sections = array_column($tables['InstSection'], null, 'ToNodeId');
        $secondaryLink = $sections['11131222104.2']['SectionId'];
        foreach ($tables['Loads'] as $load) {
            $rows = $annual->where('SectionId', $load['SectionId']);
            $this->assertSame($load['SectionId'] === $secondaryLink ? [0] : [0, 1], $rows->pluck('YearNumber')->all());
            $base = $rows->sole('YearNumber', 0);
            unset($base['YearNumber']);
            $this->assertEquals($base, array_intersect_key($load, $base));
        }
    }

    public function test_customer_waypoint_export_flags_unlinked_customers(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('link a surveyed customer waypoint');
        $this->build($this->snapshot(), SurveyNodeMode::CUSTOMERS);
    }

    public function test_entry_preview_coordinates_use_the_export_distance_projection(): void
    {
        $service = app(\App\Services\Mdb\ServiceCableService::class);
        $pole = ['latitude' => 34.163863, 'longitude' => 73.257402];
        $meter = ['latitude' => 34.164, 'longitude' => 73.258];
        $a = $service->previewCoordinates($pole);
        $b = $service->previewCoordinates($meter);
        $this->assertEqualsWithDelta($service->length([], $pole, $meter), hypot($a['x'] - $b['x'], $a['y'] - $b['y']), 0.000001);
        $this->assertNull($service->previewCoordinates(['latitude' => null, 'longitude' => null]));
        $this->assertNull($service->previewCoordinates($pole + ['correction' => $meter]));
    }

    public function test_disabled_and_empty_feature_keeps_the_entire_existing_export_identical(): void
    {
        $s = $this->snapshot();
        $before = $this->build($s);
        $s['transformers'][0]['service_cables_enabled'] = false;
        $s['transformers'][0]['service_cables'] = [];
        $this->assertSame($before, $this->build($s));
        $s['transformers'][0]['service_cables_enabled'] = true;
        $this->assertSame($before, $this->build($s));
    }

    public function test_recorded_service_cables_do_not_change_or_block_the_pole_model(): void
    {
        $snapshot = $this->snapshot();
        $baseline = $this->build($snapshot);
        $cable = $this->cable(['conductor_code' => 'PVC 7/0.052', 'measured_length_m' => 24.5]);
        $transformer = &$snapshot['transformers'][0];
        $transformer['service_cables_enabled'] = true;
        $transformer['service_cables'] = [$cable];
        $transformer['sections'][0]['service_cables'] = [$cable];

        $result = $this->build($snapshot);

        $this->assertSame($baseline, $result);
        $this->assertSame([$cable], $snapshot['transformers'][0]['service_cables']);
    }
}
