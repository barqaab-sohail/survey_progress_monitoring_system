<?php

namespace Tests\Unit;

use App\Models\Mdb\Revision;
use App\Models\Mdb\Template;
use App\Services\Mdb\EntryService;
use App\Services\Mdb\ExportPayloadBuilder;
use App\Services\Mdb\SpanElevationReview;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MdbSpanElevationReviewTest extends TestCase
{
    private function reportedCase(): array
    {
        return json_decode(file_get_contents(base_path('tests/Fixtures/r754-elevation-conflict.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_reported_zero_kmz_elevation_uses_first_e_only_in_model_without_changing_sources(): void
    {
        $fixture = $this->reportedCase();
        $before = $fixture;
        $review = (new SpanElevationReview)->transformer($fixture['transformer'], $fixture['waypoints'])[0];
        $this->assertSame([], $review['messages']);
        $this->assertSame(1006.3679, $review['start_elevation_m']);
        $this->assertSame(0, $review['elevation_assumption']['original_start_elevation_m']);
        $this->assertEqualsWithDelta($review['horizontal_m'], $review['calculated_m'], 0.000001);
        $this->assertLessThan(6, $review['horizontal_m']);
        $this->assertSame(3282, $review['entry_row_id']);
        $data = ['transformers' => [$fixture['transformer']], 'waypoints' => $fixture['waypoints'], 'sources' => []];
        $issues = app(EntryService::class)->issues($data);
        $this->assertNotContains('span_elevation_conflict', array_column($issues, 'code'));
        $this->assertSame($before, $fixture);
    }

    public function test_approved_measurement_resolves_conflict_but_pending_or_nonfinite_measurements_cannot_bypass_it(): void
    {
        $fixture = $this->reportedCase();
        $fixture['transformer']['header']['starting_pole_coordinates']['elevation_correction'] = ['approved_by' => 9, 'approved_at' => '2026-12-14', 'evidence' => 'Verified actual zero'];
        $section = &$fixture['transformer']['sections'][0];
        $section += ['measured_length_m' => 5.2, 'measured_length_reason' => 'Field tape measurement log 12'];
        $service = new SpanElevationReview;
        $this->assertFalse($service->transformer($fixture['transformer'], $fixture['waypoints'])[0]['approved_measurement']);
        $section['length_approved_by'] = 9;
        $this->assertTrue($service->transformer($fixture['transformer'], $fixture['waypoints'])[0]['approved_measurement']);
        $issues = app(EntryService::class)->issues(['transformers' => [$fixture['transformer']], 'waypoints' => $fixture['waypoints'], 'sources' => []]);
        $this->assertNotContains('span_elevation_conflict', array_column($issues, 'code'));
        foreach ([NAN, INF, -1, 0] as $length) {
            $section['measured_length_m'] = $length;
            $this->assertFalse($service->approvedMeasurement($section));
        }
    }

    public function test_every_route_segment_is_checked_and_approved_elevation_corrections_are_used(): void
    {
        $service = new SpanElevationReview;
        $a = ['latitude' => 34.3473424, 'longitude' => 73.1928082, 'elevation' => 1006];
        $b = ['latitude' => 34.347385, 'longitude' => 73.192803, 'elevation' => 20000];
        $this->assertNotEmpty($service->inspect([$a, $a, $b])['messages']);
        $b += ['correction' => ['elevation' => 1006.2, 'reason' => 'Verified resurvey'], 'correction_approved_by' => 9, 'correction_approved_at' => '2026-12-14'];
        $this->assertSame([], $service->inspect([$a, $a, $b])['messages']);
        unset($b['correction_approved_by']);
        $this->assertNotEmpty($service->inspect([$a, $b])['messages']);
        $a['elevation'] = null;
        $b['elevation'] = 1006;
        $this->assertNull($service->inspect([$a, $b])['calculated_m']);
        $this->assertSame([], $service->inspect([$a, $b])['messages']);
        $a['elevation'] = $b['elevation'] = 0;
        $this->assertSame([], $service->inspect([$a, $b])['messages'], 'Real zero elevations are not universally invalid.');
    }

    public function test_export_of_old_frozen_inputs_rejects_bad_elevation_on_a_later_span(): void
    {
        $snapshot = MdbInstSectionGenerationTest::snapshot();
        $snapshot['waypoints'][1]['elevation'] = 20000;
        $before = $snapshot;
        try {
            $this->build($snapshot);
            $this->fail('Unsafe frozen input should not generate an MDB payload.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('source elevations', $e->getMessage());
        }
        $this->assertSame($before, $snapshot);
        $snapshot['transformers'][0]['sections'][1] += ['measured_length_m' => 12.5, 'measured_length_reason' => 'Verifier field measurement', 'length_approved_by' => 9];
        // Existing nullable fixture keys must be explicitly replaced.
        $snapshot['transformers'][0]['sections'][1]['measured_length_m'] = 12.5;
        $snapshot['transformers'][0]['sections'][1]['measured_length_reason'] = 'Verifier field measurement';
        $snapshot['transformers'][0]['sections'][1]['length_approved_by'] = 9;
        $payload = $this->build($snapshot);
        $this->assertContains(12.5, array_column($payload['tables']['InstSection'], 'SectionLength_MUL'));
    }

    public function test_level_first_span_reaches_export_with_provenance_and_does_not_change_later_spans(): void
    {
        $snapshot = MdbInstSectionGenerationTest::snapshot();
        $firstE = $snapshot['waypoints'][0];
        $snapshot['transformers'][0]['header']['registered_transformer_id'] = 42;
        $snapshot['transformers'][0]['header']['starting_pole_coordinates'] = ['version' => 1, 'source' => 'registered_transformer',
            'registered_transformer_id' => 42, 'latitude' => $firstE['latitude'] + 0.00004, 'longitude' => $firstE['longitude'], 'elevation' => 0];
        $before = $snapshot;
        $payload = $this->build($snapshot, \App\Services\Mdb\SurveyNodeMode::POLES);
        $first = $payload['provenance'][0];
        $this->assertSame('first_e_level_first_span_v1', $first['elevation_assumption']['method']);
        $this->assertSame(0, $first['elevation_assumption']['original_start_elevation_m']);
        $this->assertSame((float) $firstE['elevation'], $first['elevation_assumption']['assumed_elevation_m']);
        $this->assertGreaterThan(4, $first['span_length_m']);
        $this->assertLessThan(5, $first['span_length_m']);
        $this->assertArrayNotHasKey('elevation_assumption', $payload['provenance'][1]);
        $this->assertSame($before, $snapshot);
        $snapshot['transformers'][0]['header']['starting_pole_coordinates']['elevation'] = $firstE['elevation'];
        $known = $this->build($snapshot, \App\Services\Mdb\SurveyNodeMode::POLES);
        $this->assertSame($known['tables'], $payload['tables']);
        $this->assertSame($known['provenance'][1], $payload['provenance'][1]);
    }

    public function test_invalid_first_e_and_verified_or_nonzero_kmz_elevation_are_never_replaced(): void
    {
        $service = new \App\Services\Mdb\StartingPoleCoordinates;
        $first = ['id' => 1, 'name' => '017', 'elevation' => 1062.85];
        $choice = ['elevation' => 0, 'latitude' => 34.1, 'longitude' => 73.1];
        $model = $service->modelPoint($choice, $first);
        $this->assertSame(1062.85, $model['elevation']);
        $this->assertSame($choice['latitude'], $model['latitude']);
        $this->assertSame($choice['longitude'], $model['longitude']);
        foreach ([null, 20000, INF] as $invalid) {
            $this->assertSame($choice, $service->modelPoint($choice, array_replace($first, ['elevation' => $invalid])));
        }
        $known = array_replace($choice, ['elevation' => 1059]);
        $this->assertSame($known, $service->modelPoint($known, $first));
        $verified = $choice + ['elevation_correction' => ['approved_by' => 9, 'approved_at' => '2026-12-14']];
        $this->assertSame($verified, $service->modelPoint($verified, $first));
    }

    private function build(array $snapshot, ?string $mode = null): array
    {
        return app(ExportPayloadBuilder::class)->build(new Revision(['batch_id' => 1, 'number' => 1, 'sha256' => str_repeat('a', 64), 'snapshot' => $snapshot]),
            new Template($snapshot['template'] + ['active' => true]), 1, str_repeat('b', 64), $mode);
    }
}
