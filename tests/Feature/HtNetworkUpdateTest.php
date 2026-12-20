<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Circle;
use App\Models\Division;
use App\Models\Feeder;
use App\Models\FeederAssignment;
use App\Models\FieldSurvey;
use App\Models\GridStation;
use App\Models\HtNetworkUpdate;
use App\Models\Mdb\SurveyBatch;
use App\Models\MobileDeviceToken;
use App\Models\Organization;
use App\Models\Project;
use App\Models\SubDivision;
use App\Models\SurveyTeam;
use App\Models\TransformerKmzImport;
use App\Models\User;
use App\Services\HtKmzService;
use App\Services\HtNetworkWorkflow;
use App\Services\TransformerKmzImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HtNetworkUpdateTest extends TestCase
{
    use RefreshDatabase;

    private User $leader;

    private User $admin;

    private Organization $organization;

    private Project $project;

    private SurveyTeam $team;

    private Feeder $feeder;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->organization = Organization::create(['name' => 'Survey Organization', 'type' => 'internal', 'status' => 'active']);
        $this->leader = User::factory()->create(['organization_id' => $this->organization->id, 'role' => UserRole::MobileSurveyUser]);
        $this->admin = User::factory()->create(['organization_id' => $this->organization->id, 'role' => UserRole::SuperAdmin]);
        $this->project = Project::create(['code' => 'FIELD', 'name' => 'Field project', 'timezone' => 'Asia/Karachi', 'status' => 'active']);
        $circle = Circle::create(['project_id' => $this->project->id, 'code' => 'C', 'name' => 'Circle']);
        $division = Division::create(['project_id' => $this->project->id, 'circle_id' => $circle->id, 'code' => 'D', 'name' => 'Division']);
        $subDivision = SubDivision::create(['project_id' => $this->project->id, 'division_id' => $division->id, 'code' => 'SD', 'name' => 'Sub division']);
        $grid = GridStation::create(['project_id' => $this->project->id, 'sub_division_id' => $subDivision->id, 'code' => 'G', 'name' => 'Substation']);
        $this->feeder = Feeder::create(['project_id' => $this->project->id, 'circle_id' => $circle->id, 'division_id' => $division->id, 'sub_division_id' => $subDivision->id, 'grid_station_id' => $grid->id, 'feeder_code' => '0012', 'feeder_name' => 'Assigned feeder', 'total_transformers' => 0, 'baseline_pending' => true, 'status' => 'active']);
        $this->team = SurveyTeam::create(['project_id' => $this->project->id, 'code' => 'ST', 'name' => 'Survey Team 01', 'status' => 'active']);
        $this->team->members()->attach($this->leader->id, ['is_leader' => true]);
        FeederAssignment::create(['feeder_id' => $this->feeder->id, 'survey_team_id' => $this->team->id, 'assigned_by' => $this->admin->id, 'start_date' => today()->subDay(), 'status' => 'active']);
        $this->token = $this->tokenFor($this->leader);
        $this->withHeader('Authorization', 'Bearer '.$this->token);
    }

    private function tokenFor(User $user): string
    {
        $plain = bin2hex(random_bytes(64));
        MobileDeviceToken::create(['user_id' => $user->id, 'device_name' => 'Test phone', 'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addDays(30)]);

        return $plain;
    }

    private function payload(string $status = 'submitted'): array
    {
        $startId = (string) Str::uuid();
        $endId = (string) Str::uuid();

        return [
            'client_uuid' => (string) Str::uuid(), 'base_revision' => 0,
            'survey_team_id' => $this->team->id, 'feeder_id' => $this->feeder->id,
            'transformer_id' => null, 'transformer_code' => 'B2308',
            'survey_date' => today()->toDateString(), 'status' => $status,
            'header' => ['substation' => 'Substation', 'capacity_kva' => 50, 'inspectors' => 'Field inspector', 'location' => 'Street 1', 'mounting' => 'D.Pole', 'duty' => 'General Duty'],
            'rows' => [['row_id' => $startId, 'se' => 'S', 'group' => '01', 'date' => today()->toDateString(), 'gps_waypoint' => '0008', 'phase' => '3', 'conductor_r' => 'A', 'equipment_type' => 'TR', 'pole_class' => 'PCO', 'pole_height_ft' => 36, 'consumers' => ['rs' => 5, 'lc' => 1], 'intersection' => true],
                ['row_id' => $endId, 'se' => 'E', 'group' => '01', 'date' => today()->toDateString(), 'gps_waypoint' => '0009', 'phase' => 'R', 'conductor_r' => 'A', 'equipment_type' => 'TR', 'pole_class' => 'PCO', 'pole_height_ft' => 0]],
            'solar' => [['row_id' => $startId, 'consumer_reference' => '0000123', 'installed_pv_kw' => 5.5, 'remarks' => 'Rooftop']], 'remarks' => 'Field visit',
        ];
    }

    private function htPayload(): array
    {
        return ['client_uuid' => (string) Str::uuid(), 'base_revision' => 0,
            'survey_team_id' => $this->team->id, 'feeder_id' => $this->feeder->id,
            'transformer_code' => 'NEW-001', 'kind' => 'ht_extension', 'capacity_kva' => 100,
            'make' => 'PEL', 'location' => 'New street', 'mounting' => 'D.Pole', 'phase' => 'R-Y-B',
            'upstream_feature_id' => 'ht-line', 'baseline_sha256' => $this->baseline()->file_sha256,
            'upstream_reference' => 'Existing HT junction J1', 'observed_on' => today()->toDateString(),
            'nodes' => [['waypoint' => 'J1', 'latitude' => 34, 'longitude' => 73],
                ['waypoint' => 'TR1', 'latitude' => 34.001, 'longitude' => 73.001, 'conductor_r' => 'RABBIT', 'conductor_y' => 'RABBIT', 'conductor_b' => 'RABBIT']],
            'remarks' => 'New extension beyond existing HT junction; connection confirmed in field',
            'photos' => [base64_encode(UploadedFile::fake()->image('ht.jpg', 10, 10)->get())]];
    }

    private function baseline(): TransformerKmzImport
    {
        $existing = TransformerKmzImport::where('feeder_id', $this->feeder->id)->first();
        if ($existing) {
            return $existing;
        }
        $xml = '<?xml version="1.0"?><kml xmlns="http://www.opengis.net/kml/2.2"><Document><Style id="existing-style"><LineStyle><color>ff0000ff</color></LineStyle></Style><Folder><name>Original client assets</name><Placemark id="old-transformer"><styleUrl>#existing-style</styleUrl><description><![CDATA[<table><tr><td>Feeder</td><td>FEEDER</td></tr><tr><td>Equipment Type</td><td>Transformer</td></tr><tr><td>Equipment Number</td><td>OLD-001</td></tr><tr><td>Equipment Size</td><td>50</td></tr><tr><td>Equipment Make</td><td>OLD-MAKE</td></tr><tr><td>GPS Waypoint Number</td><td>OLD</td></tr><tr><td>Line Voltage</td><td>11kV</td></tr><tr><td>Transformer_Picture_Path</td><td>Z:/old.jpg</td></tr></table>]]></description><Point><coordinates>73,34,0</coordinates></Point></Placemark><Placemark id="ht-line"><styleUrl>#existing-style</styleUrl><description><![CDATA[<table><tr><td>Line Voltage</td><td>11kV</td></tr><tr><td>Section ID</td><td>J1</td></tr><tr><td>Line Type</td><td>Primary</td></tr><tr><td>Conductor Size Phase R</td><td>DOG</td></tr><tr><td>Start X</td><td>12345</td></tr><tr><td>shape_Length</td><td>100</td></tr></table>]]></description><LineString><coordinates>73,34,0 73.0005,34.0005,0</coordinates></LineString></Placemark></Folder></Document></kml>';
        $path = 'ht-baseline.kmz';
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($path), \ZipArchive::CREATE);
        $zip->addFromString('doc.kml', $xml);
        $zip->addFromString('files/icon.png', 'original-icon-bytes');
        $zip->close();

        return TransformerKmzImport::create(['feeder_id' => $this->feeder->id, 'imported_by' => $this->admin->id,
            'file_name' => 'client.kmz', 'stored_path' => $path, 'status' => 'completed',
            'file_sha256' => hash_file('sha256', Storage::disk('local')->path($path))]);
    }

    private function verify(HtNetworkUpdate $update, array $overrides = []): HtNetworkUpdate
    {
        return app(HtNetworkWorkflow::class)->review($this->admin, $update, $overrides + ['revision' => $update->revision,
            'decision' => 'verified', 'review_note' => 'Route, coordinates and upstream connection checked', 'nodes' => $update->payload['nodes']]);
    }

    public function test_web_transformer_only_and_multiple_pole_updates_export_the_correct_assets(): void
    {
        $baseline = $this->baseline();
        $originalHash = hash_file('sha256', Storage::disk('local')->path($baseline->stored_path));
        $reviewer = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $this->actingAs($this->admin)->get(route('ht-updates.create', ['feeder_id' => $this->feeder->id]))
            ->assertOk()->assertSee('Transformer only')->assertSee('New poles, then transformer')
            ->assertSee('Save & Add Next')->assertSee('Submit for verification');

        foreach (['missing_transformer', 'ht_extension'] as $kind) {
            $this->actingAs($this->admin);
            $data = $this->htPayload();
            unset($data['photos']);
            $data['kind'] = $kind;
            $data['transformer_code'] = 'NEW-'.$kind;
            if ($kind === 'ht_extension') {
                array_splice($data['nodes'], 1, 0, [
                    ['waypoint' => 'POLE-1', 'latitude' => 34.0002, 'longitude' => 73.0002, 'pole_type' => 'PCO', 'pole_height' => 36],
                    ['waypoint' => 'POLE-2', 'latitude' => 34.0004, 'longitude' => 73.0004, 'pole_type' => 'PCO', 'pole_height' => 36],
                ]);
            } else {
                // A transformer on the existing pole may share its waypoint.
                $data['nodes'][1]['waypoint'] = $data['nodes'][0]['waypoint'];
                $data['nodes'][1]['latitude'] = 34;
                $data['nodes'][1]['longitude'] = 73;
            }
            $this->post(route('ht-updates.store'), $data)->assertRedirect();
            $update = HtNetworkUpdate::where('client_uuid', $data['client_uuid'])->firstOrFail();
            $pendingPath = app(HtKmzService::class)->export($this->feeder);
            $zip = new \ZipArchive;
            $zip->open($pendingPath);
            $this->assertStringNotContainsString('field-'.$update->client_uuid, $zip->getFromName('doc.kml'));
            $zip->close();
            unlink($pendingPath);

            $this->actingAs($reviewer)->post(route('ht-updates.review', $update), [
                'revision' => 1, 'decision' => 'verified', 'connection_confirmed' => 1,
                'review_note' => 'Checked route and HT connection', 'nodes' => $data['nodes'],
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('verified', $update->fresh()->status);
            $this->get(route('ht-updates.show', $update))->assertOk()->assertSee('Download updated HT feeder KMZ');
            $path = app(HtKmzService::class)->export($this->feeder);
            $zip->open($path);
            $doc = new \DOMDocument;
            $this->assertTrue($doc->loadXML($zip->getFromName('doc.kml')));
            $this->assertSame('original-icon-bytes', $zip->getFromName('files/icon.png'));
            $zip->close();
            unlink($path);
            $xp = new \DOMXPath($doc);
            $prefix = 'field-'.$update->client_uuid;
            $this->assertSame($kind === 'ht_extension' ? 3 : 1, $xp->query('//*[starts-with(@id,"'.$prefix.'-p")]')->length);
            $this->assertSame($kind === 'ht_extension' ? 3 : 0, $xp->query('//*[starts-with(@id,"'.$prefix.'-l")]')->length);
            if ($kind === 'ht_extension') {
                $this->assertStringContainsString('Primary Pole', $xp->query('//*[@id="'.$prefix.'-p1"]')->item(0)->textContent);
                $this->assertStringContainsString('POLE-2', $xp->query('//*[@id="'.$prefix.'-p2"]')->item(0)->textContent);
                $this->assertSame('73.0004,34.0004,0 73.001,34.001,0', $xp->query('//*[@id="'.$prefix.'-l3"]//*[local-name()="coordinates"]')->item(0)->textContent);
            }
            $this->assertSame($originalHash, hash_file('sha256', Storage::disk('local')->path($baseline->stored_path)));
        }
    }

    public function test_web_ht_picker_lists_only_feeders_with_available_imported_kmz_files(): void
    {
        $other = $this->feeder->replicate()->fill(['feeder_code' => '0013', 'feeder_name' => 'Feeder without import']);
        $other->save();
        $inactive = $this->feeder->replicate()->fill(['feeder_code' => '0014', 'feeder_name' => 'Inactive feeder', 'status' => 'inactive']);
        $inactive->save();
        $url = route('ht-updates.create', ['feeder_id' => $this->feeder->id]);
        $this->actingAs($this->admin)->get(route('ht-updates.create'))->assertOk()
            ->assertSee('No feeders with an available imported KMZ were found for your account.')
            ->assertDontSee('Choose feeder');
        $this->get($url)->assertOk()
            ->assertDontSee('0012 - Assigned feeder')
            ->assertSee('This feeder has no completed KMZ import.')
            ->assertDontSee('Submit HT Network Update for verification');

        $import = $this->baseline();
        $import->replicate()->fill(['feeder_id' => $inactive->id])->save();
        $this->get($url)->assertOk()
            ->assertSee('0012 - Assigned feeder')
            ->assertDontSee('Feeder without import')
            ->assertDontSee('Inactive feeder')
            ->assertSee('ht-line');

        $import->update(['status' => 'failed']);
        $this->get($url)->assertOk()->assertDontSee('0012 - Assigned feeder')
            ->assertSee('This feeder has no completed KMZ import.');
        $import->update(['status' => 'completed']);

        $originalKmz = Storage::disk('local')->get($import->stored_path);
        Storage::disk('local')->put($import->stored_path, 'changed file');
        $this->get($url)->assertOk()->assertSee('0012 - Assigned feeder')
            ->assertSee('The original client KMZ checksum changed.')->assertDontSee('ht-line');
        Storage::disk('local')->delete($import->stored_path);
        $this->get($url)->assertOk()->assertDontSee('0012 - Assigned feeder')
            ->assertSee('The original client KMZ is unavailable.')->assertDontSee('ht-line');
        $this->post(route('ht-updates.store'), ['feeder_id' => $this->feeder->id])
            ->assertSessionHasErrors('feeder_id');
        $this->assertDatabaseCount('ht_network_updates', 0);

        Storage::disk('local')->put($import->stored_path, $originalKmz);
        $other->update(['feeder_name' => 'Unassigned imported feeder']);
        $import->replicate()->fill(['feeder_id' => $other->id])->save();
        $teamLeader = User::factory()->create(['organization_id' => $this->organization->id, 'role' => UserRole::SurveyTeamLeader]);
        $this->team->members()->attach($teamLeader->id, ['is_leader' => true]);
        $this->actingAs($teamLeader)->get(route('ht-updates.create', ['feeder_id' => $other->id]))
            ->assertOk()->assertSee('0012 - Assigned feeder')->assertDontSee('Unassigned imported feeder')
            ->assertSee('This feeder is unavailable to your account.');
    }

    public function test_web_ht_picker_does_not_fall_back_to_an_older_import(): void
    {
        $this->baseline();
        TransformerKmzImport::create(['feeder_id' => $this->feeder->id, 'imported_by' => $this->admin->id,
            'file_name' => 'missing.kmz', 'stored_path' => 'missing.kmz', 'status' => 'completed']);
        $this->actingAs($this->admin)->get(route('ht-updates.create', ['feeder_id' => $this->feeder->id]))
            ->assertOk()->assertDontSee('0012 - Assigned feeder')->assertDontSee('ht-line')
            ->assertSee('The original client KMZ is unavailable.');
    }

    public function test_web_uploads_ht_sources_and_makes_the_transformer_available_in_the_lt_batch_after_approval(): void
    {
        $batch = SurveyBatch::create(['project_id' => $this->project->id, 'feeder_id' => $this->feeder->id,
            'survey_team_id' => $this->team->id, 'created_by' => $this->admin->id, 'survey_date' => today(),
            'staged_workflow' => true, 'status' => 'draft', 'survey_status' => 'entry']);
        $otherFeeder = $this->feeder->replicate()->fill(['feeder_code' => 'OTH']);
        $otherFeeder->save();
        $otherBatch = $batch->replicate()->fill(['feeder_id' => $otherFeeder->id]);
        $otherBatch->save();
        $gpx = '<gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1">'
            .'<wpt lat="34.001" lon="73.002"><name>0224</name></wpt>'
            .'<wpt lat="34.010" lon="73.010"><name>0223</name></wpt>'
            .'<wpt lat="34.011" lon="73.011"><name>0223</name></wpt></gpx>';
        $pdf = "%PDF-1.7\nHT survey sheet";
        $this->actingAs($this->admin)->postJson(route('ht-updates.gpx-preview'), [
            'gps_gpx' => UploadedFile::fake()->createWithContent('survey.gpx', $gpx),
        ])->assertOk()->assertJsonPath('matches.waypoint:0224.latitude', 34.001)->assertJsonPath('matches.waypoint:0223', null);

        $data = $this->htPayload();
        unset($data['photos']);
        $data['survey_batch_id'] = $otherBatch->id;
        $data['nodes'][1] = ['waypoint' => '0223'];
        $store = route('ht-updates.store');
        $this->post($store, $data)->assertSessionHasErrors('survey_batch_id');
        $data['survey_batch_id'] = $batch->id;
        $this->assertDatabaseCount('ht_network_updates', 0);

        $data['nodes'][1]['waypoint'] = '0224';
        $this->post($store, $data + [
            'survey_pdf' => UploadedFile::fake()->createWithContent('survey.pdf', $pdf),
            'gps_gpx' => UploadedFile::fake()->createWithContent('survey.gpx', $gpx),
        ])->assertSessionHasNoErrors();
        $update = HtNetworkUpdate::where('client_uuid', $data['client_uuid'])->firstOrFail();
        $this->assertSame($batch->id, $update->payload['survey_batch_id']);
        $this->assertSame(34.001, $update->payload['nodes'][1]['latitude']);
        $this->assertSame(73.002, $update->payload['nodes'][1]['longitude']);
        $this->assertSame(34, $update->payload['nodes'][0]['latitude']);
        $this->assertArrayNotHasKey('source_files', $update->summary()['payload']);
        Storage::disk('local')->assertExists($update->payload['source_files']['pdf']['path']);
        Storage::disk('local')->assertExists($update->payload['source_files']['gpx']['path']);
        $this->get(route('ht-updates.source', [$update, 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('ht-updates.source', [$update, 'gpx']))->assertOk()->assertDownload('survey.gpx');
        $this->postJson(route('ht-updates.gpx-preview', $update))->assertOk()->assertJsonPath('matches.waypoint:0224.longitude', 73.002);
        $this->post(route('ht-updates.gpx', $update), ['revision' => $update->revision])->assertSessionHasNoErrors()
            ->assertSessionHasInput('nodes.1.latitude', 34.001);
        $outsider = User::factory()->create(['role' => UserRole::SurveyTeamLeader]);
        $this->actingAs($outsider)->get(route('ht-updates.source', [$update, 'pdf']))->assertNotFound();

        $this->actingAs($this->admin)->getJson(route('mdb-workflow.entry.data', $batch))->assertOk()->assertJsonCount(0, 'registered_transformers');
        $this->post(route('ht-updates.review', $update), ['revision' => $update->revision, 'decision' => 'verified',
            'review_note' => 'Checked the HT route against the source files.', 'connection_confirmed' => 1, 'nodes' => $update->payload['nodes']])
            ->assertSessionHasNoErrors();
        $this->get(route('ht-updates.show', $update))->assertOk()->assertSee('Open LT Batch #'.$batch->id);
        $this->getJson(route('mdb-workflow.entry.data', $batch))->assertOk()
            ->assertJsonPath('registered_transformers.0.code', $update->transformer_code)
            ->assertJsonPath('registered_transformers.0.ht_approved', true);
        $this->getJson(route('mdb-workflow.entry.data', $otherBatch))->assertOk()->assertJsonCount(0, 'registered_transformers');
    }

    public function test_web_minimal_ht_update_verifies_on_correct_feeder_and_keeps_optional_rating_unknown(): void
    {
        $this->baseline();
        $this->actingAs($this->admin)->get(route('ht-updates.create', ['feeder_id' => $this->feeder->id]))
            ->assertOk()->assertSee('HT Network Update - 11 kV feeder')->assertSee('ht-line');
        $data = ['client_uuid' => (string) Str::uuid(), 'base_revision' => 0,
            'feeder_id' => $this->feeder->id, 'survey_team_id' => $this->team->id,
            'transformer_code' => 'WEB-HT-001', 'kind' => 'missing_transformer',
            'upstream_feature_id' => 'ht-line', 'baseline_sha256' => $this->baseline()->file_sha256,
            'nodes' => [['waypoint' => 'J1'], ['waypoint' => 'NEW-TR']]];
        $this->post(route('ht-updates.store'), $data)->assertRedirect()->assertSessionHasNoErrors();
        $update = HtNetworkUpdate::where('transformer_code', 'WEB-HT-001')->firstOrFail();
        $incomplete = $data;
        $incomplete['base_revision'] = 1;
        $incomplete['nodes'][1]['latitude'] = 34;
        $this->put(route('ht-updates.update', $update), $incomplete)->assertSessionHasErrors('nodes.1.longitude');
        $this->assertSame(1, $update->fresh()->revision);
        $this->assertSame('pending', $update->status);
        $this->assertNull($update->payload['capacity_kva']);
        $this->assertSame([], $update->payload['photos']);
        $this->assertNull($update->transformer_id);
        $this->get(route('ht-updates.show', $update))->assertOk()->assertSee('Verify HT Network Update');
        $this->post(route('ht-updates.review', $update), ['revision' => 1, 'decision' => 'verified',
            'connection_confirmed' => 1, 'review_note' => 'Check coordinates', 'nodes' => [['latitude' => 34, 'longitude' => 73], ['longitude' => 73]]])
            ->assertSessionHasErrors('nodes.1.latitude');
        $this->assertNull($update->fresh()->transformer_id);
        $this->post(route('ht-updates.review', $update), ['revision' => 1, 'decision' => 'verified',
            'connection_confirmed' => 1, 'review_note' => 'Checked HT connection', 'nodes' => [['latitude'=>34,'longitude'=>73],['latitude'=>34,'longitude'=>73]]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('verified', $update->fresh()->status);
        $this->assertSame($this->admin->id, $update->fresh()->reviewed_by);
        $registered = $update->fresh()->transformer;
        $this->assertSame($this->feeder->id, $registered->feeder_id);
        $this->assertSame('pending_field', $registered->capacity_verification_status);
        $this->assertNull($registered->capacity_kva);
        $this->actingAs($this->admin)->put(route('ht-updates.update', $update), $data)->assertForbidden();
    }

    public function test_web_saves_each_ht_pole_in_order_and_uses_the_original_sources_without_entering_coordinates(): void
    {
        $this->actingAs($this->admin);
        $gpx = '<gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1">'
            .'<wpt lat="34.001" lon="73.001"><name>222</name></wpt>'
            .'<wpt lat="34.002" lon="73.002"><name>223</name></wpt>'
            .'<wpt lat="34.003" lon="73.003"><name>224</name></wpt></gpx>';
        $data = $this->htPayload();
        unset($data['photos']);
        $data['nodes'] = [['waypoint' => 'OLD'], ['waypoint' => null]];
        $data['entry_action'] = 'next';
        $data['route_row'] = 0;
        $this->post(route('ht-updates.store'), $data + ['gps_gpx' => UploadedFile::fake()->createWithContent('survey.gpx', $gpx)])
            ->assertStatus(303)->assertSessionHasNoErrors();
        $update = HtNetworkUpdate::where('client_uuid', $data['client_uuid'])->firstOrFail();
        $this->assertSame('draft', $update->status);
        $this->assertEquals(34, $update->payload['nodes'][0]['latitude']);
        $edit = route('ht-updates.edit', [$update, 'route_row' => 1, 'add_pole' => 1]);
        $this->get($edit)->assertOk()->assertSee('data-add-pole="1"', false)->assertSee('Save & Add Next');
        $this->post(route('ht-updates.review', $update), ['revision' => 1, 'decision' => 'returned', 'review_note' => 'Draft'])
            ->assertConflict();

        foreach (['222', '223'] as $index => $waypoint) {
            $data['base_revision'] = $update->revision;
            $data['route_row'] = $index + 1;
            array_splice($data['nodes'], -1, 0, [['waypoint' => $waypoint, 'pole_height' => 36]]);
            $this->put(route('ht-updates.update', $update), $data)
                ->assertRedirect(route('ht-updates.edit', [$update, 'route_row' => $index + 2, 'add_pole' => 1]));
            $update->refresh();
            $this->assertSame('draft', $update->status);
            $this->assertSame([34.001, 34.002][$index], $update->payload['nodes'][$index + 1]['latitude']);
        }
        $data['base_revision'] = $update->revision;
        $data['entry_action'] = 'submit';
        $data['nodes'][3]['waypoint'] = '224';
        $this->put(route('ht-updates.update', $update), $data)
            ->assertRedirect(route('ht-updates.show', $update))->assertSessionHasNoErrors();
        $update->refresh();
        $this->assertSame('pending', $update->status);
        $this->assertSame(['OLD', '222', '223', '224'], array_column($update->payload['nodes'], 'waypoint'));
        $this->assertEquals(73.003, $update->payload['nodes'][3]['longitude']);
        $this->assertSame('survey.gpx', $update->payload['source_files']['gpx']['name']);
        $this->assertSame('verified', $this->verify($update)->status);
    }

    public function test_web_super_admin_can_edit_and_delete_another_collectors_pending_update(): void
    {
        $manager = User::factory()->create(['role' => UserRole::ProjectManager]);
        $data = $this->htPayload();
        $update = app(HtNetworkWorkflow::class)->syncWeb($manager, $data);
        $this->actingAs($this->admin)->get(route('ht-updates.index'))->assertOk()
            ->assertSee(route('ht-updates.edit', $update))->assertSee(route('ht-updates.destroy', $update));
        $this->get(route('ht-updates.edit', $update))->assertOk();
        $data['base_revision'] = 1;
        $data['remarks'] = 'Corrected by Super Admin';
        unset($data['photos']);
        $this->put(route('ht-updates.update', $update), $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($manager->id, $update->fresh()->collected_by);
        $this->assertSame('Corrected by Super Admin', $update->fresh()->payload['remarks']);
        $this->delete(route('ht-updates.destroy', $update), ['revision' => 1])->assertSessionHasErrors('ht_update');
        $this->assertModelExists($update);
        $this->actingAs($manager)->delete(route('ht-updates.destroy', $update), ['revision' => 2])->assertForbidden();
        $this->actingAs($this->admin)->delete(route('ht-updates.destroy', $update), ['revision' => 2])
            ->assertRedirect(route('ht-updates.index'))->assertSessionHasNoErrors();
        $this->assertModelMissing($update);
        $this->get(route('ht-updates.index'))->assertOk()->assertSee('No HT Network Updates submitted.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ht_update.deleted', 'auditable_id' => $update->id, 'user_id' => $this->admin->id]);
    }

    public function test_web_super_admin_cannot_delete_verified_or_lt_linked_updates(): void
    {
        $update = app(HtNetworkWorkflow::class)->syncWeb($this->admin, $this->htPayload());
        $payload = $this->payload('draft');
        $survey = \App\Models\FieldSurvey::forceCreate([
            'client_uuid' => $payload['client_uuid'], 'collected_by' => $this->leader->id,
            'survey_team_id' => $this->team->id, 'feeder_id' => $this->feeder->id,
            'transformer_code' => $update->transformer_code, 'ht_network_update_id' => $update->id,
            'survey_date' => today(), 'status' => 'draft', 'revision' => 1,
            'payload_hash' => str_repeat('a', 64), 'header' => [], 'rows' => [], 'solar' => [], 'reference_snapshot' => [],
        ]);
        $survey->delete();
        $this->actingAs($this->admin)->delete(route('ht-updates.destroy', $update), ['revision' => 1])
            ->assertSessionHasErrors('ht_update');
        $this->assertModelExists($update);
        $this->verify($update->fresh());
        $this->get(route('ht-updates.edit', $update))->assertForbidden();
        $this->delete(route('ht-updates.destroy', $update), ['revision' => 2])->assertSessionHasErrors('ht_update');
        $this->assertModelExists($update);
        $this->assertSame('verified', $update->fresh()->status);
    }

    public function test_web_project_manager_still_cannot_review_own_ht_update(): void
    {
        $manager = User::factory()->create(['role' => UserRole::ProjectManager]);
        $update = app(HtNetworkWorkflow::class)->syncWeb($manager, $this->htPayload());
        $decision = ['revision' => 1, 'decision' => 'returned', 'review_note' => 'Own update review'];
        $this->actingAs($manager)->get(route('ht-updates.show', $update))
            ->assertOk()->assertDontSee('Verify HT Network Update');
        $this->post(route('ht-updates.review', $update), $decision)->assertForbidden();
        $this->assertSame('pending', $update->fresh()->status);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(HtNetworkWorkflow::class)->review($manager, $update, $decision);
    }

    public function test_web_ht_rejects_stale_revision_duplicate_and_wrong_feeder_connection(): void
    {
        $data = $this->htPayload();
        unset($data['photos']);
        $this->actingAs($this->admin)->post(route('ht-updates.store'), $data)->assertRedirect();
        $update = HtNetworkUpdate::firstOrFail();
        $this->put(route('ht-updates.update', $update), array_replace($data, ['remarks' => 'Changed']))->assertConflict()->assertSee('Your entered values are shown below')->assertSee('Changed');
        $duplicate = $data;
        $duplicate['client_uuid'] = (string) Str::uuid();
        $this->post(route('ht-updates.store'), $duplicate)->assertSessionHasErrors('transformer_code');
        $duplicate['transformer_code'] = 'WEB-OTHER';
        $duplicate['upstream_feature_id'] = 'foreign-feeder-feature';
        $this->post(route('ht-updates.store'), $duplicate)->assertSessionHasErrors('upstream_feature_id');
        $duplicate['upstream_feature_id'] = 'ht-line';
        $duplicate['nodes'][1]['conductor_r'] = 'UNAPPROVED';
        $this->post(route('ht-updates.store'), $duplicate)->assertSessionHasErrors('nodes');
        $this->assertSame(1, HtNetworkUpdate::count());
    }

    public function test_web_can_connect_to_verified_ht_extension_and_mobile_stale_edit_is_rejected(): void
    {
        $this->leader->update(['allow_ht_network_updates' => true]);
        $data = $this->htPayload();
        $update = app(HtNetworkWorkflow::class)->sync($this->leader, $data);
        $this->verify($update);
        $network = app(HtKmzService::class)->network($this->feeder->id);
        $this->assertTrue(collect($network['features'])->contains('id', 'field-'.$update->client_uuid.'-l1'));
        $next = $data;
        unset($next['photos']);
        $next['client_uuid'] = (string) Str::uuid();
        $next['transformer_code'] = 'WEB-NEXT';
        $next['upstream_feature_id'] = 'field-'.$update->client_uuid.'-l1';
        $this->actingAs($this->admin)->post(route('ht-updates.store'), $next)->assertRedirect();
        $this->assertSame(2, HtNetworkUpdate::count());
        $mobile = $this->htPayload();
        $mobile['transformer_code'] = 'MOBILE-WEB';
        $shared = app(HtNetworkWorkflow::class)->sync($this->leader, $mobile);
        $web = $mobile;
        unset($web['photos']);
        $web['base_revision'] = $shared->revision;
        $web['remarks'] = 'Updated on web';
        $this->actingAs($this->leader)->put(route('ht-updates.update', $shared), $web)->assertRedirect();
        try {
            $mobile['base_revision'] = 1;
            $mobile['remarks'] = 'Stale phone change';
            app(HtNetworkWorkflow::class)->sync($this->leader, $mobile);
            $this->fail('Stale mobile edit must be rejected.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(409, $error->getStatusCode());
        }
        $this->assertSame('Updated on web', $shared->fresh()->payload['remarks']);
    }

    public function test_pending_ht_can_link_lt_and_blocks_final_release_until_independently_verified(): void
    {
        $ht = $this->htPayload();
        $this->postJson('/api/v1/field/ht-updates/sync', $ht)->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson('/api/v1/field/ht-updates/sync', $ht)->assertOk()->assertJsonPath('revision', 1);
        $payload = $this->payload('draft');
        $payload['transformer_code'] = $ht['transformer_code'];
        $payload['ht_update_uuid'] = $ht['client_uuid'];
        $this->postJson('/api/v1/field/surveys/sync', $payload)->assertCreated();
        $survey = FieldSurvey::firstOrFail();
        $update = HtNetworkUpdate::firstOrFail();
        $this->assertEquals($update->id, $survey->ht_network_update_id);
        $this->assertDatabaseCount('transformers', 0);
        try {
            app(HtNetworkWorkflow::class)->assertVerified($survey);
            $this->fail('Pending HT must block final release');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ht_update', $e->errors());
        }
        $verified = $this->verify($update);
        app(HtNetworkWorkflow::class)->assertVerified($survey->fresh());
        $this->assertNotNull($verified->transformer_id);
        $this->assertDatabaseCount('field_surveys', 1);
        $this->assertDatabaseCount('transformers', 1);
        $this->assertEquals(1, $this->feeder->fresh()->total_transformers);
        $this->postJson('/api/v1/field/ht-updates/sync', $ht)->assertOk()->assertJsonPath('status', 'verified');
        $this->postJson('/api/v1/field/surveys/sync', $payload)->assertOk()->assertJsonPath('revision', 1);
    }

    public function test_return_and_resubmit_preserve_lt_identity_and_reject_stale_changes(): void
    {
        $ht = $this->htPayload();
        $this->postJson('/api/v1/field/ht-updates/sync', $ht)->assertOk();
        $update = HtNetworkUpdate::firstOrFail();
        app(HtNetworkWorkflow::class)->review($this->admin, $update, ['revision' => 1, 'decision' => 'returned', 'review_note' => 'Please clarify pole type']);
        $stale = $ht;
        $stale['remarks'] = 'Changed';
        $this->postJson('/api/v1/field/ht-updates/sync', $stale)->assertConflict();
        $stale['base_revision'] = 2;
        $this->postJson('/api/v1/field/ht-updates/sync', $stale)->assertOk()->assertJsonPath('revision', 3)->assertJsonPath('status', 'pending');
        $this->assertEquals($update->client_uuid, HtNetworkUpdate::first()->client_uuid);
    }

    public function test_duplicate_cross_account_and_self_verification_are_rejected(): void
    {
        $ht = $this->htPayload();
        $this->postJson('/api/v1/field/ht-updates/sync', $ht)->assertOk();
        $duplicate = $ht;
        $duplicate['client_uuid'] = (string) Str::uuid();
        $this->postJson('/api/v1/field/ht-updates/sync', $duplicate)->assertUnprocessable();
        $other = User::factory()->create(['organization_id' => $this->organization->id, 'role' => UserRole::MobileSurveyUser]);
        $this->team->members()->attach($other->id, ['is_leader' => false]);
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($other))
            ->postJson('/api/v1/field/ht-updates/sync', $ht)->assertConflict();
        $this->actingAs($other)->get(route('ht-updates.photo', [HtNetworkUpdate::first(), 0]))->assertNotFound();
        $this->leader->assignRole('super_admin');
        $this->actingAs($this->leader)->post(route('ht-updates.review', HtNetworkUpdate::first()), ['revision' => 1, 'decision' => 'returned', 'review_note' => 'Self review'])->assertForbidden();
    }

    public function test_verified_kmz_preserves_baseline_and_includes_only_verified_updates(): void
    {
        $ht = $this->htPayload();
        $this->postJson('/api/v1/field/ht-updates/sync', $ht)->assertOk();
        $baselinePath = Storage::disk('local')->path($this->baseline()->stored_path);
        $hash = hash_file('sha256', $baselinePath);
        $pending = app(HtKmzService::class)->export($this->feeder);
        $zip = new \ZipArchive;
        $zip->open($pending);
        $this->assertStringNotContainsString('field-'.$ht['client_uuid'], $zip->getFromName('doc.kml'));
        $zip->close();
        unlink($pending);
        $this->verify(HtNetworkUpdate::first());
        $path = app(HtKmzService::class)->export($this->feeder);
        $zip->open($path);
        $xml = $zip->getFromName('doc.kml');
        $this->assertSame('original-icon-bytes', $zip->getFromName('files/icon.png'));
        $zip->close();
        unlink($path);
        $this->assertSame($hash, hash_file('sha256', $baselinePath));
        $doc = new \DOMDocument;
        $this->assertTrue($doc->loadXML($xml));
        $xp = new \DOMXPath($doc);
        $this->assertEquals(4, $xp->query('//*[local-name()="Placemark"]')->length);
        $this->assertEquals(1, $xp->query('//*[@id="old-transformer"]')->length);
        $this->assertStringContainsString('NEW-001', $xml);
        $this->assertStringContainsString('73.001,34.001,0', $xml);
        $this->assertStringNotContainsString('Z:/old.jpg', $xp->query('//*[@id="field-'.$ht['client_uuid'].'-p1"]')->item(0)->textContent);
    }

    public function test_approval_rejects_unresolved_coordinates_and_wrong_upstream_connection(): void
    {
        $ht = $this->htPayload();
        $this->postJson('/api/v1/field/ht-updates/sync', $ht)->assertOk();
        $update = HtNetworkUpdate::first();
        $nodes = $ht['nodes'];
        $nodes[0]['latitude'] = 35;
        $this->actingAs($this->admin)->post(route('ht-updates.review', $update), ['revision' => 1, 'decision' => 'verified', 'review_note' => 'Check', 'connection_confirmed' => 1, 'nodes' => $nodes])->assertSessionHasErrors('nodes');
        $this->assertSame('pending', $update->fresh()->status);
        $this->assertDatabaseCount('transformers', 0);
    }

    public function test_web_review_and_mobile_status_are_distinct_and_keep_photos_private(): void
    {
        $payload = $this->htPayload();
        $this->postJson('/api/v1/field/ht-updates/sync', $payload)->assertOk();
        $update = HtNetworkUpdate::first();
        $this->getJson('/api/v1/field/ht-updates')->assertOk()->assertJsonPath('ht_updates.0.status', 'pending')->assertJsonMissingPath('ht_updates.0.payload.photos');
        $lt = $this->payload('draft');
        $lt['transformer_code'] = $payload['transformer_code'];
        $lt['ht_update_uuid'] = $payload['client_uuid'];
        $this->postJson('/api/v1/field/surveys/sync', $lt)->assertCreated();
        $this->actingAs($this->admin)->get(route('ht-updates.index'))->assertOk()->assertSee('HT Network Updates')->assertSee('LT Transformer Surveys');
        $this->get(route('field-surveys.index'))->assertOk()->assertSee('LT Transformer Surveys')->assertSee('HT Network Update:')->assertSee('View HT connection');
        $this->get(route('ht-updates.show', $update))->assertOk()->assertSee('Independent HT verification')->assertSee('Return for correction');
        $this->get(route('ht-updates.photo', [$update, 0]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_missing_ht_link_cannot_bypass_pending_verification(): void
    {
        $ht = $this->htPayload();
        $this->postJson('/api/v1/field/ht-updates/sync', $ht)->assertOk();
        $payload = $this->payload('draft');
        $payload['transformer_code'] = $ht['transformer_code'];
        $this->postJson('/api/v1/field/surveys/sync', $payload)->assertUnprocessable()->assertJsonValidationErrors('ht_update_uuid');
        $payload['ht_update_uuid'] = $ht['client_uuid'];
        $this->postJson('/api/v1/field/surveys/sync', $payload)->assertCreated();
    }

    public function test_client_baseline_replacement_is_blocked_but_first_import_can_resolve_missing_reference(): void
    {
        $ht = $this->htPayload();
        $this->postJson('/api/v1/field/ht-updates/sync', $ht)->assertOk();
        $baseline = $this->baseline();
        $replacement = TransformerKmzImport::create(['feeder_id' => $this->feeder->id, 'file_name' => 'replacement.kmz',
            'stored_path' => $baseline->stored_path, 'status' => 'pending']);
        $path = Storage::disk('local')->path($baseline->stored_path);
        try {
            app(TransformerKmzImportService::class)->import($replacement, $path);
            $this->fail('Replacement must protect HT field additions');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Reconcile', $e->getMessage());
        }
        $this->assertSame('pending', HtNetworkUpdate::first()->status);
        $this->assertDatabaseCount('transformers', 0);
        $baseline->update(['status' => 'failed']);
        $first = TransformerKmzImport::create(['feeder_id' => $this->feeder->id, 'file_name' => 'first-client.kmz',
            'stored_path' => $baseline->stored_path, 'status' => 'pending']);
        $result = app(TransformerKmzImportService::class)->import($first, $path);
        $this->assertSame('completed', $result->status);
        $this->assertSame('pending', HtNetworkUpdate::first()->status);
    }
}
