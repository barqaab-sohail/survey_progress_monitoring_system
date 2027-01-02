<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\Mdb\ProcessSourceFile;
use App\Models\AuditLog;
use App\Models\Circle;
use App\Models\Division;
use App\Models\DriveStorageConnection;
use App\Models\Feeder;
use App\Models\GridStation;
use App\Models\Mdb\Configuration;
use App\Models\Mdb\ExportJob;
use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\PdfLine;
use App\Models\Mdb\PdfRow;
use App\Models\Mdb\SourceFile;
use App\Models\Mdb\SurveyBatch;
use App\Models\Mdb\Template;
use App\Models\MdbTeam;
use App\Models\Project;
use App\Models\SubDivision;
use App\Models\SurveyTeam;
use App\Models\User;
use App\Services\DriveStorage\DriveClient;
use App\Services\DriveStorage\FileStorage;
use App\Services\Mdb\EntryService;
use App\Services\Mdb\GpxParser;
use App\Services\Mdb\NetworkValidator;
use App\Services\Mdb\SnapshotService;
use Database\Seeders\MdbWorkflowPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MdbWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private SurveyBatch $batch;

    private SurveyTeam $team;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        $this->seed(MdbWorkflowPermissionSeeder::class);
        $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin]);
        $project = Project::create(['code' => 'MDB', 'name' => 'MDB project', 'status' => 'active', 'timezone' => 'Asia/Karachi']);
        $circle = Circle::create(['project_id' => $project->id, 'code' => 'C', 'name' => 'Circle']);
        $division = Division::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'code' => 'D', 'name' => 'Division']);
        $subdivision = SubDivision::create(['project_id' => $project->id, 'division_id' => $division->id, 'code' => 'SD', 'name' => 'Subdivision']);
        $grid = GridStation::create(['project_id' => $project->id, 'sub_division_id' => $subdivision->id, 'code' => 'G', 'name' => 'Grid']);
        $feeder = Feeder::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'division_id' => $division->id,
            'sub_division_id' => $subdivision->id, 'grid_station_id' => $grid->id, 'feeder_code' => 'F', 'feeder_name' => 'Feeder', 'total_transformers' => 0, 'status' => 'active']);
        $feeder->transformerKmzImports()->create(['file_name' => 'fixture.kmz', 'stored_path' => 'fixture.kmz', 'status' => 'completed']);
        $feeder->transformers()->create(['transformer_code' => 'FIXTURE-TX-1', 'latitude' => 34.1, 'longitude' => 73.2]);
        $this->team = SurveyTeam::create(['project_id' => $project->id, 'code' => 'S', 'name' => 'Survey team', 'status' => 'active']);
        $this->batch = SurveyBatch::create(['project_id' => $project->id, 'feeder_id' => $feeder->id, 'survey_team_id' => $this->team->id,
            'survey_date' => '2026-10-09', 'created_by' => $this->admin->id]);
        $this->actingAs($this->admin);
    }

    public function test_batch_list_displays_and_filters_by_assigned_user_with_operator_and_creator_fallbacks(): void
    {
        $assigned = User::factory()->create(['name' => 'Assigned Entry User']);
        $operator = User::factory()->create(['name' => 'Previous Entry User']);
        $this->batch->update(['entry_assigned_to' => $assigned->id, 'entry_operator_id' => $operator->id]);
        $operatorBatch = $this->batch->replicate();
        $operatorBatch->entry_assigned_to = null;
        $operatorBatch->save();
        $creatorBatch = $operatorBatch->replicate();
        $creatorBatch->entry_operator_id = null;
        $creatorBatch->save();
        $this->get(route('mdb-workflow.index'))->assertOk()->assertSee('User / date')->assertSee('All users')
            ->assertSee($assigned->name)->assertSee($operator->name)->assertSee($this->admin->name)->assertDontSee('Team / date');
        foreach ([[$assigned, $this->batch], [$operator, $operatorBatch], [$this->admin, $creatorBatch]] as [$user, $batch]) {
            $this->get(route('mdb-workflow.index', ['user_id' => $user->id]))->assertOk()
                ->assertViewHas('batches', fn ($batches) => $batches->pluck('id')->all() === [$batch->id]);
        }
    }

    public function test_batch_list_filters_by_exact_batch_number_and_respects_other_filters_and_access(): void
    {
        $operator = User::factory()->create(['role' => UserRole::SurveyDataEntryOperator]);
        $other = $this->batch->replicate();
        $other->forceFill(['id' => $this->batch->id * 10, 'entry_assigned_to' => $operator->id])->save();

        $url = route('mdb-workflow.index', ['batch_id' => $this->batch->id]);
        $this->get($url)->assertOk()->assertSee('Batch No.')->assertSee('Batch #'.$this->batch->id)
            ->assertViewHas('batches', fn ($batches) => $batches->pluck('id')->all() === [$this->batch->id]);
        $this->get(route('mdb-workflow.index', ['batch_id' => $this->batch->id, 'status' => 'approved']))
            ->assertOk()->assertSee('No survey batches match these filters.');
        $this->getJson(route('mdb-workflow.index', ['batch_id' => 'abc']))->assertUnprocessable()
            ->assertJsonValidationErrors('batch_id');

        $this->actingAs($operator)->get($url)->assertOk()
            ->assertViewHas('batches', fn ($batches) => $batches->isEmpty());
        $this->get(route('mdb-workflow.index', ['batch_id' => $other->id]))->assertOk()
            ->assertViewHas('batches', fn ($batches) => $batches->pluck('id')->all() === [$other->id]);
    }

    public function test_batch_list_does_not_build_network_snapshots_after_draft_changes_or_missing_transformer_reports(): void
    {
        $this->mock(NetworkValidator::class)->shouldNotReceive('validate');
        Cache::flush();
        $this->batch->update(['revision' => $this->batch->revision + 1]);
        $this->get(route('mdb-workflow.index'))->assertOk()->assertSee('Validation checks')->assertSee('Per batch');

        $this->postJson(route('mdb-workflow.missing-transformers.store', $this->batch), [
            'client_uuid' => (string) Str::uuid(), 'transformer_code' => 'UNLISTED-001',
            'pdf_name' => 'survey.pdf', 'gpx_name' => 'waypoints.gpx',
        ])->assertOk();
        $this->batch->increment('revision');
        $this->get(route('mdb-workflow.index'))->assertOk();
        $this->get(route('mdb-workflow.index'))->assertOk();
        $this->assertDatabaseHas('mdb_workflow_missing_transformers', ['batch_id' => $this->batch->id, 'transformer_code' => 'UNLISTED-001']);
    }

    public function test_section_deletion_audits_changed_provenance_without_touching_frozen_history(): void
    {
        $transformer = $this->batch->transformers()->create(['code' => 'AUDIT-SECTION', 'capacity_kva' => 100]);
        $section = $transformer->sections()->create(['start_reference' => '001', 'end_reference' => '002']);
        $section->consumers()->create(['category' => 'rs', 'count' => 1, 'original_value' => 'handwritten I']);
        $this->batch->transformers()->create(['code' => 'UNRELATED-TRANSFORMER', 'capacity_kva' => 50]);
        $revision = app(SnapshotService::class)->capture($this->batch, $this->admin->id);
        $snapshot = $revision->snapshot;
        $hash = $revision->sha256;
        $this->delete(route('mdb-workflow.sections.destroy', [$this->batch, $transformer, $section]),
            ['revision' => 1, 'reason' => 'Duplicate transcription section'])->assertRedirect()->assertSessionHasNoErrors();
        $audit = AuditLog::where('action', 'mdb.data_edited')->sole();
        $this->assertSame($section::class, $audit->auditable_type);
        $this->assertSame($section->id, $audit->auditable_id);
        $this->assertSame('handwritten I', $audit->old_values['transformers'][0]['sections'][0]['consumers'][0]['original_value']);
        $this->assertStringNotContainsString('UNRELATED-TRANSFORMER', json_encode([$audit->old_values, $audit->new_values]));
        $this->assertSame($snapshot, $revision->fresh()->snapshot);
        $this->assertSame($hash, $revision->fresh()->sha256);
        $this->assertDatabaseMissing('mdb_workflow_sections', ['id' => $section->id]);
    }

    public function test_batch_action_history_does_not_load_legacy_snapshot_payloads(): void
    {
        AuditLog::create(['user_id' => $this->admin->id, 'action' => 'mdb.survey_submit',
            'auditable_type' => $this->batch::class, 'auditable_id' => $this->batch->id,
            'old_values' => ['legacy' => str_repeat('full snapshot', 10000)],
            'reason' => 'Reviewed submission']);
        $this->get(route('mdb-workflow.review', $this->batch))->assertOk()
            ->assertSee('Reviewed submission')->assertViewHas('workflowHistory', function ($history) {
                $this->assertCount(1, $history);
                $this->assertArrayNotHasKey('old_values', $history->first()->getAttributes());
                $this->assertArrayNotHasKey('new_values', $history->first()->getAttributes());

                return true;
            });
    }

    public function test_automatic_drive_storage_keeps_sources_processable_and_private_after_local_cleanup(): void
    {
        config(['drive_storage.enabled' => true]);
        DriveStorageConnection::create(['id' => 1, 'token' => ['access_token' => 'test'], 'account_id' => 'storage-account',
            'account_email' => 'storage@example.test', 'connected_by' => $this->admin->id]);
        $this->post(route('mdb-workflow.store'), [
            'project_id' => $this->batch->project_id, 'feeder_id' => $this->batch->feeder_id,
            'survey_team_id' => $this->team->id, 'survey_date' => today()->subDay()->toDateString(),
            'survey_pdf' => UploadedFile::fake()->createWithContent('original.pdf', '%PDF-1.4 fixture'),
            'gps_gpx' => UploadedFile::fake()->createWithContent('original.gpx', $this->gpx()),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('drive_stored_files', 2);
        $gpx = SourceFile::where('kind', 'gpx')->firstOrFail();
        $this->assertSame($gpx->batch_id, $gpx->driveStoredFile->context['batch_id']);
        $this->mock(DriveClient::class, function ($mock) {
            $mock->shouldReceive('generateId')->once()->andReturn('archived-file-12345');
            $mock->shouldReceive('upload')->once();
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($file, $path) {
                file_put_contents($path, $this->gpx());
            });
        });
        app(FileStorage::class)->transfer($gpx->drive_stored_file_id);
        Storage::disk('local')->assertMissing($gpx->path);
        (new ProcessSourceFile($gpx->id))->handle(app(GpxParser::class), app(SnapshotService::class));
        $this->assertSame('ready', $gpx->fresh()->status);
        $this->assertSame(2, $gpx->waypoints()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('drive-storage/work'));
        $this->actingAs(User::factory()->create(['role' => UserRole::ManagementViewer]))
            ->get(route('mdb-workflow.source', [$gpx->batch, $gpx]))->assertForbidden();
    }

    private function fakeDrive(): void
    {
        config(['services.google_drive.enabled' => true]);
        $this->admin->google_drive_token = ['access_token' => 'test-token', 'expires_at' => now()->addHour()->timestamp];
        $this->admin->save();
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $pdf = str_contains($request->url(), 'pdf-file-12345');
            $body = $pdf ? '%PDF-1.4 test survey' : $this->gpx();

            return Http::response(str_contains($request->url(), 'alt=media') ? $body : [
                'name' => $pdf ? 'survey.pdf' : 'survey.gpx', 'size' => strlen($body),
                'mimeType' => $pdf ? 'application/pdf' : 'application/gpx+xml',
                'version' => '7', 'capabilities' => ['canDownload' => true],
            ]);
        });
    }

    public function test_create_defaults_to_hazeco_and_leaves_survey_date_for_pdf_entry(): void
    {
        $this->freezeTime();
        $project = Project::create(['code' => 'HAZECO-TDL', 'name' => 'HAZECO', 'status' => 'active']);
        $html = $this->get(route('mdb-workflow.create'))->assertOk()->assertSee('data-create-pdf', false)->getContent();
        $this->assertMatchesRegularExpression('/value="'.$project->id.'"\s+selected/', $html);
        $this->assertStringContainsString('name="survey_date" value="" min="1900-01-01" max="'.today()->toDateString().'" required', $html);
    }

    public function test_batch_creation_rejects_invalid_survey_dates_before_storing_sources(): void
    {
        $this->freezeTime();
        foreach (['0026-10-17', '26-10-17', '2026-02-30', today()->addDay()->toDateString()] as $invalidDate) {
            $this->postJson(route('mdb-workflow.store'), [
                'project_id' => $this->batch->project_id, 'feeder_id' => $this->batch->feeder_id,
                'survey_date' => $invalidDate,
                'survey_pdf' => UploadedFile::fake()->createWithContent('survey.pdf', '%PDF-1.4 fixture'),
                'gps_gpx' => UploadedFile::fake()->createWithContent('survey.gpx', $this->gpx()),
            ])->assertUnprocessable()->assertJsonValidationErrors('survey_date');
        }

        $this->assertDatabaseCount('mdb_workflow_batches', 1);
        $this->assertDatabaseCount('mdb_workflow_sources', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_drive_pdf_can_be_previewed_privately_without_creating_a_batch(): void
    {
        $this->fakeDrive();
        $this->postJson(route('mdb-workflow.drive-preview'), ['drive_file_id' => 'pdf-file-12345'])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertSee('%PDF-1.4 test survey');
        $this->assertDatabaseCount('mdb_workflow_batches', 1);
        $this->assertDatabaseCount('mdb_workflow_sources', 0);
    }

    public function test_batch_can_import_both_drive_sources_and_preserve_provenance(): void
    {
        $this->freezeTime();
        $this->fakeDrive();
        $this->post(route('mdb-workflow.store'), [
            'project_id' => $this->batch->project_id, 'feeder_id' => $this->batch->feeder_id,
            'survey_team_id' => $this->team->id, 'survey_date' => today()->toDateString(),
            'survey_pdf_drive_id' => 'pdf-file-12345', 'gps_gpx_drive_id' => 'gpx-file-12345',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(today()->toDateString(), SurveyBatch::where('staged_workflow', true)->sole()->survey_date->toDateString());
        $this->assertDatabaseCount('mdb_workflow_sources', 2);
        $pdf = SourceFile::where('kind', 'pdf')->firstOrFail();
        $this->assertSame('pdf-file-12345', $pdf->metadata['drive_file_id']);
        $this->assertSame('7', $pdf->metadata['drive_version']);
        Storage::disk('local')->assertExists($pdf->path);
    }

    public function test_wrong_drive_type_rolls_back_batch_and_removes_other_source(): void
    {
        $this->fakeDrive();
        $this->post(route('mdb-workflow.store'), [
            'project_id' => $this->batch->project_id, 'feeder_id' => $this->batch->feeder_id,
            'survey_team_id' => $this->team->id, 'survey_date' => today()->toDateString(),
            'survey_pdf' => UploadedFile::fake()->createWithContent('survey.pdf', '%PDF-1.4 fixture'),
            'gps_gpx_drive_id' => 'pdf-file-12345',
        ])->assertSessionHasErrors('gps_gpx');
        $this->assertDatabaseCount('mdb_workflow_batches', 1);
        $this->assertDatabaseCount('mdb_workflow_sources', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_drive_preview_requires_connection_and_upload_permission(): void
    {
        config(['services.google_drive.enabled' => true]);
        $this->postJson(route('mdb-workflow.drive-preview'), ['drive_file_id' => 'pdf-file-12345'])->assertUnprocessable();
        $viewer = User::factory()->create(['role' => UserRole::ManagementViewer]);
        $this->actingAs($viewer)->postJson(route('mdb-workflow.drive-preview'), ['drive_file_id' => 'pdf-file-12345'])->assertForbidden();
    }

    private function gpx(): string
    {
        return '<g:gpx xmlns:g="http://www.topografix.com/GPX/1/1" version="1.1"><g:wpt lat="30.464656" lon="71.917033"><g:name>0001</g:name><g:ele>123.4</g:ele><g:time>2025-08-23T08:15:32Z</g:time><g:desc>Transformer</g:desc></g:wpt><g:wpt lat="30.464641" lon="71.917066"><g:name>SSS</g:name></g:wpt></g:gpx>';
    }

    public function test_staged_survey_contributors_cannot_verify_even_as_admin(): void
    {
        $this->batch->update(['revision' => 1, 'staged_workflow' => true, 'survey_status' => 'awaiting_verification', 'entry_actor_ids' => [$this->admin->id]]);
        $this->post(route('mdb-workflow.survey.decision', $this->batch), ['revision' => $this->batch->revision, 'action' => 'approve'])->assertForbidden();
        $this->assertSame('awaiting_verification', $this->batch->fresh()->survey_status);
    }

    public function test_new_survey_requires_separate_pdf_and_gpx_uploads(): void
    {
        $this->post(route('mdb-workflow.store'), [
            'project_id' => $this->batch->project_id, 'feeder_id' => $this->batch->feeder_id,
            'survey_team_id' => $this->team->id, 'survey_date' => today()->toDateString(),
        ])->assertSessionHasErrors(['survey_pdf', 'gps_gpx']);
    }

    public function test_new_roles_keep_survey_verification_and_generation_separate(): void
    {
        $verifier = Role::findByName('survey_data_verifier');
        $generator = Role::findByName('mdb_generator');
        $mdbVerifier = Role::findByName('mdb_verifier');
        $this->assertTrue($verifier->hasPermissionTo('MdbWorkflow:SurveyVerify'));
        $this->assertFalse($verifier->hasPermissionTo('MdbWorkflow:Edit'));
        $this->assertTrue($generator->hasPermissionTo('MdbWorkflow:Generate'));
        $this->assertFalse($mdbVerifier->hasPermissionTo('MdbWorkflow:Generate'));
        $this->assertTrue($mdbVerifier->hasPermissionTo('MdbWorkflow:Analyze'));
    }

    public function test_staged_survey_blocks_processing_until_approved(): void
    {
        $this->batch->update(['revision' => 1, 'staged_workflow' => true]);
        $this->post(route('mdb-workflow.exports.store', $this->batch), ['revision' => $this->batch->revision, 'code' => 'BLOCKED'])->assertForbidden();
        $this->assertSame(0, $this->batch->transformers()->count());
    }

    public function test_staged_approved_survey_is_locked_against_operator_edits(): void
    {
        $this->batch->update(['revision' => 1, 'staged_workflow' => true, 'survey_status' => 'approved']);
        $this->post(route('mdb-workflow.entry.headers.store', $this->batch), ['revision' => $this->batch->revision, 'code' => 'BLOCKED', 'header' => []])->assertForbidden();
    }

    public function test_staged_return_requires_remarks_and_preserves_audit(): void
    {
        $this->batch->update(['revision' => 1, 'staged_workflow' => true, 'survey_status' => 'awaiting_verification']);
        $url = route('mdb-workflow.survey.decision', $this->batch);
        $this->post($url, ['revision' => $this->batch->revision, 'action' => 'return'])->assertSessionHasErrors('remarks');
        $this->post($url, ['revision' => $this->batch->revision, 'action' => 'return', 'remarks' => 'Correct waypoint references'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('returned', $this->batch->fresh()->survey_status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'mdb.survey_return']);
    }

    public function test_data_verifier_cannot_flag_or_return_a_survey(): void
    {
        $this->admin->assignRole('survey_data_verifier');
        $this->batch->update(['revision' => 1, 'staged_workflow' => true, 'survey_status' => 'awaiting_verification']);

        $this->view('mdb-workflow.workflow-actions', ['batch' => $this->batch, 'canVerify' => true])
            ->assertSee('Approve')
            ->assertDontSee('Flag Discrepancy')
            ->assertDontSee('Return for Correction');

        foreach (['flag', 'return'] as $action) {
            $this->post(route('mdb-workflow.survey.decision', $this->batch), [
                'revision' => 1, 'action' => $action, 'remarks' => 'Correction needed',
            ])->assertForbidden();
        }

        $this->assertSame('awaiting_verification', $this->batch->fresh()->survey_status);
        $this->assertSame(1, $this->batch->fresh()->revision);
    }

    private function replacementPdf(int $pages = 4): UploadedFile
    {
        $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Count '.$pages.' /Kids ['.implode(' ', array_map(fn ($i) => ($i + 3).' 0 R', range(0, $pages - 1))).'] >>'];
        for ($i = 0; $i < $pages; $i++) {
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << >> >>';
        }
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $start = strlen($pdf);
        $pdf .= 'xref'."\n0 ".count($offsets)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer << /Size '.count($offsets).' /Root 1 0 R >>'."\nstartxref\n".$start."\n%%EOF\n";

        return UploadedFile::fake()->createWithContent('readable-survey.pdf', $pdf);
    }

    private function replaceablePdfSource(): SourceFile
    {
        $file = $this->replacementPdf();
        $bytes = file_get_contents($file->getRealPath());
        Storage::disk('local')->put('original-survey.pdf', $bytes);

        return $this->batch->sources()->create(['kind' => 'pdf', 'disk' => 'local', 'path' => 'original-survey.pdf', 'original_name' => 'original-survey.pdf',
            'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes), 'mime' => 'application/pdf', 'version' => 1,
            'status' => 'ready', 'uploaded_by' => $this->admin->id, 'metadata' => ['page_count' => 4]]);
    }

    public function test_super_admin_replaces_pdf_after_three_pages_without_losing_entries(): void
    {
        $source = $this->replaceablePdfSource();
        $transformer = $this->batch->transformers()->create(['code' => 'KEEP-ENTRIES', 'header' => ['pdf_source_id' => $source->id,
            'pdf_start_page' => 1, 'pages' => [['source_pdf_id' => $source->id, 'page' => 3, 'role' => 'continuation', 'confirmed' => true]]]]);
        foreach (range(1, 3) as $page) {
            $row = $transformer->entryRows()->create(['client_uuid' => (string) Str::uuid(), 'save_uuid' => (string) Str::uuid(),
                'save_hash' => str_repeat('a', 64), 'pair_number' => $page, 'designation' => 'S', 'group_number' => '01', 'row_date' => '2026-10-09',
                'source_pdf_id' => $source->id, 'source_page' => $page, 'source_row' => '1', 'waypoint_reference' => '00'.$page,
                'conductors' => ['R' => 'A'], 'consumers' => ['rs' => 2]]);
        }
        $marker = PdfRow::create(['source_file_id' => $source->id, 'page' => 3, 'row_number' => 1,
            'bounds' => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 0.1], 'entered' => true, 'entry_row_id' => $row->id]);
        $line = PdfLine::create(['source_file_id' => $source->id, 'page' => 3, 'client_uuid' => (string) Str::uuid(),
            'start' => ['x' => 0, 'y' => 0.2], 'end' => ['x' => 1, 'y' => 0.2], 'created_by' => $this->admin->id]);
        $original = $row->fresh()->surveyData();
        $frozen = app(SnapshotService::class)->capture($this->batch, $this->admin->id);
        $frozenData = $frozen->snapshot;
        $this->get(route('mdb-workflow.show', $this->batch))->assertOk()->assertSee('Replace PDF / GPX');
        $this->put(route('mdb-workflow.sources.replace', [$this->batch, $source]), ['revision' => 1, 'reason' => 'Page four was unreadable', 'file' => $this->replacementPdf()])
            ->assertRedirect(route('mdb-workflow.show', $this->batch))->assertSessionHasNoErrors();
        $source->refresh();
        $this->assertSame(2, $source->version);
        $this->assertSame('ready', $source->status);
        $this->assertSame(4, $source->metadata['page_count']);
        $this->assertSame($original, $row->fresh()->surveyData());
        $this->assertSame(3, $transformer->entryRows()->count());
        $this->assertSame($source->id, $transformer->fresh()->header['pdf_source_id']);
        $this->assertTrue($marker->fresh()->entered);
        $this->assertSame($source->id, $line->fresh()->source_file_id);
        $this->assertSame($frozenData, $frozen->fresh()->snapshot);
        $this->assertSame(2, $this->batch->fresh()->revision);
        Storage::disk('local')->assertExists('original-survey.pdf');
        Storage::disk('local')->assertExists($source->path);
        Storage::disk('local')->assertExists($source->metadata['replacement_history'][0]['archive_path']);
        $this->get(route('mdb-workflow.source', [$this->batch, $source, 'version' => 1, 'download' => 1]))->assertOk()->assertDownload('original-survey.pdf');
        $this->get(route('mdb-workflow.source', [$this->batch, $source]))->assertOk();
        $this->get(route('mdb-workflow.show', $this->batch))->assertOk()->assertSee('Previous versions')->assertSee('readable-survey.pdf');
        $this->assertDatabaseHas('audit_logs', ['action' => 'mdb.source_replaced', 'user_id' => $this->admin->id]);
    }

    public function test_source_replacement_rejects_short_invalid_or_wrong_type_pdfs_without_changing_the_batch(): void
    {
        $source = $this->replaceablePdfSource();
        $this->batch->transformers()->create(['code' => 'PAGE-THREE', 'header' => ['pages' => [['source_pdf_id' => $source->id, 'page' => 3]]]]);
        foreach ([$this->replacementPdf(1), UploadedFile::fake()->createWithContent('invalid.pdf', '%PDF-broken'),
            UploadedFile::fake()->createWithContent('wrong.gpx', $this->gpx())] as $file) {
            $this->putJson(route('mdb-workflow.sources.replace', [$this->batch, $source]), ['revision' => 1, 'reason' => 'Fix an unreadable page', 'file' => $file])
                ->assertUnprocessable()->assertJsonValidationErrors('file');
            $this->assertSame(1, $source->fresh()->version);
            $this->assertSame(1, $this->batch->fresh()->revision);
            $this->assertSame(['original-survey.pdf'], Storage::disk('local')->allFiles());
        }
    }

    public function test_source_replacement_rejects_stale_revision_cross_batch_and_processing_sources(): void
    {
        $source = $this->replaceablePdfSource();
        $url = route('mdb-workflow.sources.replace', [$this->batch, $source]);
        $this->putJson($url, ['revision' => 0, 'reason' => 'Fix source PDF', 'file' => $this->replacementPdf()])->assertUnprocessable()->assertJsonValidationErrors('revision');
        $source->update(['status' => 'queued']);
        $this->putJson($url, ['revision' => 1, 'reason' => 'Fix source PDF', 'file' => $this->replacementPdf()])->assertUnprocessable()->assertJsonValidationErrors('file');
        $other = $this->batch->replicate();
        $other->save();
        $this->put(route('mdb-workflow.sources.replace', [$other, $source]), ['revision' => 1, 'reason' => 'Fix source PDF', 'file' => $this->replacementPdf()])->assertNotFound();
        $this->assertSame(1, $source->fresh()->version);
        $this->assertSame(1, $this->batch->fresh()->revision);
    }

    public function test_source_replacement_is_hidden_and_forbidden_for_every_non_admin_role(): void
    {
        $source = $this->replaceablePdfSource();
        foreach (UserRole::cases() as $role) {
            if ($role === UserRole::SuperAdmin) {
                continue;
            }
            $user = User::factory()->create(['role' => $role]);
            $this->team->members()->attach($user);
            $this->actingAs($user)->put(route('mdb-workflow.sources.replace', [$this->batch, $source]),
                ['revision' => 1, 'reason' => 'Replace source PDF', 'file' => $this->replacementPdf()])->assertForbidden();
            $this->post(route('mdb-workflow.sources.store', $this->batch), ['revision' => 1, 'parent_source_id' => $source->id,
                'file' => $this->replacementPdf()])->assertForbidden();
            $this->get(route('mdb-workflow.source', [$this->batch, $source, 'version' => 99]))->assertForbidden();
            if ($user->can('mdb-workflow.view')) {
                $this->get(route('mdb-workflow.show', $this->batch))->assertOk()->assertDontSee('Replace PDF / GPX');
            }
        }
        $this->assertSame(1, $source->fresh()->version);
    }

    public function test_super_admin_replaces_gpx_and_preserves_waypoint_ids_and_saved_source_links(): void
    {
        $source = $this->source();
        (new ProcessSourceFile($source->id))->handle(app(GpxParser::class), app(SnapshotService::class));
        $point = $source->waypoints()->where('name', '0001')->firstOrFail();
        $transformer = $this->batch->transformers()->create(['code' => 'GPS-KEEP', 'source_waypoint_id' => $point->id]);
        $section = $transformer->sections()->create(['start_waypoint_id' => $point->id, 'end_waypoint_id' => $point->id, 'start_source_file_id' => $source->id, 'end_source_file_id' => $source->id]);
        $gpx = str_replace('30.464656', '30.565656', $this->gpx());
        $gpx = str_replace('</g:gpx>', '<g:wpt lat="30.6" lon="71.8"><g:name>NEW</g:name></g:wpt></g:gpx>', $gpx);
        $this->put(route('mdb-workflow.sources.replace', [$this->batch, $source]), ['revision' => $this->batch->fresh()->revision,
            'reason' => 'Corrected GPS coordinates', 'file' => UploadedFile::fake()->createWithContent('corrected.gpx', $gpx)])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(30.565656, $point->fresh()->latitude);
        $this->assertSame($point->id, $transformer->fresh()->source_waypoint_id);
        $this->assertSame($point->id, $section->fresh()->start_waypoint_id);
        $this->assertSame($source->id, $section->fresh()->end_source_file_id);
        $this->assertSame(3, $source->waypoints()->count());
        $this->assertSame(2, $source->fresh()->version);
        $this->getJson(route('mdb-workflow.entry.data', $this->batch))->assertOk()->assertJsonMissingPath('sources.0.metadata.replacement_history');
    }

    public function test_gpx_replacement_rejects_missing_waypoints_and_rolls_back_the_entire_change(): void
    {
        $source = $this->source();
        (new ProcessSourceFile($source->id))->handle(app(GpxParser::class), app(SnapshotService::class));
        $before = $source->waypoints()->get()->toArray();
        $revision = $this->batch->fresh()->revision;
        $files = Storage::disk('local')->allFiles();
        $gpx = str_replace(['30.464656', '<g:name>SSS</g:name>'], ['30.565656', '<g:name>CHANGED</g:name>'], $this->gpx());
        $this->putJson(route('mdb-workflow.sources.replace', [$this->batch, $source]), ['revision' => $revision,
            'reason' => 'Correct GPS source', 'file' => UploadedFile::fake()->createWithContent('corrected.gpx', $gpx)])->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame($before, $source->waypoints()->get()->toArray());
        $this->assertSame($revision, $this->batch->fresh()->revision);
        $this->assertSame(1, $source->fresh()->version);
        $this->assertSame($files, Storage::disk('local')->allFiles());
    }

    public function test_source_replacement_reopens_verified_surveys_and_clears_verification(): void
    {
        $source = $this->replaceablePdfSource();
        $transformer = $this->batch->transformers()->create(['code' => 'REVIEW-AGAIN', 'header' => ['manually_verified' => true]]);
        $frozen = app(SnapshotService::class)->capture($this->batch, $this->admin->id);
        $this->batch->update(['staged_workflow' => true, 'survey_status' => 'approved', 'status' => 'approved', 'approved_revision_id' => $frozen->id,
            'survey_verifier_id' => $this->admin->id, 'survey_verified_at' => now(), 'entry_completed_at' => now()]);
        $template = Template::create(['code' => 'replacement', 'version' => '1', 'path' => 'unused', 'sha256' => str_repeat('a', 64), 'synergee_version' => '5']);
        $export = ExportJob::create(['batch_id' => $this->batch->id, 'revision_id' => $frozen->id, 'template_id' => $template->id,
            'idempotency_key' => str_repeat('e', 64), 'status' => 'generated', 'mapping_version' => '1', 'requested_by' => $this->admin->id]);
        DB::table('mdb_review_checks')->insert(['batch_id' => $this->batch->id, 'transformer_id' => $transformer->id,
            'reviewer_id' => $this->admin->id, 'field_key' => 'header.code', 'value_hash' => str_repeat('a', 64)]);
        $this->put(route('mdb-workflow.sources.replace', [$this->batch, $source]), ['revision' => 1, 'reason' => 'Fix illegible scan', 'file' => $this->replacementPdf()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('returned', $this->batch->fresh()->survey_status);
        $this->assertNull($this->batch->fresh()->approved_revision_id);
        $this->assertNull($this->batch->fresh()->entry_completed_at);
        $this->assertNull($this->batch->fresh()->survey_verified_at);
        $this->assertFalse($transformer->fresh()->header['manually_verified']);
        $this->assertDatabaseCount('mdb_review_checks', 0);
        $this->assertNotNull($export->fresh()->superseded_at);
    }

    public function test_source_replacement_preserves_successive_versions_with_drive_storage_enabled(): void
    {
        config(['drive_storage.enabled' => true]);
        $source = $this->replaceablePdfSource();
        foreach ([1, 2] as $version) {
            $this->put(route('mdb-workflow.sources.replace', [$this->batch, $source]), ['revision' => $version,
                'reason' => 'A clearer source scan', 'file' => $this->replacementPdf()])->assertRedirect()->assertSessionHasNoErrors();
        }
        $source->refresh();
        $this->assertSame(3, $source->version);
        $this->assertCount(2, $source->metadata['replacement_history']);
        $this->assertNotNull($source->drive_stored_file_id);
        $this->get(route('mdb-workflow.source', [$this->batch, $source]))->assertOk();
        foreach ([1, 2] as $version) {
            $this->get(route('mdb-workflow.source', [$this->batch, $source, 'version' => $version]))->assertOk();
        }
    }

    public function test_gpx_replacement_matches_repeated_names_by_time_even_when_file_order_changes(): void
    {
        $xml = '<gpx xmlns="http://www.topografix.com/GPX/1/1"><wpt lat="30" lon="71"><name>001</name><time>2026-10-09T08:00:00Z</time></wpt><wpt lat="31" lon="72"><name>001</name><time>2026-10-10T08:00:00Z</time></wpt></gpx>';
        $this->post(route('mdb-workflow.sources.store', $this->batch), ['revision' => 1,
            'file' => UploadedFile::fake()->createWithContent('dates.gpx', $xml)])->assertRedirect()->assertSessionHasNoErrors();
        $source = $this->batch->sources()->firstOrFail();
        (new ProcessSourceFile($source->id))->handle(app(GpxParser::class), app(SnapshotService::class));
        $points = $source->waypoints()->orderBy('id')->get();
        $replacement = '<gpx xmlns="http://www.topografix.com/GPX/1/1"><wpt lat="31.5" lon="72"><name>001</name><time>2026-10-10T08:00:00Z</time></wpt><wpt lat="30.5" lon="71"><name>001</name><time>2026-10-09T08:00:00Z</time></wpt></gpx>';
        $this->put(route('mdb-workflow.sources.replace', [$this->batch, $source]), ['revision' => $this->batch->fresh()->revision,
            'reason' => 'Corrected dated GPS readings', 'file' => UploadedFile::fake()->createWithContent('dates-new.gpx', $replacement)])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(30.5, $points[0]->fresh()->latitude);
        $this->assertEquals(31.5, $points[1]->fresh()->latitude);
        $ambiguous = str_replace('2026-10-09T08:00:00Z', '2026-10-10T08:00:00Z', $replacement);
        $this->putJson(route('mdb-workflow.sources.replace', [$this->batch, $source]), ['revision' => $this->batch->fresh()->revision,
            'reason' => 'Ambiguous repeated GPS readings', 'file' => UploadedFile::fake()->createWithContent('ambiguous.gpx', $ambiguous)])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->assertSame(2, $source->fresh()->version);
    }

    private function source(): SourceFile
    {
        $this->post(route('mdb-workflow.sources.store', $this->batch), ['revision' => $this->batch->fresh()->revision,
            'file' => UploadedFile::fake()->createWithContent('survey.gpx', $this->gpx())])->assertSessionHasNoErrors()->assertRedirect();

        return $this->batch->sources()->latest('id')->firstOrFail();
    }

    public function test_names_namespaces_elevation_and_utc_timestamp_are_preserved_and_job_is_idempotent(): void
    {
        $source = $this->source();
        Queue::assertPushed(ProcessSourceFile::class);
        $job = new ProcessSourceFile($source->id);
        $job->handle(app(GpxParser::class), app(SnapshotService::class));
        $job->handle(app(GpxParser::class), app(SnapshotService::class));
        $this->assertDatabaseCount('mdb_workflow_waypoints', 2);
        $point = $source->waypoints()->where('name', '0001')->firstOrFail();
        $this->assertSame('0001', $point->name);
        $this->assertSame('2025-08-23T08:15:32+00:00', $point->recorded_at->toIso8601String());
        $this->assertSame('13:15:32', $point->recorded_at->timezone('Asia/Karachi')->format('H:i:s'));
        $this->assertEquals(123.4, $point->elevation);
        $this->assertSame('Transformer', $point->description);
        $this->assertStringContainsString('<g:name>0001</g:name>', $point->original_entry['xml']);
        $this->assertSame('ready', $source->fresh()->status);
        $this->assertSame(3, $this->batch->fresh()->revision);
    }

    public function test_uploaded_sources_are_private_hashed_versioned_and_only_batch_members_can_download(): void
    {
        $source = $this->source();
        Storage::disk('local')->assertExists($source->path);
        $this->assertSame(hash('sha256', $this->gpx()), $source->sha256);
        $this->post(route('mdb-workflow.sources.store', $this->batch), ['revision' => 2, 'parent_source_id' => $source->id,
            'file' => UploadedFile::fake()->createWithContent('replacement.gpx', $this->gpx())])->assertSessionHasNoErrors();
        $new = $this->batch->sources()->latest('id')->first();
        $this->assertSame(2, $new->version);
        $this->assertSame($source->id, $new->parent_source_id);
        Storage::disk('local')->assertExists($source->path);
        $creator = User::factory()->create(['role' => UserRole::MdbTeamUser]);
        $this->actingAs($creator)->get(route('mdb-workflow.source', [$this->batch, $source]))->assertForbidden();
        $mdbTeam = MdbTeam::create(['project_id' => $this->batch->project_id, 'code' => 'MDB1', 'name' => 'Creation', 'status' => 'active']);
        $mdbTeam->members()->attach($creator);
        $this->get(route('mdb-workflow.source', [$this->batch, $source]))->assertOk()->assertDownload('survey.gpx');
        $this->post(route('mdb-workflow.transition', $this->batch), ['revision' => 3, 'action' => 'approve'])->assertForbidden();
        $survey = User::factory()->create(['role' => UserRole::SurveyTeamLeader]);
        $this->team->members()->attach($survey);
        $this->actingAs($survey)->post(route('mdb-workflow.transformers.store', $this->batch), ['revision' => 3, 'code' => 'X'])->assertForbidden();
    }

    public function test_malformed_and_disguised_sources_are_rejected_before_private_storage(): void
    {
        foreach ([['evil.gpx', '<!DOCTYPE gpx [<!ENTITY e SYSTEM "file:///secret">]><gpx/>'], ['fake.pdf', 'not a PDF']] as [$name, $body]) {
            $this->post(route('mdb-workflow.sources.store', $this->batch), ['revision' => 1, 'file' => UploadedFile::fake()->createWithContent($name, $body)])->assertSessionHasErrors();
        }
        $this->assertDatabaseCount('mdb_workflow_sources', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_parser_reports_duplicate_and_conflicting_coordinates_without_discarding_provenance(): void
    {
        $xml = '<gpx xmlns="http://www.topografix.com/GPX/1/0"><wpt lat="30" lon="72"><name>01</name></wpt><wpt lat="30" lon="72"><name>01</name></wpt><wpt lat="31" lon="72"><name>01</name></wpt></gpx>';
        $result = app(GpxParser::class)->parse($xml);
        $this->assertCount(3, $result['waypoints']);
        $this->assertSame(['duplicate_waypoint', 'conflicting_coordinates'], array_column($result['warnings'], 'code'));
    }

    public function test_stale_edits_do_not_create_sections_or_invalidate_a_current_revision(): void
    {
        $this->batch->update(['revision' => 7]);
        $this->post(route('mdb-workflow.transformers.store', $this->batch), ['revision' => 6, 'code' => 'T-STALE'])->assertSessionHasErrors('revision');
        $this->assertDatabaseCount('mdb_workflow_transformers', 0);
        $this->assertSame(7, $this->batch->fresh()->revision);
    }

    public function test_approval_is_revision_bound_and_editing_data_supersedes_exports(): void
    {
        $this->mock(NetworkValidator::class, fn ($mock) => $mock->shouldReceive('validate')->andReturn(['valid' => true, 'errors' => [], 'warnings' => [], 'topology' => []]));
        $transformer = NetworkTransformer::create(['batch_id' => $this->batch->id, 'code' => 'T-01', 'capacity_kva' => 100]);
        $this->post(route('mdb-workflow.transition', $this->batch), ['revision' => 1, 'action' => 'review'])->assertSessionHasNoErrors();
        $this->post(route('mdb-workflow.transition', $this->batch), ['revision' => 1, 'action' => 'approve'])->assertSessionHasNoErrors();
        $approved = $this->batch->fresh()->approvedRevision;
        $this->assertNotNull($approved);
        $this->assertSame(1, $approved->number);
        $template = Template::create(['code' => 'fixture', 'version' => '1', 'path' => 'unused', 'sha256' => str_repeat('a', 64), 'synergee_version' => '5']);
        $export = ExportJob::create(['batch_id' => $this->batch->id, 'revision_id' => $approved->id, 'template_id' => $template->id,
            'idempotency_key' => str_repeat('e', 64), 'status' => 'generated', 'mapping_version' => '1', 'requested_by' => $this->admin->id]);
        $this->put(route('mdb-workflow.transformers.update', [$this->batch, $transformer]), ['revision' => 1, 'code' => 'T-01', 'capacity_kva' => 125,
            'header' => ['manually_verified' => '1']])->assertSessionHasNoErrors();
        $this->assertNull($this->batch->fresh()->approved_revision_id);
        $this->assertSame(2, $this->batch->fresh()->revision);
        $this->assertNotNull($export->fresh()->superseded_at);
        $this->assertEquals(100, $approved->fresh()->snapshot['transformers'][0]['capacity_kva']);
        $this->get(route('mdb-workflow.exports.download', $export))->assertStatus(409);
    }

    public function test_failed_critical_validation_prevents_approval_and_rejection_requires_comment(): void
    {
        $this->batch->update(['status' => 'awaiting_verification']);
        $this->post(route('mdb-workflow.transition', $this->batch), ['revision' => 1, 'action' => 'approve'])->assertSessionHasErrors('validation');
        $this->assertNull($this->batch->fresh()->approved_revision_id);
        $this->post(route('mdb-workflow.transition', $this->batch), ['revision' => 1, 'action' => 'reject'])->assertSessionHasErrors('comment');
        $this->post(route('mdb-workflow.transition', $this->batch), ['revision' => 1, 'action' => 'reject', 'comment' => 'Missing coordinates 878 and 879'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $this->batch->fresh()->status);
        $this->assertDatabaseHas('mdb_workflow_decisions', ['decision' => 'reject', 'comments' => 'Missing coordinates 878 and 879']);
    }

    public function test_coordinate_corrections_preserve_original_and_require_verifier_permission(): void
    {
        $source = $this->source();
        (new ProcessSourceFile($source->id))->handle(app(GpxParser::class), app(SnapshotService::class));
        $point = $source->waypoints()->first();
        $original = $point->latitude;
        $this->post(route('mdb-workflow.waypoints.corrections.store', [$this->batch, $point]), ['revision' => 3, 'latitude' => 30.5,
            'longitude' => 71.9, 'reason' => 'Measured replacement GPS coordinate', 'evidence' => 'Inspection log 101'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($original, $point->fresh()->latitude);
        $this->assertEquals(30.5, $point->fresh()->correction['latitude']);
        $this->assertSame($this->admin->id, $point->fresh()->correction_approved_by);
    }

    public function test_starting_elevation_correction_preserves_original_and_axes_and_requires_revision_and_verifier(): void
    {
        $choice = ['version' => 1, 'source' => 'registered_transformer', 'registered_transformer_id' => 42,
            'latitude' => 34.3473424, 'longitude' => 73.1928082, 'elevation' => 0];
        $transformer = $this->batch->transformers()->create(['code' => 'ELEVATION-TEST',
            'header' => ['registered_transformer_id' => 42, 'starting_pole_coordinates' => $choice]]);
        $url = route('mdb-workflow.transformers.starting-elevation', [$this->batch, $transformer]);
        $this->post($url, ['revision' => 1, 'elevation' => null, 'reason' => 'KMZ altitude is an unknown placeholder', 'evidence' => 'Client source note 12',
            'latitude' => 0, 'longitude' => 0])->assertRedirect()->assertSessionHasNoErrors();
        $updated = $transformer->fresh()->header['starting_pole_coordinates'];
        $this->assertNull($updated['elevation']);
        $this->assertSame(0, $updated['source_elevation']);
        $this->assertSame($choice['latitude'], $updated['latitude']);
        $this->assertSame($choice['longitude'], $updated['longitude']);
        $this->assertSame($this->admin->id, $updated['elevation_correction']['approved_by']);
        $this->assertSame(2, $this->batch->fresh()->revision);
        $this->assertNull($this->batch->fresh()->approved_revision_id);
        $this->post($url, ['revision' => 1, 'elevation' => 1006, 'reason' => 'Stale correction request', 'evidence' => 'Field log'])->assertRedirect()->assertSessionHasErrors('revision');
        $this->post($url, ['revision' => 2, 'elevation' => 20000, 'reason' => 'Invalid source altitude', 'evidence' => 'Field log'])->assertSessionHasErrors('elevation');
        $this->get(route('mdb-workflow.advanced', [$this->batch, 'transformer_id' => $transformer->id]))->assertOk()->assertSee('Starting pole elevation')->assertSee('Record correction and invalidate previous approval');
        $this->actingAs(User::factory()->create(['role' => UserRole::Surveyor]));
        $this->post($url, ['revision' => 2, 'elevation' => 1006, 'reason' => 'Unauthorized correction', 'evidence' => 'Field log'])->assertForbidden();
    }

    public function test_saved_pdf_elevation_conflict_is_in_editor_and_blocks_completion_until_corrected(): void
    {
        $source = $this->source();
        (new ProcessSourceFile($source->id))->handle(app(GpxParser::class), app(SnapshotService::class));
        $point = $source->waypoints()->first();
        $point->update(['elevation' => 1006.3679]);
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/r754-elevation-conflict.json')), true);
        $header = $fixture['transformer']['header'];
        $header['registered_transformer_id'] = 42;
        $header['starting_pole_coordinates'] = ['version' => 1, 'source' => 'registered_transformer', 'registered_transformer_id' => 42,
            'latitude' => (float) $point->latitude, 'longitude' => (float) $point->longitude, 'elevation' => 0,
            'elevation_correction' => ['approved_by' => $this->admin->id, 'approved_at' => '2026-12-14', 'evidence' => 'Explicitly verified elevation zero']];
        $transformer = $this->batch->transformers()->create(['code' => 'ELEVATION-ENTRY', 'header' => $header, 'capacity_kva' => 200, 'source_waypoint_id' => $point->id]);
        $section = $transformer->sections()->create(['start_reference' => '398', 'end_reference' => $point->name, 'original_entry' => ['entry_rows_managed' => true, 'entry_pair_number' => 1]]);
        foreach ($fixture['transformer']['entry_rows'] as $row) {
            unset($row['id'], $row['consumer_phases']);
            $row['save_uuid'] = (string) \Illuminate\Support\Str::uuid();
            $row['save_hash'] = hash('sha256', json_encode($row));
            $row['section_id'] = $section->id;
            $row['transformer_id'] = $transformer->id;
            $row['source_pdf_id'] = null;
            $row['gpx_source_id'] = $row['designation'] === 'E' ? $source->id : null;
            if ($row['designation'] === 'E') {
                $row['waypoint_reference'] = $point->name;
            }
            $transformer->entryRows()->create($row);
        }
        $service = app(EntryService::class);
        $editor = $service->editorData($this->batch->fresh());
        $this->assertNotEmpty($editor['span_length_reviews'][0]['messages']);
        $this->assertContains('span_elevation_conflict', array_column($editor['issues'], 'code'));
        try {
            $service->assertComplete($this->batch->fresh());
            $this->fail('A flagged span must not be submitted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Elevation changes', implode(' ', $exception->errors()['rows']));
        }
        $this->get(route('mdb-workflow.show', [$this->batch, 'transformer_id' => $transformer->id]))->assertOk()->assertSee('entry-span-elevation-warning', false)->assertSee('entry-span-lengths', false);
        $configuration = Configuration::firstOrCreate(['project_id' => $this->batch->project_id], ['revision' => 1, 'settings' => []]);
        $settings = $configuration->settings ?? [];
        $previousSettings = $settings;
        $settings['engineering']['length_method'] = 'horizontal';
        $configuration->update(['settings' => $settings]);
        $horizontalEditor = $service->editorData($this->batch->fresh());
        $this->assertSame('horizontal', $horizontalEditor['length_method']);
        $this->assertSame('horizontal', $horizontalEditor['elevation_review_limits']['lengthMethod']);
        $this->assertFalse($horizontalEditor['span_length_reviews'][0]['blocking']);
        $this->assertNotEmpty($horizontalEditor['span_length_reviews'][0]['messages']);
        $this->assertNotContains('span_elevation_conflict', array_column($horizontalEditor['issues'], 'code'));
        $configuration->update(['settings' => $previousSettings]);
        $section = $service->synchronizePair($transformer, 1);
        $section->update(['measured_length_m' => 5.2, 'measured_length_reason' => 'Field tape measurement', 'length_approved_by' => $this->admin->id]);
        $service->synchronizePair($transformer, 1);
        $this->assertSame($this->admin->id, $section->fresh()->length_approved_by, 'Unchanged resynchronization must preserve measured-length approval.');
        $this->assertNotContains('span_elevation_conflict', array_column($service->issues($this->batch->fresh()), 'code'));
        $transformer->entryRows()->where('designation', 'E')->first()->update(['waypoint_reference' => '002']);
        $service->synchronizePair($transformer, 1);
        $this->assertNull($section->fresh()->length_approved_by, 'A changed physical endpoint needs fresh measurement approval.');
    }

    public function test_approved_gpx_elevation_correction_keeps_raw_source_and_survives_a_later_coordinate_only_correction(): void
    {
        $source = $this->source();
        (new ProcessSourceFile($source->id))->handle(app(GpxParser::class), app(SnapshotService::class));
        $point = $source->waypoints()->first();
        $raw = $point->elevation;
        $url = route('mdb-workflow.waypoints.corrections.store', [$this->batch, $point]);
        $payload = ['latitude' => $point->latitude, 'longitude' => $point->longitude, 'reason' => 'Resurveyed elevation evidence', 'evidence' => 'Field log 123'];
        $this->post($url, $payload + ['revision' => 3, 'elevation' => 1012.5])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(1012.5, $point->fresh()->correction['elevation']);
        $this->assertSame($raw, $point->fresh()->elevation);
        $this->post($url, $payload + ['revision' => 4])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(1012.5, $point->fresh()->correction['elevation']);
    }

    public function test_advanced_review_shows_horizontal_and_elevation_adjusted_lengths_and_fallback(): void
    {
        $transformer = $this->batch->transformers()->create(['code' => 'TX-elevation', 'capacity_kva' => 100]);
        $edge = ['section_id' => 1, 'start_waypoint_id' => 1, 'end_waypoint_id' => 2,
            'horizontal_length_m' => 30, 'estimated_length_m' => sqrt(1000) * 1.025, 'length_m' => sqrt(1000) * 1.025,
            'length_kind' => 'endpoint_estimate', 'elevation_status' => 'elevation_adjusted',
            'span_length_m' => sqrt(1000), 'sag_allowance_percent' => 2.5, 'sag_addition_m' => sqrt(1000) * 0.025, 'sag_status' => 'applied'];
        $this->mock(NetworkValidator::class)->shouldReceive('validate')->andReturn(['valid' => true,
            'errors' => [], 'warnings' => [], 'topology' => [['transformer_id' => $transformer->id, 'nodes' => [],
                'sections' => [$edge, array_replace($edge, ['section_id' => 2, 'estimated_length_m' => 30,
                    'length_m' => 30, 'span_length_m' => 30, 'sag_allowance_percent' => null, 'sag_addition_m' => 0,
                    'sag_status' => 'not_configured', 'elevation_status' => 'horizontal_missing_elevation'])]]]]);
        $this->get(route('mdb-workflow.advanced', $this->batch))->assertOk()
            ->assertSee('Horizontal estimate (m)')->assertSee('Calculated span (m)')->assertSee('31.62')
            ->assertSee('Elevation adjusted')->assertSee('Horizontal; elevation missing')
            ->assertSee('Sag allowance')->assertSee('2.50%')->assertSee('32.41')->assertSee('Not configured');
    }

    public function test_dashboard_simple_entry_and_advanced_records_render_with_project_configuration(): void
    {
        $this->source();
        $transformer = NetworkTransformer::create(['batch_id' => $this->batch->id, 'code' => 'T-4221215879', 'capacity_kva' => 100]);
        Storage::disk('local')->put('fixture.pdf', '%PDF-1.4 fixture');
        $pdf = SourceFile::create(['batch_id' => $this->batch->id, 'kind' => 'pdf', 'path' => 'fixture.pdf', 'original_name' => 'fixture.pdf', 'sha256' => hash('sha256', '%PDF-1.4 fixture'),
            'bytes' => 16, 'mime' => 'application/pdf', 'uploaded_by' => $this->admin->id, 'status' => 'ready', 'metadata' => ['page_count' => 27]]);
        $section = $transformer->sections()->create(['start_reference' => '878', 'end_reference' => '879', 'source_pdf_id' => $pdf->id, 'source_page' => 1, 'source_row' => '1-2',
            'phases' => ['R', 'N'], 'conductors' => ['R' => 'ANT', 'N' => 'ANT'], 'original_entry' => ['manually_verified' => true], 'measured_length_m' => 5, 'measured_length_reason' => 'Field log']);
        $section->consumers()->create(['category' => 'rs', 'count' => 1, 'original_value' => '1', 'demand' => ['method' => 'measured', 'evidence' => 'log', 'phase_values' => ['R' => ['customers' => 1, 'kw' => 1, 'kvar' => 0, 'kva' => 1]]]]);
        $transformer->pvRecords()->create(['section_id' => $section->id, 'reference' => 'PV-01', 'installed_capacity_kw' => 1, 'remarks' => 'Verified source fixture']);
        $export = $this->approvedExport();
        $export->validations()->create(['recorded_by' => $this->admin->id, 'status' => 'downloaded']);
        $this->get(route('mdb-workflow.index'))->assertOk()->assertSee('MDB creation')->assertSee('MDB project')
            ->assertSee('Transformer No.:')->assertSee('T-4221215879');
        $this->get(route('mdb-workflow.show', $this->batch))->assertOk()->assertSee('T-4221215879')->assertSee('Save &amp; Add Next', false)->assertSee('Continue Current Transformer')->assertSee('878')->assertSee('879');
        $this->get(route('mdb-workflow.advanced', $this->batch))->assertOk()->assertSee('MDB export worker not configured')->assertSee('PV-01')->assertSee('878')->assertSee('879');
        $this->get(route('mdb-workflow.create'))->assertOk();
        $this->get(route('mdb-workflow.config', $this->batch->project))->assertOk();
    }

    public function test_batch_deletion_preserves_the_reusable_drive_archive_and_staging(): void
    {
        config(['drive_storage.enabled' => false]);
        $source = $this->source();
        config(['drive_storage.enabled' => true]);
        $storage = app(FileStorage::class);
        $archive = $storage->register($source->disk, $source->path, $source->original_name, $source->mime, []);
        $source->update(['drive_stored_file_id' => $archive->id]);

        $this->delete(route('mdb-workflow.destroy', $this->batch), ['confirmed' => '1'])
            ->assertRedirect(route('mdb-workflow.index'))->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('mdb_workflow_batches', ['id' => $this->batch->id]);
        $this->assertDatabaseHas('drive_stored_files', ['id' => $archive->id]);
        $this->assertDatabaseHas('drive_file_hash_claims', ['sha256' => $archive->sha256, 'drive_stored_file_id' => $archive->id]);
        Storage::disk('local')->assertExists($archive->local_path);
    }

    public function test_super_admin_can_delete_pdf_entry_and_audit_it_without_touching_an_unrelated_batch(): void
    {
        $source = $this->source();
        (new ProcessSourceFile($source->id))->handle(app(GpxParser::class), app(SnapshotService::class));
        $transformer = $this->batch->transformers()->create(['code' => 'DELETE-TX-01', 'capacity_kva' => 100,
            'source_waypoint_id' => $source->waypoints()->firstOrFail()->id]);
        $pdfPath = 'fixture/delete-entry.pdf';
        Storage::disk('local')->put($pdfPath, '%PDF-1.4 entry to delete');
        $this->batch->sources()->create(['kind' => 'pdf', 'disk' => 'local', 'path' => $pdfPath, 'original_name' => 'entry-to-delete.pdf',
            'sha256' => hash('sha256', '%PDF-1.4 entry to delete'), 'bytes' => 24, 'mime' => 'application/pdf', 'uploaded_by' => $this->admin->id, 'status' => 'ready']);
        $unrelated = SurveyBatch::create(['project_id' => $this->batch->project_id, 'feeder_id' => $this->batch->feeder_id,
            'survey_team_id' => $this->batch->survey_team_id, 'survey_date' => '2026-10-10', 'created_by' => $this->admin->id]);

        $this->get(route('mdb-workflow.index'))->assertOk()->assertSee('Delete')->assertSee('entry-to-delete.pdf');
        $this->delete(route('mdb-workflow.destroy', $this->batch), ['confirmed' => '1'])->assertRedirect(route('mdb-workflow.index'))
            ->assertSessionHas('success', 'PDF data entry Batch #'.$this->batch->id.' was permanently deleted.');

        $this->assertDatabaseMissing('mdb_workflow_batches', ['id' => $this->batch->id]);
        $this->assertDatabaseMissing('mdb_workflow_sources', ['id' => $source->id]);
        $this->assertDatabaseMissing('mdb_workflow_transformers', ['id' => $transformer->id]);
        $this->assertDatabaseHas('mdb_workflow_batches', ['id' => $unrelated->id]);
        Storage::disk('local')->assertMissing($pdfPath);
        $log = AuditLog::where('action', 'mdb.pdf_entry_deleted')->sole();
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame($this->batch->id, $log->auditable_id);
        $this->assertContains('entry-to-delete.pdf', $log->old_values['pdf_files']);
        $this->assertTrue($log->created_at !== null);
    }

    public function test_only_super_admin_can_see_or_call_pdf_entry_delete(): void
    {
        $this->get(route('mdb-workflow.index'))->assertOk()->assertSee('Delete');

        $manager = User::factory()->create(['role' => UserRole::ProjectManager]);
        $this->actingAs($manager)->get(route('mdb-workflow.index'))->assertOk()->assertDontSee('mdb-workflow.destroy');

        foreach (UserRole::cases() as $role) {
            if ($role === UserRole::SuperAdmin) {
                continue;
            }
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->delete(route('mdb-workflow.destroy', $this->batch), ['confirmed' => '1'])->assertForbidden();
            $this->assertDatabaseHas('mdb_workflow_batches', ['id' => $this->batch->id]);
        }
    }

    public function test_pdf_entry_delete_requires_confirmation_and_leaves_entry_unchanged(): void
    {
        $this->delete(route('mdb-workflow.destroy', $this->batch))->assertSessionHasErrors('confirmed');
        $this->assertDatabaseHas('mdb_workflow_batches', ['id' => $this->batch->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'mdb.pdf_entry_deleted']);
    }

    public function test_configuration_updates_preserve_frozen_batch_and_revision(): void
    {
        $config = Configuration::create(['project_id' => $this->batch->project_id, 'epsg' => 32643, 'settings' => ['frequency_hz' => 50]]);
        $revision = app(SnapshotService::class)->capture($this->batch, $this->admin->id);
        $this->batch->update(['approved_revision_id' => $revision->id, 'status' => 'approved']);
        $this->put(route('mdb-workflow.config.update', $this->batch->project), ['revision' => 1, 'epsg' => 32642,
            'settings_json' => '{"frequency_hz":50}', 'load_assumptions_json' => '{"method":"measured"}', 'approved' => '1', 'reason' => 'Engineer reviewed coordinate zone'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($revision->id, $this->batch->fresh()->approved_revision_id);
        $this->assertSame($revision->number, $this->batch->fresh()->revision);
        $this->assertSame(32643, $revision->fresh()->snapshot['configuration']['epsg']);
    }

    public function test_frozen_revisions_cannot_be_overwritten(): void
    {
        $revision = app(SnapshotService::class)->capture($this->batch, $this->admin->id);
        $this->expectException(\LogicException::class);
        $revision->update(['sha256' => str_repeat('f', 64)]);
    }

    public function test_custom_analysis_role_survives_profile_updates_and_primary_role_changes(): void
    {
        $user = User::factory()->create(['role' => UserRole::ManagementViewer]);
        $user->assignRole('analysis_team');
        $user->update(['name' => 'Analyst profile changed']);
        $this->assertTrue($user->fresh()->hasRole('analysis_team'));
        $user->update(['role' => UserRole::MdbTeamUser]);
        $this->assertTrue($user->fresh()->hasRole('analysis_team'));
        $this->assertTrue($user->fresh()->hasRole('mdb_team_user'));
        $this->assertFalse($user->fresh()->hasRole('management_viewer'));
    }

    public function test_failed_source_retry_preserves_upload_provenance_and_advances_revision(): void
    {
        $source = $this->source();
        $source->update(['metadata' => $source->metadata + ['drive_file_id' => 'authorized-file-123', 'drive_version' => '7']]);
        $job = new ProcessSourceFile($source->id);
        $job->failed(new \RuntimeException('Unreadable PDF'));
        $this->assertSame('authorized-file-123', $source->fresh()->metadata['drive_file_id']);
        $this->assertSame('7', $source->fresh()->metadata['drive_version']);
        $this->assertSame('failed', $source->fresh()->status);
        $this->assertSame(3, $this->batch->fresh()->revision);
        $this->post(route('mdb-workflow.sources.retry', [$this->batch, $source]), ['revision' => 3])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(4, $this->batch->fresh()->revision);
        $this->assertSame('queued', $source->fresh()->status);
        $job->handle(app(GpxParser::class), app(SnapshotService::class));
        $this->assertDatabaseCount('mdb_workflow_waypoints', 2);
        $this->assertSame('7', $source->fresh()->metadata['drive_version']);
        $this->assertArrayNotHasKey('error', $source->fresh()->metadata);
    }

    private function approvedExport(): ExportJob
    {
        $template = Template::create(['code' => 'analysis-fixture', 'version' => '1', 'path' => 'unused', 'sha256' => str_repeat('a', 64), 'synergee_version' => '5']);
        $revision = app(SnapshotService::class)->capture($this->batch, $this->admin->id);
        $this->batch->update(['approved_revision_id' => $revision->id, 'status' => 'approved']);

        return ExportJob::create(['batch_id' => $this->batch->id, 'revision_id' => $revision->id, 'template_id' => $template->id,
            'idempotency_key' => hash('sha256', 'analysis-'.$this->batch->id), 'status' => 'generated', 'mapping_version' => '1', 'requested_by' => $this->admin->id]);
    }

    public function test_analysis_acceptance_requires_all_checks_and_return_revokes_current_output(): void
    {
        $export = $this->approvedExport();
        $url = route('mdb-workflow.analysis.store', $export);
        $this->post($url, ['status' => 'accepted', 'synergee_version' => '5'])->assertRedirect()->assertSessionHasErrors('status');
        foreach (['downloaded', 'opened', 'connectivity_checked', 'load_flow_checked', 'accepted'] as $step) {
            $this->post($url, ['status' => $step, 'synergee_version' => '5', 'comments' => 'Engineering fixture check recorded'])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('mdb_workflow_model_validations', ['status' => 'accepted', 'export_job_id' => $export->id]);
        $this->post($url, ['status' => 'returned', 'synergee_version' => '5', 'comments' => 'Source connection requires correction'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->batch->fresh()->approved_revision_id);
        $this->assertSame('returned', $this->batch->fresh()->status);
        $this->assertNotNull($export->fresh()->superseded_at);
        $this->post($url, ['status' => 'accepted', 'synergee_version' => '5'])->assertStatus(409);
    }

    public function test_section_and_pv_corrections_preserve_raw_values_and_page_associations(): void
    {
        $transformer = $this->batch->transformers()->create(['code' => 'CORRECTION', 'header' => ['pages' => [['source_pdf_id' => 1, 'page' => 1, 'role' => 'header', 'confirmed' => true]]]]);
        $section = $transformer->sections()->create(['start_reference' => '0001', 'end_reference' => 'SSS']);
        $consumer = $section->consumers()->create(['category' => 'rs', 'count' => 1, 'original_value' => 'I']);
        $pv = $transformer->pvRecords()->create(['section_id' => $section->id, 'reference' => 'PV', 'installed_capacity_kw' => 1, 'original_entry' => ['installed_capacity' => 'handwritten I']]);
        $this->put(route('mdb-workflow.pv.update', [$this->batch, $transformer, $pv]), ['revision' => 1, 'reference' => '', 'meter_number' => '001-AB/09', 'installed_capacity_kw' => 2,
            'original_entry' => ['installed_capacity' => 'handwritten I', 'manually_verified' => '1']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertEquals(2, $pv->fresh()->installed_capacity_kw);
        $this->assertSame('001-AB/09', $pv->fresh()->meter_number);
        $this->assertSame('handwritten I', $pv->fresh()->original_entry['installed_capacity']);
        $this->put(route('mdb-workflow.transformers.update', [$this->batch, $transformer]), ['revision' => 2, 'code' => 'CORRECTION', 'header' => ['make' => 'Reviewed']])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $transformer->fresh()->header['pages'][0]['page']);
        $this->delete(route('mdb-workflow.sections.destroy', [$this->batch, $transformer, $section]), ['revision' => 3, 'reason' => 'Duplicate transcription row'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('mdb_workflow_sections', ['id' => $section->id]);
        $this->assertNull($pv->fresh()->section_id);
        $oldAudit = AuditLog::where('action', 'mdb.data_edited')->latest('id')->first();
        $this->assertSame('I', $oldAudit->old_values['transformers'][0]['sections'][0]['consumers'][0]['original_value']);
    }

    public function test_impossible_calendar_timestamps_are_rejected_without_normalization(): void
    {
        $xml = str_replace('2025-08-23', '2025-02-31', $this->gpx());
        $this->expectException(ValidationException::class);
        app(GpxParser::class)->parse($xml);
    }
}
