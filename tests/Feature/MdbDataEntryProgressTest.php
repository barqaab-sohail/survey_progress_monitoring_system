<?php

namespace Tests\Feature;

use App\Models\{Circle, Division, Feeder, GridStation, Project, SubDivision, SurveyTeam, Transformer, User};
use App\Models\Mdb\{NetworkTransformer, SurveyBatch};
use App\Services\Mdb\DataEntryProgress;
use App\Services\Mdb\SnapshotService;
use App\Services\Mdb\TransformerApproval;
use Database\Seeders\MdbWorkflowPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MdbDataEntryProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Feeder $feeder;
    private SurveyTeam $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $project = Project::create(['code' => 'P', 'name' => 'Project', 'timezone' => 'Asia/Karachi', 'status' => 'active']);
        $circle = Circle::create(['project_id' => $project->id, 'code' => 'C', 'name' => 'Circle']);
        $division = Division::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'code' => 'D', 'name' => 'Division']);
        $sub = SubDivision::create(['project_id' => $project->id, 'division_id' => $division->id, 'code' => 'S', 'name' => 'Sub']);
        $grid = GridStation::create(['project_id' => $project->id, 'sub_division_id' => $sub->id, 'code' => 'G', 'name' => 'Grid']);
        $this->feeder = Feeder::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'division_id' => $division->id,
            'sub_division_id' => $sub->id, 'grid_station_id' => $grid->id, 'feeder_code' => 'F1', 'feeder_name' => 'First feeder',
            'total_transformers' => 999, 'status' => 'active']);
        $this->team = SurveyTeam::create(['project_id' => $project->id, 'code' => 'T', 'name' => 'Team', 'status' => 'active']);
    }

    private function imported(Feeder $feeder, string $code): Transformer
    {
        $import = $feeder->transformerKmzImports()->first() ?? $feeder->transformerKmzImports()->create([
            'file_name' => 'test.kmz', 'stored_path' => 'test.kmz', 'status' => 'completed', 'transformer_count' => 999]);
        return $feeder->transformers()->create(['transformer_code' => $code, 'kmz_import_id' => $import->id, 'latitude' => 34, 'longitude' => 73]);
    }

    private function entry(Transformer $registry, string $status = 'entry', bool $reviewed = false, bool $rows = true): NetworkTransformer
    {
        $batch = SurveyBatch::create(['project_id' => $this->feeder->project_id, 'feeder_id' => $registry->feeder_id,
            'survey_team_id' => $this->team->id, 'created_by' => $this->admin->id, 'survey_date' => today(),
            'staged_workflow' => true, 'survey_status' => $status, 'status' => $status]);
        $entry = $batch->transformers()->create(['code' => $registry->transformer_code,
            'header' => ['registered_transformer_id' => $registry->id, 'manually_verified' => $reviewed]]);
        if ($rows) $entry->entryRows()->create(['client_uuid' => Str::uuid(), 'save_uuid' => Str::uuid(),
            'save_hash' => str_repeat('a', 64), 'pair_number' => 1, 'designation' => 'E', 'manually_verified' => $reviewed,
            'conductors' => [], 'consumers' => []]);
        return $entry;
    }

    public function test_summary_counts_current_imported_transformers_once_and_separates_pending_work(): void
    {
        $reviewed = $this->imported($this->feeder, 'T1');
        $this->entry($reviewed, reviewed: true);
        $this->entry($reviewed, 'approved'); // Duplicate completed record counts once.
        $this->entry($this->imported($this->feeder, 'T2'), 'awaiting_verification');
        $this->entry($this->imported($this->feeder, 'T3'));
        $this->entry($this->imported($this->feeder, 'T4'), 'returned', true);
        $this->entry($this->imported($this->feeder, 'T5'), 'approved', rows: false);
        $this->imported($this->feeder, 'T6');
        $other = $this->feeder->replicate();
        $other->feeder_code = 'F2';
        $other->feeder_name = 'Second feeder';
        $other->save();
        $this->entry($this->imported($other, 'T1'), 'approved'); // Same code on another feeder.
        $nonImported = $this->feeder->transformers()->create(['transformer_code' => 'HT-ONLY', 'latitude' => 34, 'longitude' => 73]);
        $this->entry($nonImported, 'approved');

        $report = app(DataEntryProgress::class)->report($this->admin);
        $this->assertSame(['imported' => 7, 'completed' => 3, 'in_progress' => 3, 'not_started' => 1, 'pending' => 4,
            'feeders' => 2, 'feeders_completed' => 1, 'feeders_pending' => 1, 'feeders_empty' => 0], $report['totals']);
        $this->actingAs($this->admin)->get(route('mdb-workflow.data-entry-progress'))
            ->assertOk()->assertSee('Feeder-wise work summary')->assertSee('First feeder')->assertSee('Second feeder');
        $this->get(route('mdb-workflow.data-entry-progress', ['feeder_id' => $other->id]))
            ->assertOk()->assertViewHas('totals', fn ($totals) => $totals['imported'] === 1 && $totals['completed'] === 1);
        $this->get(route('mdb-workflow.data-entry-progress', ['feeder_id' => 99999]))->assertNotFound();
    }

    public function test_reopened_or_unchecked_entries_are_pending_and_legacy_codes_match_without_double_counting(): void
    {
        $registry = $this->imported($this->feeder, 'T-001');
        $legacy = $this->entry($registry, 'approved');
        $legacy->update(['code' => ' t-001 ', 'header' => []]);
        $service = app(DataEntryProgress::class);
        $this->assertSame(1, $service->report($this->admin)['totals']['completed']);
        $legacy->batch->update(['survey_status' => 'entry']);
        $this->assertSame(0, $service->report($this->admin)['totals']['completed']);
        $legacy->update(['header' => ['manually_verified' => true]]);
        $this->assertSame(0, $service->report($this->admin)['totals']['completed']); // Rows still unchecked.
        $legacy->entryRows()->update(['manually_verified' => true]);
        $this->assertSame(1, $service->report($this->admin)['totals']['completed']);
    }

    public function test_report_respects_permissions_and_assigned_batch_visibility(): void
    {
        $this->entry($this->imported($this->feeder, 'T1'), 'approved');
        $operator = User::factory()->create(['role' => 'survey_data_entry_operator']);
        $operator->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('MdbWorkflow:View', 'web'));
        $otherOperator = User::factory()->create(['role' => 'survey_data_entry_operator']);
        SurveyBatch::query()->update(['entry_assigned_to' => $otherOperator->id]);
        $this->actingAs($operator)->get(route('mdb-workflow.data-entry-progress'))
            ->assertOk()->assertDontSee('First feeder')->assertViewHas('totals', fn ($totals) => $totals['imported'] === 0);
        $this->get(route('mdb-workflow.data-entry-progress', ['feeder_id' => $this->feeder->id]))->assertNotFound();
        $this->get(route('mdb-workflow.data-entry-summary', ['feeder_id' => $this->feeder->id]))->assertNotFound();
        SurveyBatch::query()->update(['entry_assigned_to' => $operator->id]);
        $this->get(route('mdb-workflow.data-entry-progress'))->assertOk()->assertSee('First feeder');
        $this->get(route('mdb-workflow.data-entry-summary'))->assertOk()->assertSee('First feeder');
        $surveyor = User::factory()->create(['role' => 'surveyor']);
        $this->actingAs($surveyor)->get(route('mdb-workflow.data-entry-progress'))->assertForbidden();
        $this->get(route('mdb-workflow.data-entry-summary'))->assertForbidden();
    }

    public function test_management_summary_counts_latest_survey_consumers_and_current_approvals_by_feeder(): void
    {
        $this->seed(MdbWorkflowPermissionSeeder::class);
        $manager = User::factory()->create(['role' => 'management_viewer']);
        $registry = $this->imported($this->feeder, 'T1');
        $approved = $this->entry($registry, 'approved');
        $approved->sections()->create()->consumers()->createMany([
            ['category' => 'rs', 'count' => 12],
            ['category' => 'sc', 'count' => null],
            ['category' => 'pv', 'count' => 3],
        ]);
        $snapshots = app(SnapshotService::class);
        $approved->batch->update(['approved_revision_id' => $snapshots->capture($approved->batch, $this->admin->id)->id]);

        $older = $this->entry($registry, 'entry');
        $older->batch->update(['survey_date' => today()->subDay()]);
        $older->update(['code' => ' t1 ', 'header' => []]);
        $older->sections()->create()->consumers()->create(['category' => 'rs', 'count' => 99]);
        $this->entry($registry, rows: false);

        $htAdded = $this->feeder->transformers()->create(['transformer_code' => 'T2', 'latitude' => 34, 'longitude' => 73]);
        $partial = $this->entry($htAdded, 'awaiting_verification');
        $partial->sections()->create()->consumers()->create(['category' => 'rs', 'count' => 5]);
        $waiting = $partial->batch->transformers()->create(['code' => 'LEGACY-PENDING']);
        $waiting->sections()->create()->consumers()->create(['category' => 'rs', 'count' => 7]);
        $approval = app(TransformerApproval::class);
        $approval->record($partial->batch, $partial->id, $this->admin->id, null);
        $revision = $snapshots->capture($partial->batch, $this->admin->id, $partial->id);
        $approval->bindRevision($partial->batch, $partial->id, $revision);
        $partial->batch->increment('revision');
        $this->entry($this->imported($this->feeder, 'T4'), 'returned', true)
            ->sections()->create()->consumers()->create(['category' => 'rs', 'count' => 4]);

        $other = $this->feeder->replicate()->fill(['feeder_code' => 'F2', 'feeder_name' => 'Other feeder']);
        $other->save();
        $otherRegistry = $other->transformers()->create(['transformer_code' => 'T1', 'latitude' => 34, 'longitude' => 73]);
        $legacy = $this->entry($otherRegistry, 'approved', rows: false);
        $legacy->batch->update(['staged_workflow' => false]);
        $legacy->sections()->create()->consumers()->create(['category' => 'rs', 'count' => 3]);
        $legacy->batch->update(['approved_revision_id' => $snapshots->capture($legacy->batch, $this->admin->id)->id]);

        $response = $this->actingAs($manager)->get(route('mdb-workflow.data-entry-summary'))
            ->assertOk()->assertSee('Feeder Data Entry Summary')->assertSee('Awaiting verification')
            ->assertSee('Consumers on approved transformers')->assertSee('Print / Save PDF');
        $this->assertSame(['entered' => 5, 'completed' => 4, 'approved' => 3, 'awaiting_verification' => 1,
            'consumers' => 31, 'approved_consumers' => 20], $response->viewData('totals'));
        $filtered = $this->get(route('mdb-workflow.data-entry-summary', ['feeder_id' => $this->feeder->id]))
            ->assertOk();
        $this->assertSame(['entered' => 4, 'completed' => 3, 'approved' => 2, 'awaiting_verification' => 1,
            'consumers' => 28, 'approved_consumers' => 17], $filtered->viewData('totals'));
        $this->get(route('mdb-workflow.data-entry-summary', ['feeder_id' => 99999]))->assertNotFound();

        $partial->update(['capacity_kva' => 25]);
        $this->get(route('mdb-workflow.data-entry-summary', ['feeder_id' => $this->feeder->id]))
            ->assertOk()->assertViewHas('totals', fn ($totals) => $totals['approved'] === 1
                && $totals['awaiting_verification'] === 2 && $totals['approved_consumers'] === 12);
    }

    public function test_super_admin_balance_counts_verified_ht_additions_once_and_includes_unstarted_work(): void
    {
        $this->seed(MdbWorkflowPermissionSeeder::class);
        $approved = $this->entry($this->imported($this->feeder, 'T1'), 'approved');
        $snapshot = app(SnapshotService::class)->capture($approved->batch, $this->admin->id);
        $approved->batch->update(['approved_revision_id' => $snapshot->id]);
        $this->imported($this->feeder, 'T2');
        $added = $this->feeder->transformers()->create(['transformer_code' => 'HT3', 'latitude' => 34, 'longitude' => 73]);
        $this->entry($added, 'awaiting_verification');
        foreach ($this->feeder->transformers as $transformer) {
            \App\Models\HtNetworkUpdate::create([
                'client_uuid' => Str::uuid(), 'feeder_id' => $this->feeder->id, 'survey_team_id' => $this->team->id,
                'collected_by' => $this->admin->id, 'transformer_id' => $transformer->id,
                'transformer_code' => $transformer->transformer_code, 'transformer_key' => $transformer->transformer_code,
                'status' => 'verified', 'payload' => [], 'payload_hash' => str_repeat('a', 64),
            ]);
        }

        $url = route('mdb-workflow.transformer-balance');
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('T2')->assertSee('HT3')
            ->assertSee('Verified transformers (1)')->assertSee('Batch no.')
            ->assertViewHas('rows', fn ($rows) => $rows->first()['verifiedTransformers'][0]->balance_batch_id === $approved->batch_id
                && $rows->first()['pending'][0]->balance_batch_id === null)
            ->assertViewHas('totals', fn ($totals) => $totals === [
                'kmz' => 2, 'ht' => 1, 'total' => 3, 'entered' => 2, 'completed' => 2, 'entry_pending' => 1,
                'verification_pending' => 1, 'verified' => 1, 'balance' => 2,
            ]);
        $this->actingAs(User::factory()->create(['role' => 'project_manager']))->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'management_viewer']))->get($url)
            ->assertRedirect(route('mdb-workflow.operator-progress'));
    }

    public function test_balance_uses_latest_import_and_lists_pending_identification_by_stage(): void
    {
        $old = $this->imported($this->feeder, 'OLD');
        $latest = $this->feeder->transformerKmzImports()->create([
            'file_name' => 'latest.kmz', 'stored_path' => 'latest.kmz', 'status' => 'completed', 'transformer_count' => 2,
        ]);
        $missing = $this->feeder->transformers()->create([
            'kmz_import_id' => $latest->id, 'transformer_code' => 'MISSING', 'pole_number' => 'POLE-42',
            'gps_waypoint_number' => 'WP-12', 'capacity_kva' => 25, 'latitude' => 34, 'longitude' => 73,
        ]);
        $review = $this->feeder->transformers()->create([
            'kmz_import_id' => $latest->id, 'transformer_code' => 'REVIEW', 'latitude' => 34, 'longitude' => 73,
        ]);
        $reviewEntry = $this->entry($review, 'awaiting_verification');
        $emptyEntry = $this->entry($missing, rows: false);
        $response = $this->actingAs($this->admin)->get(route('mdb-workflow.transformer-balance'))
            ->assertOk()->assertSee('Data entry pending')->assertSee('Verification pending')
            ->assertSee('MISSING')->assertSee('REVIEW')->assertSee('POLE-42')->assertSee('WP-12')->assertDontSee('OLD');
        $row = $response->viewData('rows')->first();
        $this->assertSame(2, $row['total']);
        $this->assertSame(1, $row['completed']);
        $this->assertSame([$missing->id], collect($row['pending'])->pluck('id')->all());
        $this->assertSame([$review->id], collect($row['review'])->pluck('id')->all());
        $this->assertSame($emptyEntry->batch_id, $row['pending'][0]->balance_batch_id);
        $this->assertSame($reviewEntry->batch_id, $row['review'][0]->balance_batch_id);
    }

    public function test_balance_excel_exports_all_stages_on_one_sheet_for_selected_feeder(): void
    {
        $pending = $this->imported($this->feeder, '=PENDING');
        $pending->update(['pole_number' => '00042']);
        $review = $this->entry($this->imported($this->feeder, 'REVIEW'), 'awaiting_verification');
        $verified = $this->entry($this->imported($this->feeder, 'VERIFIED'), 'approved');
        $snapshot = app(SnapshotService::class)->capture($verified->batch, $this->admin->id);
        $verified->batch->update(['approved_revision_id' => $snapshot->id]);
        $other = $this->feeder->replicate()->fill(['feeder_code' => 'F2']);
        $other->save();
        $this->imported($other, 'OTHER');
        $url = route('mdb-workflow.transformer-balance.export', ['feeder_id' => $this->feeder->id]);
        $this->actingAs($this->admin)->get(route('mdb-workflow.transformer-balance', ['feeder_id' => $this->feeder->id]))
            ->assertSee('Export to Excel')->assertSee($url);
        $response = $this->get($url)->assertOk()->assertDownload('transformer-balance.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'balance-');
        $book = null;
        try {
            file_put_contents($path, $response->streamedContent());
            $book = (new \PhpOffice\PhpSpreadsheet\Reader\Xlsx)->load($path);
            $this->assertSame(1, $book->getSheetCount());
            $sheet = $book->getActiveSheet();
            $this->assertSame(4, $sheet->getHighestDataRow());
            $this->assertSame('Data entry pending', $sheet->getCell('D2')->getValue());
            $this->assertSame('=PENDING', $sheet->getCell('E2')->getValue());
            $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('E2')->getDataType());
            $this->assertSame('00042', $sheet->getCell('I2')->getValue());
            $this->assertSame('Verification pending', $sheet->getCell('D3')->getValue());
            $this->assertSame((string) $review->batch_id, $sheet->getCell('F3')->getValue());
            $this->assertSame('Verified', $sheet->getCell('D4')->getValue());
            $this->assertSame((string) $verified->batch_id, $sheet->getCell('F4')->getValue());
        } finally {
            $book?->disconnectWorksheets();
            unlink($path);
        }
        $this->get(route('mdb-workflow.transformer-balance.export', ['feeder_id' => 99999]))->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'project_manager']))->get($url)->assertForbidden();
    }

    public function test_open_corrections_and_unstarted_feeders_remain_pending(): void
    {
        $entry = $this->entry($this->imported($this->feeder, 'T1'), reviewed: true);
        $note = $entry->batch->entryCorrections()->create(['transformer_id' => $entry->id, 'transformer_reference' => 'T1',
            'pdf_name' => 'test.pdf', 'source_page' => 1, 'comment' => 'Check the PDF row', 'client_uuid' => Str::uuid(),
            'reporter_name' => 'Reviewer', 'status' => 'open']);
        $service = app(DataEntryProgress::class);
        $this->assertSame(0, $service->report($this->admin)['totals']['completed']);
        $note->update(['status' => 'resolved']);
        $this->assertSame(1, $service->report($this->admin)['totals']['completed']);
        $this->entry($entry->batch->feeder->transformers()->first()); // Current unchecked duplicate prevents overstatement.
        $this->assertSame(0, $service->report($this->admin)['totals']['completed']);
        $empty = $this->feeder->replicate();
        $empty->feeder_code = 'F2';
        $empty->save();
        $this->imported($empty, 'T2');
        $report = $service->report($this->admin);
        $this->assertSame(2, $report['totals']['feeders_pending']);
        $this->assertSame(1, $report['totals']['not_started']);
    }
}
