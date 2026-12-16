<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Circle;
use App\Models\Division;
use App\Models\Feeder;
use App\Models\GridStation;
use App\Models\Mdb\Revision;
use App\Models\Mdb\SourceFile;
use App\Models\Mdb\SurveyBatch;
use App\Models\Mdb\Template;
use App\Models\Mdb\VerificationDecision;
use App\Models\Project;
use App\Models\SubDivision;
use App\Models\SurveyTeam;
use App\Models\User;
use App\Services\Mdb\AccessPowerShell;
use App\Services\Mdb\EngineeringConfiguration;
use App\Services\Mdb\ExportService;
use App\Services\Mdb\MdbTableDefaults;
use App\Services\Mdb\ProjectionService;
use App\Services\Mdb\SnapshotService;
use App\Services\Mdb\SynergeeTransfer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\DataEntrySnapshot;
use Tests\Fixtures\SynergeeSnapshot;
use Tests\TestCase;
use Tests\Unit\MdbInstSectionGenerationTest;
use Tests\Unit\MdbTableDefaultsTest;

class SynergeeOfflineTest extends TestCase
{
    use RefreshDatabase;

    public function test_frozen_static_table_defaults_travel_once_in_json_and_generate_a_verified_local_mdb(): void
    {
        Storage::fake('local');
        $snapshot = SynergeeSnapshot::make();
        $snapshot['configuration']['settings']['mdb_table_defaults'] = app(MdbTableDefaults::class)->validate(MdbTableDefaultsTest::changes());
        $package = SynergeeSnapshot::package($snapshot);
        $json = json_encode($package, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $this->assertSame(1, substr_count($json, '"mdb_table_defaults"'));
        $transfer = app(SynergeeTransfer::class);
        $read = $transfer->read($json);
        $inspection = $transfer->inspect($read);
        $this->assertSame([], $inspection['issues'], json_encode($inspection['issues']));
        $tables = $inspection['payload']['tables'];
        $this->assertSame([2, 3, 4], array_column($tables['InstMymSwDevPos'], 'YearNumber'));
        $this->assertSame(1, $tables['InstMymSwDevPos'][0]['IsOpen']);
        $this->assertEquals(12, $tables['SAI_Control'][0]['VoltageFactor']);
        $this->assertEquals(175, $tables['InstSection'][0]['AmpRating']);
        $this->assertEquals(0.75, $tables['Loads'][0]['CapacityFactor']);
        $this->assertEquals($package, $read);
        if (PHP_OS_FAMILY === 'Windows' && is_file(AccessPowerShell::defaultPath())) {
            config(['mdb_workflow.export.powershell' => AccessPowerShell::defaultPath()]);
            // generate() performs schema, exact values and foreign-key readback verification.
            $path = $transfer->generate($read);
            try {
                $this->assertFileExists($path);
                $this->assertGreaterThan(4096, filesize($path));
            } finally {
                unlink($path);
            }
        }
        $this->assertDatabaseCount('mdb_workflow_configurations', 0);
    }

    public function test_transfer_reader_accepts_the_previous_approved_schema_package(): void
    {
        $package = SynergeeSnapshot::package();
        $manifest = json_decode(file_get_contents(resource_path('mdb/approved-schema.json')), true, 512, JSON_THROW_ON_ERROR);
        $package['schema_sha256'] = $manifest['schema_extension']['legacy_schema_sha256'];
        $content = $package;
        unset($content['sha256']);
        $package['sha256'] = app(SnapshotService::class)->hash($content);

        $read = app(SynergeeTransfer::class)->read(json_encode($package, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        $this->assertSame($manifest['schema_extension']['legacy_schema_sha256'], $read['schema_sha256']);
    }

    public function test_horizontal_policy_survives_compact_json_preview_and_native_mdb_readback(): void
    {
        $batch = $this->productionBatch(adjustSnapshot: function (array $snapshot): array {
            $snapshot['configuration']['settings']['engineering'] = ['length_method' => 'horizontal',
                'transformer_types' => ['100' => '100 KVA'], 'sag_allowance_percent' => 2.5];
            $snapshot['template']['metadata']['equipment_references']['transformers'] = ['100 KVA'];
            $snapshot['configuration']['settings']['mapping']['networks']['T-SYNTHETIC']['transformer_fields']['TransformerType'] = '100 KVA';
            $snapshot['waypoints'][0]['elevation'] = 20000;
            $snapshot['waypoints'][1]['elevation'] = 13715.876953;

            return $snapshot;
        });
        $before = $batch->approvedRevision->snapshot;
        $response = $this->get(route('mdb-workflow.synergee-json.download', [$batch,
            'transformer_id' => 1, 'revision_sha256' => $batch->approvedRevision->sha256]))->assertOk();
        $json = $response->streamedContent();
        $transfer = app(SynergeeTransfer::class);
        $package = $transfer->read($json);
        $this->assertSame(2, $package['version']);
        $this->assertSame('horizontal', $package['snapshot']['configuration']['settings']['engineering']['length_method']);
        $this->assertSame($before['waypoints'], $package['snapshot']['waypoints']);
        $inspection = $transfer->inspect($package);
        $this->assertSame([], $inspection['issues'], json_encode($inspection['issues']));
        $payload = $inspection['payload'];
        $this->assertSame('horizontal', $payload['settings']['length_method']);
        $span = $payload['provenance'][0];
        $rows = array_column($payload['tables']['InstSection'], null, 'SectionId');
        $horizontal = app(ProjectionService::class)->length($package['snapshot']['waypoints'], 32643, 'horizontal');
        $this->assertEqualsWithDelta($horizontal * 1.025, $rows[$span['section_id']]['SectionLength_MUL'], 1e-8);
        config(['mdb_workflow.offline_enabled' => true]);
        $this->post(route('mdb-workflow.offline-synergee.preview'), ['file' => UploadedFile::fake()->createWithContent('horizontal.json', $json)])
            ->assertOk()->assertSee('Horizontal length')->assertSee('Recorded elevations are preserved');
        if (PHP_OS_FAMILY === 'Windows' && is_file(AccessPowerShell::defaultPath())) {
            config(['mdb_workflow.export.powershell' => AccessPowerShell::defaultPath()]);
            $path = $transfer->generate($package); // Reopens MDB and verifies all payload values and relationships.
            try {
                $this->assertFileExists($path);
                $this->assertGreaterThan(4096, filesize($path));
            } finally {
                unlink($path);
            }
        }
        $this->assertSame($before, $batch->approvedRevision->fresh()->snapshot);
    }

    public function test_json_upload_accepts_three_phase_consumers_and_pv_on_one_or_two_conductors(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $this->actingAs($admin);
        foreach ([['Y'], ['Y', 'B']] as $phases) {
            $snapshot = MdbInstSectionGenerationTest::limitedPhaseSnapshot($phases);
            $snapshot['transformers'][0]['header'] += ['division' => 'D', 'subdivision' => 'SD', 'subdivision_code' => '01'];
            foreach ($snapshot['transformers'][0]['entry_rows'] as &$row) {
                $source = $snapshot['transformers'][0]['sections'][$row['pair_number'] - 1];
                $row += ['conductors' => $source['conductors'], 'source_pdf_id' => 2, 'source_page' => 1,
                    'source_row' => (string) $row['id'], 'consumers' => [], 'pv_details' => [], 'manually_verified' => true,
                    'original_entry' => [], 'pole_height' => 36, 'equipment_type' => null, 'pole_class' => null];
                $row['conductors'] = $source['conductors'];
            }
            unset($row);
            foreach ($snapshot['transformers'][0]['sections'] as &$section) {
                $section['original_entry']['manually_verified'] = true;
            }
            unset($section);
            $snapshot['transformers'][0]['pv_records'][0]['original_entry'] = ['manually_verified' => true, 'source_pdf_id' => 2, 'source_page' => 1, 'source_row' => '2'];
            $snapshot['transformers'][0]['sections'][0]['pv_records'] = $snapshot['transformers'][0]['pv_records'];
            $package = SynergeeSnapshot::package($snapshot);
            $before = $package;
            $transfer = app(SynergeeTransfer::class);
            $read = $transfer->read(json_encode($package, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            $inspection = $transfer->inspect($read);
            $this->assertSame([], $inspection['issues'], json_encode($inspection['issues']));
            $this->assertNotNull($inspection['payload']);
            $positions = $inspection['payload']['tables']['InstMymSwDevPos'];
            $this->assertCount(11, $positions);
            $this->assertSame(range(0, 10), array_column($positions, 'YearNumber'));
            $this->assertSame($inspection['payload']['tables']['InstPrimaryTransformers'][0]['SectionId'], $positions[0]['SectionId']);
            $this->assertSame($before, $package);
            $this->post(route('mdb-workflow.offline-synergee.preview'), [
                'file' => UploadedFile::fake()->createWithContent('partial-conductors.json', json_encode($package, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
            ])->assertOk()->assertDontSee('Mandatory corrections')->assertDontSee('availability is unknown');
            if (PHP_OS_FAMILY === 'Windows' && is_file(AccessPowerShell::defaultPath())) {
                config(['mdb_workflow.export.powershell' => AccessPowerShell::defaultPath()]);
                $output = $transfer->generate($read);
                try {
                    $this->assertFileExists($output);
                    $this->assertGreaterThan(4096, filesize($output));
                } finally {
                    unlink($output);
                }
            }
        }
    }

    private function productionBatch(bool $simple = false, ?callable $adjustSnapshot = null): SurveyBatch
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $verifier = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $this->actingAs($admin);
        $project = Project::create(['code' => 'OFF', 'name' => 'Offline fixture', 'timezone' => 'Asia/Karachi', 'status' => 'active']);
        $circle = Circle::create(['project_id' => $project->id, 'code' => 'C', 'name' => 'C']);
        $division = Division::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'code' => 'D', 'name' => 'D']);
        $sub = SubDivision::create(['project_id' => $project->id, 'division_id' => $division->id, 'code' => 'S', 'name' => 'S']);
        $grid = GridStation::create(['project_id' => $project->id, 'sub_division_id' => $sub->id, 'code' => 'G', 'name' => 'G']);
        $feeder = Feeder::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'division_id' => $division->id, 'sub_division_id' => $sub->id,
            'grid_station_id' => $grid->id, 'feeder_code' => 'F1', 'feeder_name' => 'Synthetic feeder', 'total_transformers' => 0, 'status' => 'active']);
        $team = SurveyTeam::create(['project_id' => $project->id, 'code' => '01', 'name' => 'Team', 'status' => 'active']);
        $snapshot = SynergeeSnapshot::make();
        if ($adjustSnapshot) {
            $snapshot = $adjustSnapshot($snapshot);
        }
        if ($simple) {
            $snapshot['configuration']['settings']['simple_mdb_generation'] = true;
            $snapshot['template']['approved_by'] = null;
            $snapshot['template']['approved_at'] = null;
            $snapshot['template']['metadata']['system_reference_schema'] = true;
        }
        Storage::disk('local')->put('fixture/template.mdb', file_get_contents(resource_path('mdb/synergee-empty.mdb')));
        $template = Template::create($snapshot['template'] + ['disk' => 'local', 'path' => 'fixture/template.mdb', 'active' => true]);
        $batch = SurveyBatch::create(['project_id' => $project->id, 'feeder_id' => $feeder->id, 'survey_team_id' => $team->id,
            'survey_date' => '2026-10-09', 'created_by' => $admin->id, 'revision' => 1, 'staged_workflow' => true, 'survey_status' => 'approved', 'status' => 'approved', 'entry_actor_ids' => [$admin->id]]);
        $snapshot['batch']['id'] = $batch->id;
        $snapshot['template']['id'] = $template->id;
        foreach ($snapshot['sources'] as &$source) {
            $source['disk'] = 'local';
            $source['path'] = 'fixture/'.$source['original_name'];
            $bytes = $source['kind'] === 'gpx' ? SynergeeSnapshot::gpx() : '%PDF fixture';
            Storage::disk('local')->put($source['path'], $bytes);
            $source += ['bytes' => strlen($bytes), 'mime' => $source['kind'] === 'gpx' ? 'application/gpx+xml' : 'application/pdf',
                'version' => 1, 'parent_source_id' => null, 'uploaded_by' => $admin->id, 'metadata' => $source['metadata'] ?? []];
            SourceFile::create($source + ['batch_id' => $batch->id]);
        }
        unset($source);
        $revision = Revision::create(['batch_id' => $batch->id, 'number' => 1, 'snapshot' => $snapshot,
            'sha256' => app(SnapshotService::class)->hash($snapshot), 'created_by' => $admin->id, 'frozen_at' => now()]);
        VerificationDecision::create(['batch_id' => $batch->id, 'revision_id' => $revision->id, 'decided_by' => $verifier->id, 'decision' => 'approve']);
        $batch->update(['approved_revision_id' => $revision->id]);
        $this->partialMock(SnapshotService::class)->shouldReceive('snapshot')->andReturn($snapshot);

        return $batch->fresh();
    }

    public function test_production_export_is_portable_without_the_original_source_files_or_a_windows_job(): void
    {
        $batch = $this->productionBatch();
        config(['mdb_workflow.export.driver' => 'disabled']);
        Storage::disk('local')->delete($batch->sources()->pluck('path')->all());
        $this->mock(\App\Services\DriveStorage\FileStorage::class)->shouldNotReceive('withPath');
        $url = route('mdb-workflow.synergee-json.download', [$batch, 'transformer_id' => 1, 'revision_sha256' => $batch->approvedRevision->sha256]);
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/json');
        $package = app(SynergeeTransfer::class)->read($response->streamedContent());
        $this->assertSame(['T-SYNTHETIC'], $package['scope']['transformer_codes']);
        $this->assertSame('poles', $package['scope']['survey_node_mode']);
        $this->assertSame('F1', $package['source']['feeder_code']);
        $this->assertSame(array_column($batch->approvedRevision->snapshot['sources'], 'sha256'), array_column($package['snapshot']['sources'], 'sha256'));
        $this->assertSame($batch->approvedRevision->snapshot['waypoints'], $package['snapshot']['waypoints']);
        $this->assertDatabaseCount('mdb_workflow_exports', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'mdb.synergee_json_exported']);
        $this->get(route('mdb-workflow.synergee-json.download', [$batch, 'revision_sha256' => str_repeat('0', 64)]))->assertConflict();
        $batch->update(['survey_status' => 'awaiting_verification']);
        $this->get($url)->assertForbidden();
        $batch->update(['survey_status' => 'approved']);
        $this->actingAs(User::factory()->create(['role' => UserRole::Surveyor]))->get($url)->assertForbidden();
    }

    public function test_single_transformer_json_excludes_other_transformers_and_unused_gpx_data_without_changing_model(): void
    {
        $batch = $this->productionBatch(adjustSnapshot: function (array $snapshot): array {
            $snapshot['configuration']['settings']['mapping']['networks']['T-SYNTHETIC']['transformer_fields']['TransformerType'] = '100 KVA';
            $snapshot['template']['metadata']['equipment_references']['transformers'] = ['100 KVA'];
            $other = $snapshot['transformers'][0];
            $other['id'] = 2;
            $other['code'] = 'T-UNRELATED';
            $other['header']['location'] = 'Other transformer private observations';
            $snapshot['transformers'][] = $other;
            $snapshot['waypoints'][] = ['id' => 3, 'batch_id' => 1, 'source_file_id' => 3, 'name' => '003',
                'latitude' => 31.7, 'longitude' => 73.502, 'elevation' => 10];
            $snapshot['sources'][] = ['id' => 3, 'kind' => 'gpx', 'status' => 'ready', 'original_name' => 'other-transformer.gpx', 'sha256' => hash('sha256', SynergeeSnapshot::gpx())];
            $snapshot['generation_inputs'] = [['id' => 99, 'kind' => 'kmz', 'sha256' => str_repeat('a', 64)]];
            $snapshot['configuration']['settings']['mapping']['networks']['T-UNRELATED'] = $snapshot['configuration']['settings']['mapping']['networks']['T-SYNTHETIC'];

            return $snapshot;
        });
        $before = $batch->approvedRevision->snapshot;
        $transfer = app(SynergeeTransfer::class);
        $response = $this->get(route('mdb-workflow.synergee-json.download', [$batch, 'transformer_id' => 1, 'revision_sha256' => $batch->approvedRevision->sha256]))->assertOk();
        $json = $response->streamedContent();
        $package = $transfer->read($json);
        $this->assertSame(2, $package['version']);
        $this->assertSame([1], array_column($package['snapshot']['transformers'], 'id'));
        $this->assertSame([1, 2], array_column($package['snapshot']['waypoints'], 'id'));
        $this->assertSame([1, 2], array_column($package['snapshot']['sources'], 'id'));
        $this->assertSame([], $package['snapshot']['generation_inputs']);
        $this->assertSame(['T-SYNTHETIC'], array_keys($package['snapshot']['configuration']['settings']['mapping']['networks']));
        $this->assertStringNotContainsString('T-UNRELATED', $json);
        $this->assertStringNotContainsString('Other transformer private observations', $json);
        $this->assertSame($batch->approvedRevision->sha256, $package['source']['revision_sha256']);
        $this->assertNotSame($package['source']['revision_sha256'], $package['snapshot_sha256']);
        $this->assertSame($before, $batch->approvedRevision->fresh()->snapshot);
        $full = SynergeeSnapshot::package($before);
        $expected = $transfer->inspect($full);
        $actual = $transfer->inspect($package, SynergeeSnapshot::gpx());
        $this->assertSame([], $actual['issues'], json_encode($actual['issues']));
        $this->assertSame($expected['payload']['tables'], $actual['payload']['tables']);
        $this->assertSame($expected['payload']['provenance'], $actual['payload']['provenance']);
        config(['mdb_workflow.offline_enabled' => true]);
        $this->post(route('mdb-workflow.offline-synergee.preview'), ['file' => UploadedFile::fake()->createWithContent('compact.json', $json)])
            ->assertOk()->assertSee('Included data:')->assertSee('1 transformer records and 2 survey waypoints.');
    }

    public function test_compact_package_hash_and_scope_are_checked_and_whole_feeder_stays_compatible(): void
    {
        $batch = $this->productionBatch();
        $transfer = app(SynergeeTransfer::class);
        $compact = $transfer->export($batch, 1);
        foreach (['missing_hash', 'changed_snapshot', 'extra_transformer', 'wrong_scope'] as $case) {
            $copy = $compact;
            if ($case === 'missing_hash') unset($copy['snapshot_sha256']);
            if ($case === 'changed_snapshot') $copy['snapshot']['waypoints'][0]['latitude'] = 30;
            if ($case === 'extra_transformer') $copy['snapshot']['transformers'][] = array_replace($copy['snapshot']['transformers'][0], ['id' => 2]);
            if ($case === 'wrong_scope') $copy['scope']['transformer_id'] = 99;
            unset($copy['sha256']);
            $copy['sha256'] = app(SnapshotService::class)->hash($copy);
            try {
                $transfer->read(json_encode($copy));
                $this->fail('Invalid compact package accepted: '.$case);
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('file', $exception->errors());
            }
        }
        $full = $transfer->export($batch, null);
        $this->assertSame(1, $full['version']);
        $this->assertSame($batch->approvedRevision->snapshot, $full['snapshot']);
        $this->assertSame($full, $transfer->read(json_encode($full, JSON_PRESERVE_ZERO_FRACTION)));
        $this->assertSame($compact, $transfer->read(json_encode($compact, JSON_PRESERVE_ZERO_FRACTION)));
    }

    public function test_compact_json_generates_a_native_mdb_with_verified_readback(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || ! is_file(AccessPowerShell::defaultPath())) {
            $this->markTestSkipped('Native Access writer requires Windows DAO.');
        }
        $batch = $this->productionBatch(adjustSnapshot: function (array $snapshot): array {
            $snapshot['configuration']['settings']['mapping']['networks']['T-SYNTHETIC']['transformer_fields']['TransformerType'] = '100 KVA';
            $snapshot['template']['metadata']['equipment_references']['transformers'] = ['100 KVA'];

            return $snapshot;
        });
        config(['mdb_workflow.export.powershell' => AccessPowerShell::defaultPath()]);
        $transfer = app(SynergeeTransfer::class);
        $package = $transfer->read(json_encode($transfer->export($batch, 1), JSON_PRESERVE_ZERO_FRACTION));
        $path = $transfer->generate($package);
        try {
            $this->assertFileExists($path);
            $this->assertGreaterThan(4096, filesize($path));
        } finally {
            unlink($path);
        }
    }

    public function test_json_defaults_to_type_two_even_with_customer_waypoints_and_honors_explicit_type_one(): void
    {
        $batch = $this->productionBatch(adjustSnapshot: function (array $snapshot): array {
            $second = $snapshot['transformers'][0];
            $second['id'] = 2;
            $second['code'] = 'T-WITH-CABLES';
            $second['service_cables'] = [['id' => 1]];
            $snapshot['transformers'][] = $second;

            return $snapshot;
        });
        $url = route('mdb-workflow.synergee-json.download-post', $batch);
        $input = ['revision_sha256' => $batch->approvedRevision->sha256];
        foreach ([
            [['transformer_id' => 1], 'poles'],
            [['transformer_id' => 2], 'poles'],
            [[], 'poles'],
            [['transformer_id' => 2, 'survey_node_mode' => 'poles'], 'poles'],
            [['transformer_id' => 2, 'survey_node_mode' => 'customer_waypoints'], 'customer_waypoints'],
        ] as [$scope, $expected]) {
            $response = $this->post($url, $input + $scope)->assertOk();
            $package = app(SynergeeTransfer::class)->read($response->streamedContent());
            $this->assertSame($expected, $package['scope']['survey_node_mode']);
        }

        $html = view('mdb-workflow.partials.survey-node-mode', ['batch' => $batch, 'surveyScope' => 2])->render();
        $this->assertMatchesRegularExpression('/<option value="customer_waypoints"\s+selected/', $html);
        $jsonForm = view('mdb-workflow.partials.synergee-transfer', ['batch' => $batch])->render();
        $this->assertMatchesRegularExpression('/<option value="poles"\s+selected/', $jsonForm);
        $this->assertStringNotContainsString('data-customer-scopes=', $jsonForm, 'Changing JSON scope must not automatically switch survey type.');
    }

    public function test_json_uses_verified_second_start_group_when_header_group_is_blank(): void
    {
        $batch = $this->productionBatch(adjustSnapshot: function (array $snapshot): array {
            $snapshot['transformers'][0]['header']['team_group'] = '';
            $snapshot['transformers'][0]['entry_rows'] = [
                ['id' => 1, 'pair_number' => 1, 'designation' => 'S', 'group_number' => '01', 'manually_verified' => true],
                ['id' => 2, 'pair_number' => 2, 'designation' => 'S', 'group_number' => '03', 'manually_verified' => true],
            ];

            return $snapshot;
        });
        $transfer = app(SynergeeTransfer::class);
        $response = $this->get(route('mdb-workflow.synergee-json.download', [$batch,
            'transformer_id' => 1, 'revision_sha256' => $batch->approvedRevision->sha256]))->assertOk();
        $package = $transfer->read($response->streamedContent());

        $this->assertSame([['transformer_id' => 1, 'team_group' => '03']], $package['header_team_group_fallbacks']);
        $this->assertSame('', $package['snapshot']['transformers'][0]['header']['team_group']);
        $this->assertStringNotContainsString('header team_group', implode(' ', array_column($transfer->inspect($package)['issues'], 'message')));
    }

    public function test_missing_header_group_only_warns_and_preserves_mdb_tables_in_both_modes(): void
    {
        $transfer = app(SynergeeTransfer::class);
        foreach ([false, true] as $simple) {
            $snapshot = SynergeeSnapshot::make();
            $snapshot['configuration']['settings']['mapping']['networks']['T-SYNTHETIC']['transformer_fields']['TransformerType'] = '100 KVA';
            $snapshot['template']['metadata']['equipment_references']['transformers'] = ['100 KVA'];
            $snapshot['configuration']['settings']['simple_mdb_generation'] = $simple;
            $baseline = $transfer->inspect(SynergeeSnapshot::package($snapshot));
            $this->assertSame([], $baseline['issues'], json_encode($baseline['issues']));
            $expectedTables = $baseline['payload']['tables'];
            foreach ([null, '', '   ', 3] as $group) {
                $snapshot['transformers'][0]['header']['team_group'] = $group;
                $package = $transfer->read(json_encode(SynergeeSnapshot::package($snapshot), JSON_THROW_ON_ERROR));
                $report = $transfer->inspect($package);

                $this->assertSame([], $report['issues'], json_encode($report['issues']));
                $warnings = array_values(array_filter($report['warnings'], fn ($warning) => ($warning['code'] ?? null) === 'incomplete_transformer_header'));
                $this->assertCount(1, $warnings);
                $this->assertSame(1, $warnings[0]['transformer_id']);
                $this->assertStringContainsString('MDB generation can continue', $warnings[0]['message']);
                $this->assertSame($expectedTables, $report['payload']['tables']);
                $this->assertSame($group, $report['package']['snapshot']['transformers'][0]['header']['team_group']);
            }

            $snapshot['transformers'][0]['header']['feeder_name'] = '';
            $report = $transfer->inspect(SynergeeSnapshot::package($snapshot));
            $this->assertContains('incomplete_transformer_header', array_column($report['issues'], 'code'));
            $this->assertNull($report['payload']);

            $snapshot['transformers'][0]['entry_rows'] = array_map(function ($row) {
                $row += ['transformer_id' => 1, 'section_id' => 1, 'gpx_source_id' => 1, 'source_pdf_id' => 2, 'source_page' => 1, 'source_row' => '1', 'original_entry' => []];
                $row['identity_version'] = 2;
                $row['group_number'] = '';

                return $row;
            }, DataEntrySnapshot::make()['transformers'][0]['entry_rows']);
            $validation = app(\App\Services\Mdb\NetworkValidator::class)->validate($snapshot);
            $this->assertContains('invalid_survey_identifier', array_column($validation['errors'], 'code'));
        }
    }

    public function test_simple_production_export_accepts_the_active_system_schema_template(): void
    {
        $batch = $this->productionBatch(true);
        $transfer = app(SynergeeTransfer::class);
        $package = $transfer->export($batch, 1);
        $read = $transfer->read(json_encode($package, JSON_THROW_ON_ERROR));
        $this->assertTrue($read['snapshot']['configuration']['settings']['simple_mdb_generation']);
        $this->assertNull($read['snapshot']['template']['approved_by']);
        $this->assertTrue($read['snapshot']['template']['metadata']['system_reference_schema']);
    }

    public function test_production_enforces_its_own_frozen_integrity_check(): void
    {
        $batch = $this->productionBatch();
        $this->mock(ExportService::class)->shouldReceive('assertApprovedSnapshot')->andReturnUsing(fn ($locked) => $locked->approvedRevision);
        $snapshot = $batch->approvedRevision->snapshot;
        $snapshot['transformers'][0]['code'] = 'CORRUPTED';
        DB::table('mdb_workflow_revisions')->where('id', $batch->approved_revision_id)->update(['snapshot' => json_encode($snapshot)]);
        $this->getJson(route('mdb-workflow.synergee-json.download', [$batch, 'revision_sha256' => $batch->approvedRevision->sha256]))
            ->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_portable_snapshot_maps_coordinates_elevation_lengths_and_explicit_loads_without_database_import(): void
    {
        $transfer = app(SynergeeTransfer::class);
        $package = $transfer->read(json_encode(SynergeeSnapshot::package(), JSON_PRESERVE_ZERO_FRACTION));
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $report = $transfer->inspect($package, SynergeeSnapshot::gpx());
        $this->assertSame([], $report['issues'], json_encode($report['issues']));
        $this->assertCount(3, $report['payload']['tables']['InstSection']);
        $this->assertCount(4, $report['payload']['tables']['Node']);
        $this->assertSame(3.0, $report['payload']['tables']['Loads'][0]['Phase1Customers']);
        $this->assertSame(2.4, $report['payload']['tables']['Loads'][0]['Phase1Kw']);
        $this->assertSame('elevation_adjusted', $report['payload']['provenance'][0]['elevation_status']);
        $this->assertSame(0, $package['snapshot']['waypoints'][0]['elevation']);
        $this->assertSame('001', $package['snapshot']['waypoints'][0]['name']);
        $this->assertSame([], $writes);
    }

    public function test_local_json_generation_uses_first_e_for_both_first_pair_nodes(): void
    {
        $snapshot = SynergeeSnapshot::make();
        $transformer = &$snapshot['transformers'][0];
        $transformer['header'] += ['division' => 'Division', 'subdivision' => 'Subdivision', 'subdivision_code' => 'SD', 'service_category' => 'General Duty'];
        $row = ['transformer_id' => 1, 'section_id' => 1, 'pair_number' => 1, 'manually_verified' => true,
            'group_number' => '01', 'row_date' => '2026-10-09', 'source_pdf_id' => 2, 'source_page' => 1, 'source_row' => '1',
            'conductors' => ['R' => 'DOG', 'Y' => '', 'B' => '', 'N' => 'DOG'], 'equipment_type' => 'pole',
            'pole_class' => 'concrete', 'pole_height' => 36, 'pole_height_unit' => 'ft', 'consumers' => [], 'pv_details' => []];
        $transformer['entry_rows'] = [
            $row + ['id' => 11, 'designation' => 'S', 'waypoint_reference' => '999', 'gpx_source_id' => null],
            $row + ['id' => 12, 'designation' => 'E', 'waypoint_reference' => '001', 'gpx_source_id' => 1],
        ];
        $transformer['sections'][0]['start_reference'] = '999';
        $transformer['sections'][0]['start_waypoint_id'] = null;
        $transformer['sections'][0]['start_source_file_id'] = null;
        $transformer['sections'][0]['end_reference'] = '001';
        $transformer['sections'][0]['end_waypoint_id'] = 1;
        $transformer['sections'][0]['original_entry']['start_coordinate_source'] = 'kmz';
        unset($transformer);
        $transfer = app(SynergeeTransfer::class);
        $package = $transfer->read(json_encode(SynergeeSnapshot::package($snapshot), JSON_PRESERVE_ZERO_FRACTION));
        $before = $package;
        $report = $transfer->inspect($package, SynergeeSnapshot::gpx());
        $this->assertSame([], $report['issues'], json_encode($report['issues']));
        $nodes = array_column($report['payload']['tables']['Node'], null, 'Description');
        $this->assertSame($nodes['001']['X'], $nodes['999']['X']);
        $this->assertSame($nodes['001']['Y'], $nodes['999']['Y']);
        $this->assertNotSame($nodes['001']['NodeId'], $nodes['999']['NodeId']);
        $this->assertSame(0.0, $report['payload']['tables']['InstSection'][2]['SectionLength_MUL']);
        $this->assertSame($before, $package);
    }

    public function test_local_json_generation_preserves_registered_span_evidence_with_mdb_node_placement(): void
    {
        $snapshot = SynergeeSnapshot::make();
        $transformer = &$snapshot['transformers'][0];
        $transformer['header'] += ['division' => 'Division', 'subdivision' => 'Subdivision', 'subdivision_code' => 'SD', 'service_category' => 'General Duty',
            'registered_transformer_id' => 77, 'starting_pole_coordinates' => ['version' => 1, 'source' => 'registered_transformer',
                'registered_transformer_id' => 77, 'latitude' => 31.6999, 'longitude' => 73.4999, 'elevation' => 5]];
        $row = ['transformer_id' => 1, 'section_id' => 1, 'pair_number' => 1, 'manually_verified' => true,
            'group_number' => '01', 'row_date' => '2026-10-09', 'source_pdf_id' => 2, 'source_page' => 1, 'source_row' => '1',
            'conductors' => ['R' => 'DOG', 'Y' => '', 'B' => '', 'N' => 'DOG'], 'equipment_type' => 'pole',
            'pole_class' => 'concrete', 'pole_height' => 36, 'pole_height_unit' => 'ft', 'consumers' => [], 'pv_details' => []];
        $transformer['entry_rows'] = [
            $row + ['id' => 11, 'designation' => 'S', 'waypoint_reference' => '999', 'gpx_source_id' => null],
            $row + ['id' => 12, 'designation' => 'E', 'waypoint_reference' => '001', 'gpx_source_id' => 1],
        ];
        $transformer['sections'][0]['start_reference'] = '999';
        $transformer['sections'][0]['start_waypoint_id'] = null;
        $transformer['sections'][0]['start_source_file_id'] = null;
        $transformer['sections'][0]['end_reference'] = '001';
        $transformer['sections'][0]['end_waypoint_id'] = 1;
        $registered = $transformer['header']['starting_pole_coordinates'];
        unset($transformer);
        $transfer = app(SynergeeTransfer::class);
        $package = $transfer->read(json_encode(SynergeeSnapshot::package($snapshot), JSON_PRESERVE_ZERO_FRACTION));
        $before = $package;
        $report = $transfer->inspect($package, SynergeeSnapshot::gpx());
        $this->assertSame([], $report['issues'], json_encode($report['issues']));
        $nodes = array_column($report['payload']['tables']['Node'], null, 'Description');
        $projected = app(ProjectionService::class)->projectMany([$registered], 32643)[0];
        $this->assertEqualsWithDelta($projected['x'], $nodes['999']['X'], 0.001);
        $this->assertEqualsWithDelta($projected['y'], $nodes['999']['Y'], 0.001);
        $this->assertNotSame($nodes['001']['X'], $nodes['999']['X']);
        $this->assertNotSame($nodes['001']['Y'], $nodes['999']['Y']);
        $this->assertGreaterThan(0, $report['payload']['tables']['InstSection'][2]['SectionLength_MUL']);
        $this->assertStringContainsString('captured registered transformer coordinates', json_encode($report['warnings']));
        $this->assertSame($before, $package);
        $this->assertSame($report['payload'], $transfer->inspect($package, SynergeeSnapshot::gpx())['payload']);
        foreach ($snapshot['transformers'][0]['entry_rows'] as &$entry) {
            $entry['identity_version'] = 2;
            $entry['composite_identifier'] = '01091026'.$entry['waypoint_reference'];
        }
        unset($entry);
        $snapshot['transformers'][0]['header']['feeder_identifier'] = '407';
        $snapshot['transformers'][0]['sections'][0]['conductors'] += ['Y' => '', 'B' => ''];
        $snapshot['transformers'][0]['sections'][0]['original_entry']['start_survey_identifier'] = '01091026999';
        $snapshot['transformers'][0]['sections'][0]['original_entry']['end_survey_identifier'] = '01091026001';
        $identified = $transfer->read(json_encode(SynergeeSnapshot::package($snapshot), JSON_PRESERVE_ZERO_FRACTION));
        $identifiedReport = $transfer->inspect($identified, SynergeeSnapshot::gpx());
        $this->assertSame([], $identifiedReport['issues'], json_encode($identifiedReport['issues']));
        $identifiedNodes = array_column($identifiedReport['payload']['tables']['Node'], null, 'Description');
        $this->assertEqualsWithDelta($identifiedNodes['01091026001']['X'] - 0.02, $identifiedNodes['01091026999']['X'], 0.000001);
        $this->assertEqualsWithDelta($identifiedNodes['01091026001']['Y'] - 0.02, $identifiedNodes['01091026999']['Y'], 0.000001);
        $this->assertSame('91026999', $identifiedNodes['01091026999']['NodeId']);
        $this->assertGreaterThan(0, $identifiedReport['payload']['tables']['InstSection'][2]['SectionLength_MUL']);
        $this->assertNotSame($identifiedNodes['01091026001']['X'], $identifiedNodes['01091026999']['X']);
    }

    public function test_missing_coordinates_unapproved_settings_and_unmapped_pv_block_generation(): void
    {
        $snapshot = SynergeeSnapshot::make();
        $snapshot['transformers'][0]['source_waypoint_id'] = null;
        $snapshot['configuration']['approved_by'] = null;
        $snapshot['transformers'][0]['pv_records'] = [['reference' => 'PV-test', 'installed_capacity_kw' => 5,
            'original_entry' => ['manually_verified' => true, 'source_pdf_id' => 2, 'source_page' => 1, 'source_row' => '1']]];
        $report = app(SynergeeTransfer::class)->inspect(SynergeeSnapshot::package($snapshot));
        $codes = array_column($report['issues'], 'code');
        $this->assertContains('missing_transformer_source', $codes);
        $this->assertContains('unapproved_settings', $codes);
        $this->assertContains('pv_model_unmapped', $codes);
        $this->assertNull($report['payload']);
    }

    public function test_simple_mode_keeps_missing_engineering_as_warnings_in_offline_conversion(): void
    {
        $snapshot = SynergeeSnapshot::make();
        $snapshot['configuration']['settings']['simple_mdb_generation'] = true;
        $snapshot['configuration']['settings']['frequency_hz'] = null;
        $snapshot['configuration']['settings']['conductor_library_revision'] = null;
        $snapshot['configuration']['settings']['transformer_library_revision'] = null;
        $snapshot['configuration']['approved_by'] = null;
        $snapshot['configuration']['approved_at'] = null;
        $snapshot['template']['approved_by'] = null;
        $snapshot['template']['approved_at'] = null;
        $snapshot['template']['metadata']['system_reference_schema'] = true;
        $report = app(SynergeeTransfer::class)->inspect(SynergeeSnapshot::package($snapshot));
        $this->assertSame([], $report['issues']);
        $this->assertContains('missing_electrical_setting', array_column($report['warnings'], 'code'));
        $this->assertTrue($report['payload']['settings']['simple_mdb_generation']);
        $snapshot['transformers'][0]['source_waypoint_id'] = null;
        $report = app(SynergeeTransfer::class)->inspect(SynergeeSnapshot::package($snapshot));
        $this->assertContains('missing_transformer_source', array_column($report['issues'], 'code'));
        $this->assertNull($report['payload']);
    }

    public function test_individual_scope_does_not_export_another_transformers_network_or_ignore_its_own_unverified_section(): void
    {
        $snapshot = SynergeeSnapshot::make();
        $other = $snapshot['transformers'][0];
        $other['id'] = 2;
        $other['code'] = 'OTHER-TRANSFORMER';
        $other['sections'] = [];
        $snapshot['transformers'][] = $other;
        $report = app(SynergeeTransfer::class)->inspect(SynergeeSnapshot::package($snapshot));
        $this->assertSame([], $report['issues']);
        $this->assertCount(1, $report['payload']['tables']['InstPrimaryTransformers']);
        $this->assertSame('T-SYNTHETIC', $report['payload']['tables']['InstPrimaryTransformers'][0]['UniqueDeviceId']);
        $snapshot['transformers'][0]['sections'][0]['original_entry']['manually_verified'] = false;
        $report = app(SynergeeTransfer::class)->inspect(SynergeeSnapshot::package($snapshot));
        $this->assertContains('unverified_survey_row', array_column($report['issues'], 'code'));
        $this->assertNull($report['payload']);
    }

    public function test_wrong_gpx_and_invalid_packages_are_rejected(): void
    {
        $transfer = app(SynergeeTransfer::class);
        $original = SynergeeSnapshot::package();
        foreach (['malformed', 'version', 'checksum', 'revision', 'template', 'scope'] as $case) {
            $package = $original;
            if ($case === 'version') {
                $package['version'] = 99;
            }
            if ($case === 'checksum') {
                $package['sha256'] = str_repeat('0', 64);
            }
            if ($case === 'revision') {
                $package['snapshot']['waypoints'][0]['elevation'] = 12;
            }
            if ($case === 'template') {
                $package['template_base64'] = base64_encode(str_repeat('x', 4096));
            }
            if ($case === 'scope') {
                $package['scope']['transformer_id'] = 999;
            }
            if (in_array($case, ['revision', 'template', 'scope'])) {
                unset($package['sha256']);
                $package['sha256'] = app(SnapshotService::class)->hash($package);
            }
            try {
                $transfer->read($case === 'malformed' ? '{invalid' : json_encode($package));
                $this->fail('Invalid package accepted: '.$case);
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('file', $exception->errors());
            }
        }
        $this->expectException(ValidationException::class);
        $transfer->inspect($original, str_replace('73.5', '72.5', SynergeeSnapshot::gpx()));
    }

    public function test_local_routes_preview_missing_inputs_and_deny_unauthorized_users(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows-only local UI');
        }
        config(['mdb_workflow.offline_enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        $this->get(route('mdb-workflow.offline-synergee.index'))->assertOk()->assertSee('JSON to SynerGEE');
        $snapshot = SynergeeSnapshot::make();
        $snapshot['configuration']['approved_by'] = null;
        $file = UploadedFile::fake()->createWithContent('synergee.json', json_encode(SynergeeSnapshot::package($snapshot)));
        $this->post(route('mdb-workflow.offline-synergee.preview'), ['file' => $file])->assertOk()->assertSee('require engineering approval')->assertDontSee('Generate and download SynerGEE MDB');
        $snapshot['configuration']['settings']['simple_mdb_generation'] = true;
        $snapshot['configuration']['settings']['conductor_library_revision'] = null;
        $file = UploadedFile::fake()->createWithContent('simple-synergee.json', json_encode(SynergeeSnapshot::package($snapshot)));
        $this->post(route('mdb-workflow.offline-synergee.preview'), ['file' => $file])->assertOk()
            ->assertSee('ON — Simple MDB Generation')
            ->assertSee('Non-blocking review notes')
            ->assertSee('Generate and download SynerGEE MDB')
            ->assertDontSee('Mandatory corrections — resolve');
        $this->actingAs(User::factory()->create(['role' => UserRole::Surveyor]));
        $this->get(route('mdb-workflow.offline-synergee.index'))->assertForbidden();
        $this->post(route('mdb-workflow.offline-synergee.download'))->assertForbidden();
    }

    public function test_missing_or_mismatched_transformer_type_blocks_25_kva_mdb_until_the_mapping_is_corrected(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows-only local UI');
        }
        config(['mdb_workflow.offline_enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        $snapshot = SynergeeSnapshot::make();
        $snapshot['transformers'][0]['capacity_kva'] = 25;
        $snapshot['configuration']['revision'] = 3;
        $snapshot['configuration']['settings']['simple_mdb_generation'] = true;
        $snapshot['configuration']['settings']['engineering'] = ['transformer_types' => []];
        unset($snapshot['configuration']['settings']['mapping']['networks']['T-SYNTHETIC']['transformer_fields']['TransformerType']);
        $oldJson = json_encode(SynergeeSnapshot::package($snapshot));
        $this->post(route('mdb-workflow.offline-synergee.preview'), [
            'file' => UploadedFile::fake()->createWithContent('old.json', $oldJson),
        ])->assertOk()->assertSee('T-SYNTHETIC (25 kVA): TransformerType is required')
            ->assertSee('verify and export again')->assertDontSee('Generate and download SynerGEE MDB');
        $this->post(route('mdb-workflow.offline-synergee.download'), ['package' => $oldJson])
            ->assertRedirect(route('mdb-workflow.offline-synergee.index'))->assertSessionHasErrors('file');

        $snapshot['configuration']['settings']['engineering']['transformer_types'] = ['25' => '100 KVA'];
        $wrongJson = json_encode(SynergeeSnapshot::package($snapshot));
        $this->post(route('mdb-workflow.offline-synergee.preview'), [
            'file' => UploadedFile::fake()->createWithContent('wrong.json', $wrongJson),
        ])->assertOk()->assertSee('TransformerType 100 KVA does not match')
            ->assertDontSee('Generate and download SynerGEE MDB');

        $snapshot['configuration']['revision'] = 4;
        $snapshot['configuration']['settings']['engineering']['transformer_types'] = ['25' => '25 KVA'];
        $response = $this->post(route('mdb-workflow.offline-synergee.preview'), [
            'file' => UploadedFile::fake()->createWithContent('fresh.json', json_encode(SynergeeSnapshot::package($snapshot))),
        ])->assertOk()->assertSee('25 KVA')->assertSee('Generate and download SynerGEE MDB');
        $this->assertSame('25 KVA', $response->viewData('payload')['tables']['InstPrimaryTransformers'][0]['TransformerType']);
        $check = collect($response->viewData('modelReadiness')['checks'])->firstWhere('label', 'Transformer equipment type');
        $this->assertSame(1, $check['complete']);
        $this->assertSame(0, $check['missing']);
        $oldReport = app(SynergeeTransfer::class)->inspect(app(SynergeeTransfer::class)->read($oldJson));
        $this->assertNull($oldReport['payload']);
    }

    public function test_genuine_mdb_is_written_and_read_back_without_any_local_approved_survey(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || ! is_file(AccessPowerShell::defaultPath())) {
            $this->markTestSkipped('Requires Windows DAO');
        }
        Storage::fake('local');
        config(['mdb_workflow.export.powershell' => AccessPowerShell::defaultPath()]);
        $snapshot = SynergeeSnapshot::make();
        $snapshot['transformers'][0]['capacity_kva'] = 25;
        $snapshot['configuration']['settings']['simple_mdb_generation'] = true;
        $snapshot['configuration']['settings']['engineering']['transformer_types'] = ['25' => '25 KVA'];
        $path = app(SynergeeTransfer::class)->generate(SynergeeSnapshot::package($snapshot));
        try {
            $this->assertFileExists($path);
            $this->assertGreaterThan(4096, filesize($path));
            $this->assertDatabaseCount('mdb_workflow_batches', 0);
            $this->assertDatabaseCount('mdb_workflow_revisions', 0);
            $this->assertCount(1, Storage::disk('local')->allFiles('synergee-offline'));
        } finally {
            unlink($path);
        }
    }

    public function test_recorded_phase_counts_export_to_a_genuine_mdb_with_verified_values(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || ! is_file(AccessPowerShell::defaultPath())) {
            $this->markTestSkipped('Requires Windows DAO');
        }
        Storage::fake('local');
        config(['mdb_workflow.export.powershell' => AccessPowerShell::defaultPath()]);
        $snapshot = SynergeeSnapshot::make();
        $snapshot['configuration']['revision'] = 1;
        $snapshot['configuration']['settings']['engineering'] = ['configuration_id' => 'POLE', 'transformer_types' => ['100' => '100KVA']];
        $snapshot['configuration']['load_assumptions'] = ['mode' => 'category_rates', 'single_phase_allocation' => 'recorded_or_equal', 'evidence' => 'Synthetic verified R/Y/B counts'];
        $section = &$snapshot['transformers'][0]['sections'][0];
        $section['phases'] = ['R', 'Y', 'B', 'N'];
        $section['conductors'] = ['R' => 'DOG', 'Y' => 'DOG', 'B' => 'DOG', 'N' => 'DOG'];
        $section['consumers'][0]['count'] = 10;
        $section['consumers'][0]['demand'] = null;
        $section['original_entry']['entry_rows'] = [['consumers' => ['rs' => 10], 'consumer_phases' => ['rs' => ['R' => 8, 'Y' => 1, 'B' => 1]]]];
        unset($section);
        $snapshot = app(EngineeringConfiguration::class)->apply($snapshot);
        $package = SynergeeSnapshot::package($snapshot);
        $transfer = app(SynergeeTransfer::class);
        $inspection = $transfer->inspect($package);
        $this->assertSame([], $inspection['issues']);
        $this->assertSame(16.0, $inspection['payload']['tables']['Loads'][0]['Phase1Kva']);
        $path = $transfer->generate($package);
        try {
            $this->assertFileExists($path);
            $this->assertGreaterThan(4096, filesize($path));
        } finally {
            unlink($path);
        }
    }

    public function test_generator_rechecks_package_integrity_instead_of_trusting_preview(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows-only generator');
        }
        $package = SynergeeSnapshot::package();
        $package['snapshot']['transformers'][0]['capacity_kva'] = 200;
        $this->expectException(ValidationException::class);
        app(SynergeeTransfer::class)->generate($package);
    }

    public function test_failed_download_does_not_flash_embedded_mdb_package_into_session(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows-only local UI');
        }
        config(['mdb_workflow.offline_enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        $package = json_encode(SynergeeSnapshot::package(), JSON_THROW_ON_ERROR);
        $this->mock(SynergeeTransfer::class, function ($mock) {
            $mock->shouldReceive('read')->once()->andReturn([]);
            $mock->shouldReceive('generate')->once()->andThrow(ValidationException::withMessages(['file' => 'MDB writer test failure.']));
        });
        $this->post(route('mdb-workflow.offline-synergee.download'), ['package' => $package])
            ->assertRedirect(route('mdb-workflow.offline-synergee.index'))
            ->assertSessionHasErrors('file')
            ->assertSessionMissing('_old_input.package');
        $this->assertLessThan(10000, strlen(serialize(session()->all())));
    }

    public function test_pdf_pairs_and_pv_cannot_be_silently_left_out_of_the_engineering_network(): void
    {
        $snapshot = SynergeeSnapshot::make();
        $rows = DataEntrySnapshot::make()['transformers'][0]['entry_rows'];
        foreach ($rows as $index => &$row) {
            $row += ['transformer_id' => 1, 'section_id' => 1, 'gpx_source_id' => 1, 'source_pdf_id' => 2, 'source_page' => 1, 'source_row' => (string) ($index + 1), 'original_entry' => []];
            $row['conductors'] = ['R' => 'DOG', 'Y' => '', 'B' => '', 'N' => 'DOG'];
            $row['consumers'] = array_fill_keys(['rs', 'rl', 'sc', 'lc', 'si', 'li', 'pb', 'ag', 'st', 'pv'], 0);
            $row['consumers']['rs'] = $index ? 3 : 0;
            $row['pv_details'] = [];
        }
        unset($row);
        $snapshot['transformers'][0]['entry_rows'] = $rows;
        $snapshot['transformers'][0]['header']['feeder_identifier'] = '407';
        $snapshot['transformers'][0]['header'] += ['division' => 'D', 'subdivision' => 'SD', 'subdivision_code' => '01', 'service_category' => 'General Duty'];
        $snapshot['configuration']['settings']['mapping']['networks']['T-SYNTHETIC']['source_sections'][1]['to'] = 'wp:2';
        $transfer = app(SynergeeTransfer::class);
        $report = $transfer->inspect(SynergeeSnapshot::package($snapshot));
        $this->assertSame([], $report['issues'], json_encode($report['issues']));
        $snapshot['transformers'][0]['entry_rows'][0]['section_id'] = null;
        $snapshot['transformers'][0]['entry_rows'][0]['pv_details'] = [['reference' => 'PV-missing', 'installed_capacity_kw' => 5]];
        $report = $transfer->inspect(SynergeeSnapshot::package($snapshot));
        $this->assertContains('unmapped_pdf_pair', array_column($report['issues'], 'code'));
        $this->assertContains('unmapped_pdf_pv', array_column($report['issues'], 'code'));
        $this->assertNull($report['payload']);
    }
}
