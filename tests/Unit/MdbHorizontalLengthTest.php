<?php

namespace Tests\Unit;

use App\Models\Mdb\Revision;
use App\Models\Mdb\Template;
use App\Services\Mdb\EntryService;
use App\Services\Mdb\ExportPayloadBuilder;
use App\Services\Mdb\ProjectionService;
use App\Services\Mdb\SpanElevationReview;
use App\Services\Mdb\SpanLengthMethod;
use App\Services\Mdb\SurveyNodeMode;
use Tests\TestCase;

class MdbHorizontalLengthTest extends TestCase
{
    public function test_horizontal_geometry_keeps_every_vertex_and_ignores_only_elevation(): void
    {
        $points = [['elevation' => 20000], ['elevation' => 13715.876953], ['elevation' => null]];
        $before = $points;
        $xy = [['x' => 0, 'y' => 0], ['x' => 3, 'y' => 0], ['x' => 3, 'y' => 4]];
        $length = ProjectionService::lengthFromProjected($points, $xy, SpanLengthMethod::HORIZONTAL);
        $this->assertSame(7.0, $length['length_m']);
        $this->assertSame('horizontal_configured', $length['elevation_status']);
        $this->assertSame($before, $points);
        $this->assertSame(SpanLengthMethod::ELEVATION, SpanLengthMethod::fromConfiguration([]), 'Old snapshots retain their policy.');
    }

    public function test_reported_gpx_spans_match_horizontal_distances_with_nonblocking_source_notes(): void
    {
        $points = [
            ['latitude' => 34.327792, 'longitude' => 73.196024, 'elevation' => 20000],
            ['latitude' => 34.327310, 'longitude' => 73.195850, 'elevation' => 13715.876953],
            ['latitude' => 34.327248, 'longitude' => 73.195891, 'elevation' => 11765.481445],
        ];
        $service = new SpanElevationReview;
        foreach ([[0, 1, 55.93], [1, 2, 7.86]] as [$a, $b, $expected]) {
            $review = $service->inspect([$points[$a], $points[$b]], SpanLengthMethod::HORIZONTAL);
            $this->assertEqualsWithDelta($expected, $review['calculated_m'], 0.01);
            $this->assertFalse($review['blocking']);
            $this->assertNotEmpty($review['messages']);
            $this->assertGreaterThan(1000, $service->inspect([$points[$a], $points[$b]])['calculated_m']);
        }
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/r754-elevation-conflict.json')), true);
        $fixture['waypoints'][0]['elevation'] = 20000;
        $data = ['transformers' => [$fixture['transformer']], 'waypoints' => $fixture['waypoints'], 'sources' => []];
        $before = $data;
        $this->assertContains('span_elevation_conflict', array_column(app(EntryService::class)->issues($data), 'code'));
        $data['configuration']['settings']['engineering']['length_method'] = SpanLengthMethod::HORIZONTAL;
        $this->assertNotContains('span_elevation_conflict', array_column(app(EntryService::class)->issues($data), 'code'));
        $this->assertSame($before['waypoints'], $data['waypoints']);
    }

    private function snapshot(): array
    {
        $snapshot = MdbInstSectionGenerationTest::snapshot();
        $snapshot['configuration']['settings']['engineering']['length_method'] = SpanLengthMethod::HORIZONTAL;
        $snapshot['configuration']['settings']['engineering']['sag_allowance_percent'] = 2.5;
        $snapshot['waypoints'][0]['elevation'] = 20000;
        $snapshot['waypoints'][1]['elevation'] = 13715.876953;
        $start = $snapshot['waypoints'][0];
        $snapshot['transformers'][0]['header']['registered_transformer_id'] = 42;
        $snapshot['transformers'][0]['header']['starting_pole_coordinates'] = ['version' => 1, 'source' => 'registered_transformer',
            'registered_transformer_id' => 42, 'latitude' => $start['latitude'] + 0.00004, 'longitude' => $start['longitude'], 'elevation' => 0];
        $snapshot['transformers'][0]['sections'][1]['geometry'] = [[
            'latitude' => $start['latitude'], 'longitude' => $start['longitude'] + 0.0001, 'elevation' => 40000,
        ]];

        return $snapshot;
    }

    private function build(array $snapshot, ?string $mode = SurveyNodeMode::POLES): array
    {
        return app(ExportPayloadBuilder::class)->build(
            new Revision(['batch_id' => 1, 'number' => 1, 'sha256' => str_repeat('a', 64), 'snapshot' => $snapshot]),
            new Template($snapshot['template'] + ['active' => true]), 1, str_repeat('b', 64), $mode);
    }

    public function test_export_preserves_raw_elevations_route_vertices_and_sag_and_accepts_later_spans(): void
    {
        $snapshot = $this->snapshot();
        $before = $snapshot;
        foreach ([SurveyNodeMode::POLES, null] as $mode) {
            $payload = $this->build($snapshot, $mode);
            $this->assertSame('horizontal', $payload['settings']['length_method']);
            $rows = array_column($payload['tables']['InstSection'], null, 'SectionId');
            foreach ($payload['provenance'] as $span) {
                $this->assertSame('horizontal', $span['length_method']);
                $this->assertSame('horizontal_configured', $span['elevation_status']);
                $this->assertEqualsWithDelta($span['span_length_m'] * 1.025, $rows[$span['section_id']]['SectionLength_MUL'], 1e-8);
            }
            $route = [$snapshot['waypoints'][0], ...$snapshot['transformers'][0]['sections'][1]['geometry'], $snapshot['waypoints'][1]];
            $expected = app(ProjectionService::class)->length($route, 32643, SpanLengthMethod::HORIZONTAL);
            $this->assertEqualsWithDelta($expected, $payload['provenance'][1]['span_length_m'], 1e-8);
            $this->assertGreaterThan(app(ProjectionService::class)->length($snapshot['waypoints'], 32643, SpanLengthMethod::HORIZONTAL), $expected);
        }
        $this->assertSame($before, $snapshot);
    }

    public function test_approved_measured_length_wins_over_horizontal_route_and_sag(): void
    {
        $snapshot = $this->snapshot();
        foreach ($snapshot['transformers'][0]['sections'] as &$section) {
            $section['measured_length_m'] = 34.5;
            $section['measured_length_reason'] = 'Verified field tape measurement';
            $section['length_approved_by'] = 9;
        }
        unset($section);
        foreach ([SurveyNodeMode::POLES, null] as $mode) {
            $payload = $this->build($snapshot, $mode);
            $rows = array_column($payload['tables']['InstSection'], null, 'SectionId');
            foreach ($payload['provenance'] as $span) {
                $this->assertSame(34.5, $rows[$span['section_id']]['SectionLength_MUL']);
                $this->assertSame('approved_measured', $span['length_method']);
                $this->assertSame('measured_override', $span['elevation_status']);
                $this->assertSame(0.0, $span['sag_addition_m']);
            }
        }
    }
}
