<?php

namespace Tests\Feature;

use App\Models\Circle;
use App\Models\Division;
use App\Models\Feeder;
use App\Models\GridStation;
use App\Models\Mdb\EntryRow;
use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\SurveyBatch;
use App\Models\Project;
use App\Models\SubDivision;
use App\Models\SurveyTeam;
use App\Models\User;
use App\Services\Mdb\EntryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PvConsumerPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Feeder $feeder;

    private Feeder $other;

    private SurveyTeam $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $project = Project::create(['code' => 'FIELD', 'name' => 'Field', 'timezone' => 'Asia/Karachi', 'status' => 'active']);
        $circle = Circle::create(['project_id' => $project->id, 'code' => 'C', 'name' => 'Circle']);
        $division = Division::create(['project_id' => $project->id, 'circle_id' => $circle->id, 'code' => 'D', 'name' => 'Division']);
        $subdivision = SubDivision::create(['project_id' => $project->id, 'division_id' => $division->id, 'code' => 'SD', 'name' => 'Subdivision']);
        $grid = GridStation::create(['project_id' => $project->id, 'sub_division_id' => $subdivision->id, 'code' => 'G', 'name' => 'Grid']);
        $attributes = ['project_id' => $project->id, 'circle_id' => $circle->id, 'division_id' => $division->id,
            'sub_division_id' => $subdivision->id, 'grid_station_id' => $grid->id, 'feeder_name' => 'Selected feeder', 'total_transformers' => 0, 'status' => 'active'];
        $this->feeder = Feeder::create($attributes + ['feeder_code' => '0012']);
        $this->other = Feeder::create(array_replace($attributes, ['feeder_code' => '9999', 'feeder_name' => 'Other feeder']));
        $this->team = SurveyTeam::create(['project_id' => $project->id, 'code' => 'ST', 'name' => 'Team', 'status' => 'active']);
    }

    private function transformer(string $code, string $status = 'awaiting_verification', bool $completed = true, bool $staged = true): NetworkTransformer
    {
        $batch = SurveyBatch::create(['project_id' => $this->feeder->project_id, 'feeder_id' => $this->feeder->id,
            'survey_team_id' => $this->team->id, 'survey_date' => today(), 'created_by' => $this->admin->id,
            'status' => $status, 'survey_status' => $status, 'staged_workflow' => $staged,
            'entry_completed_at' => $completed ? now() : null]);

        return NetworkTransformer::create(['batch_id' => $batch->id, 'code' => $code]);
    }

    public function test_selector_excludes_drafts_returned_and_incomplete_surveys(): void
    {
        $eligible = $this->transformer('SUBMITTED-PV');
        $this->transformer('VERIFIED-PV', 'approved');
        $draft = $this->transformer('DRAFT-PV', 'entry', false);
        $this->transformer('RETURNED-PV', 'returned');
        $this->transformer('INCOMPLETE-PV', 'awaiting_verification', false);
        $this->transformer('LEGACY-PV', 'submitted', false, false);
        $this->actingAs($this->admin)->get(route('pv-consumers.index'))->assertOk()
            ->assertSee('SUBMITTED-PV')->assertSee('VERIFIED-PV')->assertSee('LEGACY-PV')
            ->assertDontSee('DRAFT-PV')->assertDontSee('RETURNED-PV')->assertDontSee('INCOMPLETE-PV');
        $this->get(route('pv-consumers.index', ['transformer_id' => $draft->id]))->assertNotFound();
        $this->get(route('pv-consumers.index', ['transformer_id' => $eligible->id]))->assertOk()
            ->assertSee('No individual PV consumer details');
    }

    public function test_selected_transformer_lists_pv_details_once_and_preserves_zero_and_leading_zeroes(): void
    {
        $selected = $this->transformer('TR-PV');
        $other = $this->transformer('OTHER-PV');
        $row = EntryRow::create(['transformer_id' => $selected->id, 'client_uuid' => Str::uuid(), 'save_uuid' => Str::uuid(),
            'save_hash' => str_repeat('b', 64), 'pair_number' => 1, 'designation' => 'E', 'conductors' => [], 'consumers' => ['pv' => 1],
            'source_page' => 3, 'source_row' => 'ROW-7', 'waypoint_reference' => '001',
            'pv_details' => [['reference' => '00012345', 'meter_number' => '00098765', 'installed_capacity_kw' => 5.5,
                'service_load_kw' => 0, 'remarks' => '<script>alert(1)</script>']]]);
        app(EntryService::class)->synchronizePv($row);
        $selected->pvRecords()->create(['reference' => 'LEGACY-CONSUMER', 'installed_capacity_kw' => 2]);
        $other->pvRecords()->create(['reference' => 'OTHER-CONSUMER']);
        $this->actingAs($this->admin)->get(route('pv-consumers.index', ['transformer_id' => $selected->id]))
            ->assertOk()->assertSee('00012345')->assertSee('00098765')->assertSee('ROW-7')->assertSee('LEGACY-CONSUMER')
            ->assertDontSee('OTHER-CONSUMER')->assertDontSee('<script>alert(1)</script>', false)
            ->assertViewHas('records', fn ($records) => $records->count() === 2 && $records[0]['service_load_kw'] === 0);
    }

    public function test_access_is_limited_to_visible_assigned_surveys(): void
    {
        $own = $this->transformer('ASSIGNED-PV');
        $other = $this->transformer('HIDDEN-PV');
        $verifier = User::factory()->create(['role' => 'survey_data_verifier']);
        $verifier->givePermissionTo(Permission::findOrCreate('MdbWorkflow:View', 'web'));
        $own->batch->update(['verification_assigned_to' => $verifier->id]);
        $other->batch->update(['verification_assigned_to' => $this->admin->id]);
        $this->actingAs($verifier)->get(route('pv-consumers.index'))->assertOk()->assertSee('ASSIGNED-PV')->assertDontSee('HIDDEN-PV');
        $this->get(route('pv-consumers.index', ['transformer_id' => $other->id]))->assertNotFound();
        $unauthorized = User::factory()->create(['role' => 'surveyor']);
        $this->actingAs($unauthorized)->get(route('pv-consumers.index'))->assertForbidden();
    }
}
