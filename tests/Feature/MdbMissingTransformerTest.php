<?php

namespace Tests\Feature;

use App\Models\Circle;
use App\Models\Division;
use App\Models\Feeder;
use App\Models\GridStation;
use App\Models\Mdb\MissingTransformer;
use App\Models\Mdb\SurveyBatch;
use App\Models\Project;
use App\Models\SubDivision;
use App\Models\SurveyTeam;
use App\Models\User;
use Database\Seeders\MdbWorkflowPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MdbMissingTransformerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operator;

    private SurveyBatch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MdbWorkflowPermissionSeeder::class);
        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->operator = User::factory()->create(['role' => 'survey_data_entry_operator']);
        $project = Project::create(['code' => 'P', 'name' => 'Project', 'timezone' => 'Asia/Karachi', 'status' => 'active']);
        $circle = Circle::create(['project_id' => $project->id, 'code' => 'C', 'name' => 'Circle']);
        $division = Division::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'code' => 'D', 'name' => 'Division']);
        $sub = SubDivision::create(['project_id' => $project->id, 'division_id' => $division->id, 'code' => 'S', 'name' => 'Sub']);
        $grid = GridStation::create(['project_id' => $project->id, 'sub_division_id' => $sub->id, 'code' => 'G', 'name' => 'Grid']);
        $feeder = Feeder::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'division_id' => $division->id,
            'sub_division_id' => $sub->id, 'grid_station_id' => $grid->id, 'feeder_code' => '000407',
            'feeder_name' => 'Feeder', 'total_transformers' => 0, 'status' => 'active']);
        $team = SurveyTeam::create(['project_id' => $project->id, 'code' => 'T', 'name' => 'Team', 'status' => 'active']);
        $this->batch = SurveyBatch::create(['project_id' => $project->id, 'feeder_id' => $feeder->id, 'survey_team_id' => $team->id,
            'created_by' => $this->admin->id, 'survey_date' => today(), 'staged_workflow' => true, 'survey_status' => 'entry',
            'status' => 'draft', 'entry_assigned_to' => $this->operator->id]);
        $this->actingAs($this->operator);
    }

    private function payload(): array
    {
        return ['client_uuid' => (string) Str::uuid(), 'transformer_code' => '00001', 'pdf_name' => 'Survey & details.pdf',
            'gpx_name' => 'Waypoints.gpx', 'notes' => 'Header on page 7'];
    }

    public function test_operator_records_missing_transformer_with_trusted_identity_and_idempotent_retry(): void
    {
        $payload = $this->payload() + ['recorded_by' => $this->admin->id, 'recorder_name' => 'Forged', 'feeder_code' => 'Wrong', 'status' => 'completed'];
        $url = route('mdb-workflow.missing-transformers.store', $this->batch);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('record.feeder_code', '000407')
            ->assertJsonPath('record.recorder_name', $this->operator->name)->assertJsonPath('record.status', 'pending');
        $this->postJson($url, $payload)->assertOk();
        $this->assertDatabaseCount('mdb_workflow_missing_transformers', 1);
        $this->assertDatabaseHas('mdb_workflow_missing_transformers', ['transformer_code' => '00001', 'recorded_by' => $this->operator->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'mdb.missing_transformer_recorded', 'user_id' => $this->operator->id]);
        $this->assertDatabaseCount('mdb_workflow_transformers', 0);
        $this->postJson($url, array_replace($payload, ['transformer_code' => 'Changed']))->assertConflict();
        $this->get(route('mdb-workflow.show', $this->batch))->assertOk()->assertSee('Save missing transformer');
        $this->get(route('mdb-workflow.missing-transformers.index'))->assertOk()->assertSee('00001')->assertSee('Survey &amp; details.pdf', false);
    }

    public function test_fields_required_and_reports_respect_assignments_and_entry_locks(): void
    {
        $url = route('mdb-workflow.missing-transformers.store', $this->batch);
        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['client_uuid', 'transformer_code', 'pdf_name', 'gpx_name']);
        $this->postJson($url, $this->payload())->assertOk();
        $other = User::factory()->create(['role' => 'survey_data_entry_operator']);
        $this->actingAs($other)->postJson($url, $this->payload())->assertForbidden();
        $this->get(route('mdb-workflow.missing-transformers.index'))->assertOk()->assertDontSee('00001');
        $this->actingAs($this->operator);
        $this->batch->update(['survey_status' => 'awaiting_verification']);
        $this->postJson($url, $this->payload())->assertForbidden();
        $this->assertDatabaseCount('mdb_workflow_missing_transformers', 1);
    }

    public function test_admin_completes_report_and_register_filters_preserve_history(): void
    {
        $this->postJson(route('mdb-workflow.missing-transformers.store', $this->batch), $this->payload())->assertOk();
        $record = MissingTransformer::firstOrFail();
        $url = route('mdb-workflow.missing-transformers.complete', [$this->batch, $record]);
        $this->putJson($url, ['completion_notes' => 'Data entered in batch 5.'])->assertForbidden();
        $this->actingAs($this->admin);
        $this->putJson($url, [])->assertUnprocessable();
        $this->put($url, ['completion_notes' => 'Data entered in batch 5.'])->assertRedirect();
        $this->assertDatabaseHas('mdb_workflow_missing_transformers', ['id' => $record->id, 'status' => 'completed',
            'recorded_by' => $this->operator->id, 'completed_by' => $this->admin->id]);
        $this->get(route('mdb-workflow.missing-transformers.index'))->assertOk()->assertDontSee('00001');
        $this->get(route('mdb-workflow.missing-transformers.index', ['status' => 'completed', 'search' => '000407']))
            ->assertOk()->assertSee('00001')->assertSee('Data entered in batch 5.');
        $this->putJson($url, ['completion_notes' => 'Changed completion.'])->assertConflict();
        $other = $this->batch->replicate();
        $other->save();
        $this->putJson(route('mdb-workflow.missing-transformers.complete', [$other, $record]), ['completion_notes' => 'Wrong batch'])
            ->assertNotFound();
    }
}
