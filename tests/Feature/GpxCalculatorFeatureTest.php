<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Circle;
use App\Models\Division;
use App\Models\Feeder;
use App\Models\FeederAssignment;
use App\Models\GpxCalculation;
use App\Models\GridStation;
use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\SurveyBatch;
use App\Models\Project;
use App\Models\SubDivision;
use App\Models\SurveyTeam;
use App\Models\User;
use App\Services\Mdb\SnapshotService;
use App\Services\Mdb\TransformerApproval;
use Database\Seeders\MdbWorkflowPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class GpxCalculatorFeatureTest extends TestCase
{
    use RefreshDatabase;

    private function file(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('route.gpx', '<gpx version="1.1"><rte><rtept lat="34" lon="73"><ele>100</ele></rtept><rtept lat="34" lon="73.001"><ele>120</ele></rtept></rte></gpx>');
    }

    private function settings(array $extra = []): array
    {
        return array_replace(['long_span_m' => 500, 'span_sequences' => '', 'project_id' => '', 'feeder_id' => ''], $extra);
    }

    private function feeder(): Feeder
    {
        $project = Project::create(['code' => 'GPX', 'name' => 'GPX project', 'status' => 'active']);
        $circle = Circle::create(['project_id' => $project->id, 'code' => 'C', 'name' => 'Circle']);
        $division = Division::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'code' => 'D', 'name' => 'Division']);
        $sub = SubDivision::create(['project_id' => $project->id, 'division_id' => $division->id, 'code' => 'S', 'name' => 'Subdivision']);
        $grid = GridStation::create(['project_id' => $project->id, 'sub_division_id' => $sub->id, 'code' => 'G', 'name' => 'Grid']);

        return Feeder::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'division_id' => $division->id, 'sub_division_id' => $sub->id, 'grid_station_id' => $grid->id, 'feeder_code' => 'F-GPX', 'feeder_name' => 'Linked feeder', 'total_transformers' => 0, 'status' => 'active']);
    }

    private function network(SurveyBatch $batch, string $code): NetworkTransformer
    {
        $source = $batch->sources()->create([
            'kind' => 'gpx', 'path' => 'test.gpx', 'original_name' => 'test.gpx',
            'uploaded_by' => $batch->created_by, 'sha256' => hash('sha256', 'test'), 'bytes' => 4, 'mime' => 'application/gpx+xml',
        ]);
        foreach (['027', '031'] as $index => $point) {
            $batch->waypoints()->create(['source_file_id' => $source->id, 'name' => $point, 'latitude' => 34, 'longitude' => 73 + $index * .001]);
        }
        $transformer = $batch->transformers()->create(['code' => $code, 'capacity_kva' => 50]);
        foreach ([[1, 'S', '999'], [1, 'E', '027'], [2, 'S', '027'], [2, 'E', '031']] as [$pair, $designation, $point]) {
            $transformer->entryRows()->create([
                'client_uuid' => (string) Str::uuid(), 'save_uuid' => (string) Str::uuid(), 'save_hash' => hash('sha256', 'test'),
                'pair_number' => $pair, 'designation' => $designation, 'waypoint_reference' => $point,
                'composite_identifier' => '01081026'.$point, 'gpx_source_id' => $source->id,
                'conductors' => [], 'consumers' => [],
            ]);
        }

        return $transformer;
    }

    public function test_approved_transformer_search_feeder_selection_and_direct_kmz_export(): void
    {
        $this->seed(MdbWorkflowPermissionSeeder::class);
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $operator = User::factory()->create(['role' => UserRole::SurveyDataEntryOperator]);
        $feeder = $this->feeder();
        $otherFeeder = $feeder->replicate()->fill(['feeder_code' => 'F-OTHER', 'feeder_name' => 'Other feeder']);
        $otherFeeder->save();
        $team = SurveyTeam::create(['project_id' => $feeder->project_id, 'code' => 'GPX-S', 'name' => 'Survey team', 'status' => 'active']);
        $batchData = ['project_id' => $feeder->project_id, 'feeder_id' => $feeder->id, 'survey_team_id' => $team->id,
            'survey_date' => today(), 'created_by' => $operator->id, 'status' => 'approved'];
        $snapshots = app(SnapshotService::class);
        $fullBatch = SurveyBatch::create($batchData);
        $full = $this->network($fullBatch, 'TX-00407');
        $fullBatch->update(['approved_revision_id' => $snapshots->capture($fullBatch, $admin->id)->id]);
        $secondBatch = SurveyBatch::create($batchData);
        $second = $this->network($secondBatch, 'TX-SECOND');
        $secondBatch->update(['approved_revision_id' => $snapshots->capture($secondBatch, $admin->id)->id]);
        $partial = SurveyBatch::create(array_replace($batchData, [
            'feeder_id' => $otherFeeder->id, 'staged_workflow' => true, 'entry_actor_ids' => [$operator->id],
            'status' => 'awaiting_verification', 'survey_status' => 'awaiting_verification',
        ]));
        $approved = $this->network($partial, 'ALT-00407');
        $pending = $partial->transformers()->create(['code' => 'TX-PENDING']);
        $approvals = app(TransformerApproval::class);
        $approvals->record($partial, $approved->id, $admin->id, null);
        $revision = $snapshots->capture($partial, $admin->id, $approved->id);
        $approvals->bindRevision($partial, $approved->id, $revision);
        $partial->decisions()->create(['revision_id' => $revision->id, 'decided_by' => $admin->id, 'decision' => 'approve']);
        $partial->increment('revision');

        $this->actingAs($admin);
        $search = $this->get(route('gpx-calculator.index', ['code' => '00407']))->assertOk()
            ->assertSeeText('TX-00407')->assertSeeText('ALT-00407')->assertDontSeeText('TX-SECOND')->assertDontSeeText('TX-PENDING');
        $this->assertEqualsCanonicalizing([$full->id, $approved->id], $search->viewData('verifiedTransformers')->pluck('id')->all());
        $this->get(route('gpx-calculator.index', ['code' => 'tx-004', 'verified_feeder_id' => $otherFeeder->id]))
            ->assertOk()->assertSeeText('No approved transformers match your search.');
        $browse = $this->get(route('gpx-calculator.index', ['verified_feeder_id' => $feeder->id]))->assertOk()
            ->assertSeeText('Export KMZ')->assertSeeText('Calculate length')->assertDontSeeText('ALT-00407');
        $this->assertEqualsCanonicalizing([$full->id, $second->id], $browse->viewData('verifiedTransformers')->pluck('id')->all());

        $this->post(route('gpx-calculator.verified'), ['batch_id' => $fullBatch->id, 'transformer_id' => $full->id])
            ->assertSessionHasNoErrors()->assertRedirect(route('gpx-calculator.show', GpxCalculation::firstOrFail()));
        $download = $this->post(route('gpx-calculator.verified'), ['transformer_id' => $approved->id, 'action' => 'export'])
            ->assertOk()->assertDownload('transformer-alt-00407-revision-'.$revision->number.'.kmz');
        $path = $download->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $kml = $zip->getFromName('doc.kml');
            $this->assertStringContainsString('<LineString>', $kml);
            $this->assertStringContainsString('ALT-00407', $kml);
        } finally {
            $zip->close();
            unlink($path);
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'gpx.kmz_exported', 'auditable_id' => GpxCalculation::latest('id')->value('id')]);
        $this->postJson(route('gpx-calculator.verified'), ['transformer_id' => $pending->id, 'action' => 'export'])
            ->assertUnprocessable()->assertJsonValidationErrors('transformer_id');

        $this->actingAs($operator)->get(route('gpx-calculator.index', ['code' => '00407']))->assertOk()->assertDontSeeText('ALT-00407');
        $this->post(route('gpx-calculator.verified'), ['transformer_id' => $approved->id, 'action' => 'export'])->assertNotFound();
        $this->actingAs($admin);
        $fullBatch->increment('revision');
        $stale = $this->get(route('gpx-calculator.index', ['code' => 'TX-004']))->assertOk()
            ->assertSeeText('No approved transformers match your search.');
        $this->assertTrue($stale->viewData('verifiedTransformers')->isEmpty());
        $this->post(route('gpx-calculator.verified'), ['transformer_id' => $full->id, 'action' => 'export'])->assertNotFound();
    }

    public function test_upload_render_preview_save_and_kmz_export_recalculate_on_server(): void
    {
        $user = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $this->actingAs($user)->get(route('gpx-calculator.index'))->assertOk()->assertSee('GPX Length');
        $this->post(route('gpx-calculator.store'), ['gpx' => $this->file()])->assertSessionHasNoErrors()->assertRedirect();
        $record = GpxCalculation::firstOrFail();
        $this->assertFalse($record->settings['include_elevation']);
        $this->assertFalse($record->settings['include_sag']);
        $this->get(route('gpx-calculator.show', $record))->assertOk()->assertSee('Span sequences');
        $this->postJson(route('gpx-calculator.preview', $record), $this->settings(['include_elevation' => true]))->assertOk()->assertJsonPath('complete', true);
        $this->assertFalse($record->fresh()->settings['include_elevation']); // Preview does not write.
        $this->post(route('gpx-calculator.update', $record), $this->settings(['include_elevation' => 1, 'action' => 'save', 'final_m' => 999999]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($record->fresh()->settings['include_elevation']);
        $this->assertLessThan(100, $record->fresh()->result['final_m']);
        $response = $this->post(route('gpx-calculator.update', $record), $this->settings(['include_sag' => 1, 'include_elevation' => 1,
            'span_sequences' => 'p1,p2', 'connections_confirmed' => 1, 'supports_confirmed' => 1, 'default_sag' => 2, 'action' => 'export']));
        $response->assertOk()->assertDownload('route.kmz')->assertHeader('content-type', 'application/vnd.google-earth.kmz');
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $this->assertNotFalse($zip->getFromName('doc.kml'));
        } finally {
            $zip->close();
            unlink($path);
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'gpx.kmz_exported', 'auditable_id' => $record->id]);
    }

    public function test_access_is_authenticated_active_and_private_to_owner_or_administrator(): void
    {
        $this->get(route('gpx-calculator.index'))->assertRedirect(route('login'));
        $this->seed(MdbWorkflowPermissionSeeder::class);
        $owner = User::factory()->create(['role' => UserRole::SurveyDataEntryOperator]);
        $other = User::factory()->create(['role' => UserRole::SurveyDataEntryOperator]);
        $viewer = User::factory()->create(['role' => UserRole::ManagementViewer]);
        $this->actingAs($owner)->post(route('gpx-calculator.store'), ['gpx' => $this->file()])->assertSessionHasNoErrors();
        $record = GpxCalculation::firstOrFail();
        $this->actingAs($other)->get(route('gpx-calculator.show', $record))->assertNotFound();
        $this->postJson(route('gpx-calculator.preview', $record), $this->settings())->assertNotFound();
        $this->post(route('gpx-calculator.update', $record), $this->settings(['action' => 'export']))->assertNotFound();
        $this->actingAs($viewer)->get(route('gpx-calculator.index'))->assertRedirect(route('mdb-workflow.operator-progress'));
        $this->getJson(route('gpx-calculator.index'))->assertForbidden();
        $this->actingAs($owner)->get(route('gpx-calculator.show', $record))->assertOk();
        $owner->update(['status' => 'inactive']);
        $this->get(route('gpx-calculator.show', $record))->assertRedirect(route('login'));
    }

    public function test_upload_and_settings_validation_block_unsafe_or_incomplete_exports(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $this->actingAs($admin)->post(route('gpx-calculator.store'), ['gpx' => UploadedFile::fake()->createWithContent('unsafe.gpx', '<!DOCTYPE gpx><gpx/>')])->assertSessionHasErrors('gpx');
        $this->post(route('gpx-calculator.store'), ['gpx' => UploadedFile::fake()->createWithContent('unsafe.txt', '<gpx/>')])->assertSessionHasErrors('gpx');
        $this->post(route('gpx-calculator.store'), ['gpx' => $this->file()])->assertSessionHasNoErrors();
        $record = GpxCalculation::firstOrFail();
        $this->postJson(route('gpx-calculator.preview', $record), $this->settings(['include_sag' => true, 'default_sag' => 2]))->assertUnprocessable()->assertJsonValidationErrors('supports_confirmed');
        $this->postJson(route('gpx-calculator.preview', $record), $this->settings(['sag_overrides' => ['p1_p2' => -2]]))->assertUnprocessable()->assertJsonValidationErrors('sag_overrides.p1_p2');
        $this->post(route('gpx-calculator.store'), ['gpx' => UploadedFile::fake()->createWithContent('points.gpx', '<gpx><wpt lat="34" lon="73"/><wpt lat="34" lon="73.001"/></gpx>')])->assertSessionHasNoErrors();
        $waypoints = GpxCalculation::latest('id')->firstOrFail();
        $this->post(route('gpx-calculator.update', $waypoints), $this->settings(['action' => 'export']))->assertSessionHasErrors('span_sequences');
        $this->postJson(route('gpx-calculator.preview', $waypoints), $this->settings(['span_sequences' => 'p1,p2', 'connections_confirmed' => true, 'include_elevation' => true]))->assertOk()->assertJsonPath('complete', false)->assertJsonPath('blocked_spans', 1);
    }

    public function test_project_and_feeder_links_follow_existing_team_and_current_allocation_access(): void
    {
        $this->seed(MdbWorkflowPermissionSeeder::class);
        $admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $operator = User::factory()->create(['role' => UserRole::SurveyDataEntryOperator]);
        $feeder = $this->feeder();
        $team = SurveyTeam::create(['project_id' => $feeder->project_id, 'code' => 'GPX-S', 'name' => 'Survey team', 'status' => 'active']);
        $links = ['project_id' => $feeder->project_id, 'feeder_id' => $feeder->id];
        $this->actingAs($operator)->post(route('gpx-calculator.store'), $links + ['gpx' => $this->file()])->assertSessionHasErrors('project_id');
        $team->members()->attach($operator);
        $this->post(route('gpx-calculator.store'), $links + ['gpx' => $this->file()])->assertSessionHasErrors('project_id');
        $assignment = FeederAssignment::create(['feeder_id' => $feeder->id, 'survey_team_id' => $team->id, 'assigned_by' => $admin->id, 'status' => 'active', 'start_date' => today()->subDay()]);
        $this->post(route('gpx-calculator.store'), $links + ['gpx' => $this->file()])->assertSessionHasNoErrors();
        $record = GpxCalculation::firstOrFail();
        $this->assertSame($feeder->id, $record->feeder_id);
        $this->get(route('gpx-calculator.show', $record))->assertOk();
        $assignment->update(['end_date' => today()->subDay()]);
        $this->get(route('gpx-calculator.show', $record))->assertNotFound();
        $this->actingAs($admin)->get(route('gpx-calculator.show', $record))->assertOk();
    }
}
