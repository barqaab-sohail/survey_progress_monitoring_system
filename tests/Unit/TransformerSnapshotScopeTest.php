<?php

namespace Tests\Unit;

use App\Services\Mdb\TransformerSnapshotScope;
use Tests\Fixtures\SynergeeSnapshot;
use Tests\TestCase;

class TransformerSnapshotScopeTest extends TestCase
{
    public function test_dependency_closure_keeps_service_meters_kmz_points_and_reviewed_supply_nodes(): void
    {
        $s = SynergeeSnapshot::make();
        $s['transformers'][0]['entry_rows'] = [['id' => 1, 'pair_number' => 1, 'designation' => 'E', 'waypoint_reference' => '002', 'gpx_source_id' => 1]];
        $s['transformers'][0]['service_cables'] = [['meter_waypoint_id' => 3, 'gpx_source_id' => 1, 'waypoint_reference' => '003']];
        foreach ([3, 4, 5, 6, 7] as $id) {
            $s['waypoints'][] = ['id' => $id, 'name' => str_pad((string) $id, 3, '0', STR_PAD_LEFT), 'source_file_id' => $id === 7 ? 8 : 1,
                'generation_input_id' => $id === 6 ? 99 : null];
        }
        $s['configuration']['settings']['mapping']['networks']['T-SYNTHETIC']['source_nodes'][] = ['key' => 'extra', 'waypoint_id' => 4];
        $s['configuration']['settings']['mapping']['networks']['T-SYNTHETIC']['source_sections'][] = ['from' => 'wp:5', 'to' => 'extra'];
        $s['transformers'][0]['sections'][0]['start_waypoint_id'] = 6;
        $s['sources'][] = ['id' => 8, 'kind' => 'gpx'];
        $s['generation_inputs'] = [['id' => 99, 'kind' => 'kmz'], ['id' => 100, 'kind' => 'kmz']];
        $before = $s;
        $scoped = (new TransformerSnapshotScope)->select($s, 1);
        $this->assertSame([1, 2, 3, 4, 5, 6], array_column($scoped['waypoints'], 'id'));
        $this->assertSame([1, 2], array_column($scoped['sources'], 'id'));
        $this->assertSame([99], array_column($scoped['generation_inputs'], 'id'));
        $this->assertSame($s['transformers'][0], $scoped['transformers'][0]);
        $this->assertSame($before, $s);
    }

    public function test_pruning_does_not_hide_ambiguous_gpx_matches_or_follow_the_first_s_short_name(): void
    {
        $s = SynergeeSnapshot::make();
        $s['waypoints'][] = ['id' => 3, 'name' => '002', 'source_file_id' => 1, 'recorded_at' => '2026-10-10T00:00:00Z'];
        $s['waypoints'][] = ['id' => 4, 'name' => '999', 'source_file_id' => 1];
        $s['transformers'][0]['entry_rows'] = [
            ['id' => 1, 'section_id' => 1, 'pair_number' => 1, 'designation' => 'S', 'waypoint_reference' => '999', 'gpx_source_id' => null],
            ['id' => 2, 'section_id' => 1, 'pair_number' => 1, 'designation' => 'E', 'waypoint_reference' => '002', 'gpx_source_id' => 1],
        ];
        $s['transformers'][0]['sections'][0]['start_reference'] = '999';
        $s['transformers'][0]['sections'][0]['start_waypoint_id'] = null;
        $scoped = (new TransformerSnapshotScope)->select($s, 1);
        $this->assertSame([1, 2, 3], array_column($scoped['waypoints'], 'id'));
        $this->assertCount(2, array_filter($scoped['waypoints'], fn ($point) => $point['name'] === '002'));
    }
}
