<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Mdb\AccessPowerShell;
use App\Services\Mdb\SnapshotService;
use App\Services\Mdb\SurveyNodeMode;
use App\Services\Mdb\SynergeeTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\SynergeeSnapshot;
use Tests\TestCase;

class SynergeeServiceCableChoiceTest extends TestCase
{
    use RefreshDatabase;

    private function package(string $mode = SurveyNodeMode::CUSTOMERS): array
    {
        $snapshot = SynergeeSnapshot::make();
        $snapshot['configuration']['settings']['simple_mdb_generation'] = true;
        $snapshot['configuration']['settings']['mapping']['version'] = \App\Services\Mdb\ExportPayloadBuilder::EXTENDED_VERSION;
        $snapshot['configuration']['settings']['mapping']['networks'] = [];
        $snapshot['configuration']['settings']['engineering']['transformer_types'] = ['100' => '100 KVA'];
        $snapshot['configuration']['load_assumptions'] = ['mode' => 'category_rates', 'evidence' => 'Synthetic category counts'];
        $transformer = &$snapshot['transformers'][0];
        $transformer['header']['feeder_identifier'] = '407';
        $transformer['header'] += ['division' => 'D', 'subdivision' => 'SD', 'subdivision_code' => '01'];
        foreach (['S', 'E'] as $index => $designation) {
            $transformer['entry_rows'][] = ['id' => $index + 1, 'pair_number' => 1, 'section_id' => 1,
                'designation' => $designation, 'group_number' => '01', 'row_date' => '2026-10-09',
                'waypoint_reference' => '00'.($index + 1), 'composite_identifier' => '0109102600'.($index + 1),
                'gpx_source_id' => 1, 'source_pdf_id' => 2, 'source_page' => 1, 'source_row' => (string) ($index + 1),
                'conductors' => ['R' => 'DOG', 'Y' => '', 'B' => '', 'N' => 'DOG'],
                'consumers' => $index ? ['rs' => 2, 'sc' => 2] : [], 'pv_details' => [],
                'pole_height' => 36, 'pole_height_unit' => 'ft', 'equipment_type' => 'SP', 'pole_class' => 'PCO',
                'original_entry' => [], 'manually_verified' => true];
        }
        foreach ($transformer['sections'][0]['consumers'] as &$consumer) {
            $consumer['count'] = in_array($consumer['category'], ['rs', 'sc'], true) ? 2 : 0;
            $consumer['demand'] = null;
        }
        unset($consumer);
        $transformer['service_cables_enabled'] = true;
        foreach (range(1, 4) as $number) {
            $waypoint = str_pad((string) (10 + $number), 3, '0', STR_PAD_LEFT);
            $snapshot['waypoints'][] = ['id' => 10 + $number, 'batch_id' => 1, 'source_file_id' => 1,
                'name' => $waypoint, 'latitude' => 31.7, 'longitude' => 73.501 + $number / 10000, 'elevation' => 10];
            $transformer['service_cables'][] = ['id' => $number, 'entry_row_id' => 2,
                'category' => $number <= 2 ? 'rs' : 'sc', 'consumer_number' => $number <= 2 ? $number : $number - 2,
                'group_number' => '01', 'row_date' => '2026-10-09', 'waypoint_reference' => $waypoint,
                'composite_identifier' => '01091026'.$waypoint, 'gpx_source_id' => 1, 'meter_waypoint_id' => 10 + $number,
                'source_pdf_id' => 2, 'source_page' => 1, 'phase' => 'R', 'measured_length_m' => 10,
                'length_evidence' => 'Synthetic measured cable'];
        }
        unset($transformer);
        $package = SynergeeSnapshot::package($snapshot);
        $package['scope']['survey_node_mode'] = $mode;
        unset($package['sha256']);

        return $package + ['sha256' => app(SnapshotService::class)->hash($package)];
    }

    public function test_same_json_can_generate_both_models_without_losing_counts_or_loads(): void
    {
        Storage::fake('local');
        $transfer = app(SynergeeTransfer::class);
        $package = $this->package();
        $json = json_encode($package, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $read = $transfer->read($json);
        $customers = $transfer->inspect($read);
        $poles = $transfer->inspect($read, null, SurveyNodeMode::POLES);
        foreach ([$customers, $poles] as $report) {
            $this->assertSame([], $report['issues'], json_encode($report['issues']));
            $this->assertSame($package, $report['package']);
        }
        $this->assertSame(SurveyNodeMode::CUSTOMERS, $customers['surveyNodeMode']);
        $this->assertSame(SurveyNodeMode::POLES, $poles['surveyNodeMode']);
        $consumerSections = array_column(array_filter($customers['payload']['tables']['InstSection'],
            fn ($row) => $row['Description'] === 'Service Cable'), 'SectionId');
        $this->assertCount(4, $consumerSections);
        foreach (range(1, 4) as $suffix) {
            $this->assertContains('1091026002.'.$suffix, array_column($customers['payload']['tables']['Node'], 'NodeId'));
            $this->assertNotContains('1091026002.'.$suffix, array_column($poles['payload']['tables']['Node'], 'NodeId'));
        }
        foreach ($poles['payload']['tables'] as $table => $rows) {
            foreach ($rows as $row) {
                $this->assertNotContains($row['SectionId'] ?? null, $consumerSections, $table);
                $this->assertNotSame('Service Cable', $row['Description'] ?? null, $table);
            }
        }
        foreach (['Loads', 'InstMymLoads'] as $table) {
            foreach (['Customers', 'Kva'] as $quantity) {
                $sum = fn ($rows) => array_sum(array_map(fn ($row) =>
                    ($row['Phase1'.$quantity] ?? 0) + ($row['Phase2'.$quantity] ?? 0) + ($row['Phase3'.$quantity] ?? 0), $rows));
                $this->assertEqualsWithDelta($sum($customers['payload']['tables'][$table]), $sum($poles['payload']['tables'][$table]), 1e-8);
            }
        }
        $poleLoad = collect($poles['payload']['tables']['Loads'])->firstWhere('Phase1Customers', 4);
        $this->assertNotNull($poleLoad);
        $this->assertEquals(4, $poleLoad['Phase1Customers']);
        $this->assertSame($package, $transfer->read($json));
        if (PHP_OS_FAMILY === 'Windows' && is_file(AccessPowerShell::defaultPath())) {
            config(['mdb_workflow.export.powershell' => AccessPowerShell::defaultPath()]);
            foreach ([SurveyNodeMode::POLES, SurveyNodeMode::CUSTOMERS] as $mode) {
                // generate() verifies every written table, value and relationship by reading the MDB back.
                $path = $transfer->generate($read, $mode);
                try {
                    $this->assertFileExists($path);
                    $this->assertGreaterThan(4096, filesize($path));
                } finally {
                    unlink($path);
                }
            }
        }
    }

    public function test_compact_selected_transformer_keeps_meter_waypoints_and_both_service_cable_choices(): void
    {
        $full = $this->package();
        $other = $full['snapshot']['transformers'][0];
        $other['id'] = 2;
        $other['code'] = 'T-OTHER';
        $full['snapshot']['transformers'][] = $other;
        $full['snapshot']['waypoints'][] = ['id' => 99, 'batch_id' => 1, 'source_file_id' => 1, 'name' => '999', 'latitude' => 31.7, 'longitude' => 73.6, 'elevation' => 10];
        $hashes = app(SnapshotService::class);
        unset($full['sha256']);
        $full['source']['revision_sha256'] = $hashes->hash($full['snapshot']);
        $full['sha256'] = $hashes->hash($full);
        $compact = $full;
        unset($compact['sha256']);
        $compact['version'] = 2;
        $compact['snapshot'] = app(\App\Services\Mdb\TransformerSnapshotScope::class)->select($full['snapshot'], 1);
        $compact['snapshot_sha256'] = $hashes->hash($compact['snapshot']);
        $compact['sha256'] = $hashes->hash($compact);
        $transfer = app(SynergeeTransfer::class);
        $compact = $transfer->read(json_encode($compact, JSON_PRESERVE_ZERO_FRACTION));
        $this->assertSame([1], array_column($compact['snapshot']['transformers'], 'id'));
        $this->assertSame([1, 2, 11, 12, 13, 14], array_column($compact['snapshot']['waypoints'], 'id'));
        foreach ([SurveyNodeMode::POLES, SurveyNodeMode::CUSTOMERS] as $mode) {
            $expected = $transfer->inspect($full, null, $mode);
            $actual = $transfer->inspect($compact, null, $mode);
            $this->assertSame([], $actual['issues'], json_encode($actual['issues']));
            $this->assertSame($expected['payload']['tables'], $actual['payload']['tables']);
            $this->assertSame($expected['payload']['provenance'], $actual['payload']['provenance']);
        }
    }

    public function test_upload_previews_selected_mode_and_passes_it_to_download(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        $package = $this->package();
        $json = json_encode($package, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $this->get(route('mdb-workflow.offline-synergee.index'))->assertOk()->assertSee('Without service cable entries')->assertSee('With service cable entries');
        foreach ([SurveyNodeMode::POLES, SurveyNodeMode::CUSTOMERS] as $mode) {
            $this->post(route('mdb-workflow.offline-synergee.preview'), [
                'file' => UploadedFile::fake()->createWithContent('survey.json', $json), 'survey_node_mode' => $mode,
            ])->assertOk()->assertViewHas('surveyNodeMode', $mode)->assertViewHas('package', $package)
                ->assertSee('name="survey_node_mode" value="'.$mode.'"', false)->assertDontSee('Mandatory corrections');
        }
        $path = tempnam(sys_get_temp_dir(), 'mdb-choice-');
        file_put_contents($path, 'synthetic MDB response');
        $transfer = $this->mock(SynergeeTransfer::class);
        $transfer->shouldReceive('read')->once()->with($json)->andReturn($package);
        $inputs = ['00040701091026001.2' => ['method' => 'calculated']];
        $transfer->shouldReceive('generate')->once()->with($package, SurveyNodeMode::POLES, $inputs, [], false)->andReturn($path);
        try {
            $this->post(route('mdb-workflow.offline-synergee.download'), ['package' => $json, 'survey_node_mode' => SurveyNodeMode::POLES, 'meter_inputs' => $inputs])->assertDownload();
        } finally {
            if (is_file($path)) unlink($path);
        }
    }

    public function test_invalid_conversion_mode_is_rejected_on_preview_and_download(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        foreach (['preview', 'download'] as $action) {
            $this->postJson(route('mdb-workflow.offline-synergee.'.$action), ['survey_node_mode' => 'invalid'])
                ->assertUnprocessable()->assertJsonValidationErrors('survey_node_mode');
        }
    }

    public function test_invalid_meter_readings_keep_the_package_and_readings_for_correction(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        $package = $this->package();
        $report = app(SynergeeTransfer::class)->inspect($package, null, SurveyNodeMode::POLES);
        $id = collect($report['payload']['tables']['InstMeterPoints'])->sole('Type', 'I')['SectionId'];
        $inputs = [$id => ['method' => 'measured', 'Phase1Value' => '8', 'Phase1Value2' => '110']];
        $this->post(route('mdb-workflow.offline-synergee.download'), [
            'package' => json_encode($package, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'survey_node_mode' => SurveyNodeMode::POLES, 'meter_inputs' => $inputs,
        ])->assertUnprocessable()->assertViewHas('meterInputs', $inputs)->assertViewHas('package', $package)
            ->assertSee('Check phase 1 on meter '.$id);
    }
}
