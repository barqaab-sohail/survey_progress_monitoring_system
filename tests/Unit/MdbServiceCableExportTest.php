<?php

namespace Tests\Unit;

use App\Models\Mdb\Revision;
use App\Models\Mdb\Template;
use App\Services\Mdb\ExportPayloadBuilder;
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

    private function build(array $snapshot): array
    {
        return app(ExportPayloadBuilder::class)->build(new Revision(['batch_id' => 1, 'number' => 1, 'sha256' => str_repeat('a', 64), 'snapshot' => $snapshot]),
            new Template($snapshot['template'] + ['active' => true]), 1, str_repeat('b', 64));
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
