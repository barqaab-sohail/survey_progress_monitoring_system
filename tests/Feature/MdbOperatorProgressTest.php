<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Mdb\EntryRow;
use App\Models\Mdb\MissingTransformer;
use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\SurveyBatch;
use App\Models\User;
use App\Services\Mdb\OperatorDailyProgress;
use Carbon\CarbonImmutable;
use Database\Seeders\MdbWorkflowPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MdbOperatorProgressTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $operator;

    private User $idle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(MdbWorkflowPermissionSeeder::class);
        $this->manager = User::factory()->create(['role' => 'management_viewer']);
        $this->operator = User::factory()->create(['name' => 'Entry Operator One', 'role' => 'survey_data_entry_operator']);
        $this->idle = User::factory()->create(['name' => 'Entry Operator Two', 'role' => 'survey_data_entry_operator']);
        $this->actingAs($this->manager);
    }

    private function event(string $action, string $model, int $recordId, string $utc, ?User $actor = null): void
    {
        $event = new AuditLog(['user_id' => ($actor ?? $this->operator)->id, 'action' => $action, 'auditable_type' => (new $model)->getMorphClass(),
            'auditable_id' => $recordId, 'new_values' => ['batch_id' => 1]]);
        $storedTime = CarbonImmutable::parse($utc, 'UTC')->timezone(config('app.timezone'));
        $event->forceFill(['created_at' => $storedTime, 'updated_at' => $storedTime])->save();
    }

    public function test_entry_and_verification_are_counted_on_their_own_dates(): void
    {
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 11, '2026-11-29 06:00:00');
        $this->event('mdb.transformer_approved', NetworkTransformer::class, 11, '2026-11-30 06:00:00');
        $this->event('mdb.transformer_approved', NetworkTransformer::class, 11, '2026-11-30 07:00:00');
        $this->operator->update(['role' => 'survey_data_verifier']);

        $response = $this->get(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-29', 'date_to' => '2026-11-30', 'operator_id' => $this->operator->id]));
        $response->assertOk();
        $days = $response->viewData('feederDays')->keyBy('date');
        $this->assertSame(1, $days['2026-11-29']['entered']);
        $this->assertSame(0, $days['2026-11-29']['verified']);
        $this->assertSame(0, $days['2026-11-30']['entered']);
        $this->assertSame(1, $days['2026-11-30']['verified']);
        $person = $response->viewData('people')->first();
        $this->assertSame(1, $person['completed']);
        $this->assertSame(1, $person['verified']);
        $this->actingAs($this->operator)->get(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-29', 'date_to' => '2026-11-30']))->assertOk();
    }

    public function test_daily_totals_use_only_first_transformer_completions_and_pakistan_dates(): void
    {
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 11, '2026-11-29 19:00:00'); // Midnight Karachi.
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 11, '2026-11-30 03:00:00');
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 11, '2026-11-30 04:00:00');
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 12, '2026-11-29 18:59:59'); // Previous local day.
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 12, '2026-11-30 02:00:00'); // Recheck does not count again.
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 13, '2026-11-30 19:00:00'); // Next local day.
        $this->event('mdb.entry_row_saved', EntryRow::class, 101, '2026-11-30 02:00:00');
        $this->event('mdb.entry_row_saved', EntryRow::class, 101, '2026-11-30 02:30:00');
        $this->event('mdb.entry_row_saved', EntryRow::class, 102, '2026-11-30 03:00:00');
        $this->event('mdb.operator_header_saved', NetworkTransformer::class, 11, '2026-11-30 03:30:00');
        $this->event('mdb.missing_transformer_recorded', MissingTransformer::class, 1, '2026-11-30 04:00:00');
        $this->event('mdb.survey_submit', SurveyBatch::class, 1, '2026-11-30 04:30:00');
        $this->event('mdb.verifier_row_corrected', EntryRow::class, 101, '2026-11-30 05:00:00');
        $response = $this->get(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-30']));
        $response->assertOk()->assertSee('Operator daily progress')->assertSee('Entry Operator Two')->assertSee('No transformers completed')
            ->assertDontSee('S/E rows saved')->assertDontSee('Missing transformers')->assertDontSee('headers saved')->assertDontSee('batches submitted');
        $totals = $response->viewData('totals');
        $this->assertSame(['completed' => 1, 'with_completions' => 1, 'operators' => 2, 'verified' => 0], $totals);
        $person = $response->viewData('people')->first();
        $this->assertSame(1, $person['days']['2026-11-30']['completed']);
        $this->assertSame('2026-11-30 00:00', $person['last_completed_at']->timezone('Asia/Karachi')->format('Y-m-d H:i'));
    }

    public function test_verification_is_credited_to_the_verifier_and_filtered_by_actor(): void
    {
        $verifier = User::factory()->create(['role' => 'survey_data_verifier']);
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 11, '2026-11-30 03:00:00');
        $this->event('mdb.transformer_approved', NetworkTransformer::class, 11, '2026-11-30 04:00:00', $verifier);
        $response = $this->get(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-30']));
        $response->assertOk();
        $this->assertSame(1, $response->viewData('people')->firstWhere('operator.id', $this->operator->id)['completed']);
        $this->assertSame(1, $response->viewData('people')->firstWhere('operator.id', $verifier->id)['verified']);
        $selected = $this->get(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-30', 'operator_id' => $this->operator->id]));
        $this->assertSame(0, $selected->viewData('feederDays')->sum('verified'));
    }

    public function test_date_range_sums_daily_counts_and_operator_filter_scopes_results(): void
    {
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 101, '2026-11-29 03:00:00');
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 102, '2026-11-30 03:00:00');
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 11, '2026-11-30 03:00:00', $this->idle);
        $response = $this->get(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-29', 'date_to' => '2026-11-30', 'operator_id' => $this->operator->id]));
        $response->assertOk();
        $this->assertSame(2, $response->viewData('totals')['completed']);
        $this->assertCount(1, $response->viewData('people'));
        $this->assertCount(2, $response->viewData('people')->first()['days']);
        $this->get(route('mdb-workflow.operator-progress', ['operator_id' => 99999]))->assertNotFound();
    }

    public function test_management_access_and_operator_self_only_access(): void
    {
        foreach (['super_admin', 'project_manager', 'management_viewer'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get(route('mdb-workflow.operator-progress'))->assertOk()->assertSee('Operator Daily Progress');
        }
        $this->actingAs($this->operator)->get(route('mdb-workflow.operator-progress', ['operator_id' => $this->idle->id]))
            ->assertOk()->assertDontSee('Entry Operator Two')->assertViewHas('selected', $this->operator->id);
        $this->actingAs(User::factory()->create(['role' => 'surveyor']))->get(route('mdb-workflow.operator-progress'))->assertForbidden();
    }

    public function test_date_validation_and_default_yesterday_use_pakistan_time(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-29 20:30:00', 'UTC'));
        try {
            $this->get(route('mdb-workflow.operator-progress'))->assertOk()->assertViewHas('from', fn ($date) => $date->toDateString() === '2026-11-29')
                ->assertViewHas('to', fn ($date) => $date->toDateString() === '2026-11-29');
            $this->get(route('mdb-workflow.operator-progress', ['date_to' => '2026-11-29']))->assertOk()->assertViewHas('from', fn ($date) => $date->toDateString() === '2026-11-29');
            $this->getJson(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-30', 'date_to' => '2026-11-29']))->assertUnprocessable();
            $this->getJson(route('mdb-workflow.operator-progress', ['date_from' => '2026-10-01', 'date_to' => '2026-11-30']))->assertUnprocessable();
            $this->getJson(route('mdb-workflow.operator-progress', ['date_from' => 'wrong']))->assertUnprocessable();
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_progress_events_are_protected_from_automatic_audit_retention(): void
    {
        foreach (OperatorDailyProgress::ACTIONS as $action) {
            $this->assertContains($action, config('audit.protected_actions'));
        }
    }

    public function test_rechecks_do_not_count_as_transformer_progress(): void
    {
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 11, '2026-11-29 03:00:00');
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 11, '2026-11-30 03:00:00', $this->idle);
        $response = $this->get(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-30']));
        $response->assertOk();
        $this->assertSame(0, $response->viewData('totals')['completed']);
        $this->assertSame(0, $response->viewData('totals')['with_completions']);
        $this->assertNull($response->viewData('people')->firstWhere('operator.id', $this->idle->id)['last_completed_at']);
    }

    public function test_overall_includes_history_older_than_31_days_and_retains_operator_filter(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 12:00:00', 'Asia/Karachi'));
        try {
            $this->event('mdb.operator_review_saved', NetworkTransformer::class, 201, '2026-09-01 03:00:00');
            $this->event('mdb.operator_review_saved', NetworkTransformer::class, 202, '2026-11-30 03:00:00');
            $this->event('mdb.operator_review_saved', NetworkTransformer::class, 203, '2026-10-01 03:00:00', $this->idle);
            $response = $this->get(route('mdb-workflow.operator-progress', ['period' => 'overall']));
            $response->assertOk()->assertViewHas('overall', true)->assertViewHas('from', fn ($date) => $date->toDateString() === '2026-09-01');
            $this->assertSame(3, $response->viewData('totals')['completed']);
            $selected = $this->get(route('mdb-workflow.operator-progress', ['period' => 'overall', 'operator_id' => $this->idle->id]));
            $selected->assertOk()->assertViewHas('from', fn ($date) => $date->toDateString() === '2026-10-01');
            $this->assertSame(1, $selected->viewData('totals')['completed']);
            $this->assertCount(1, $selected->viewData('people'));
            $selected->assertSee('name="period" value="overall"', false);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_two_and_three_week_shortcuts_preserve_selected_operator(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-30 12:00:00', 'Asia/Karachi'));
        try {
            $response = $this->get(route('mdb-workflow.operator-progress', ['operator_id' => $this->operator->id]));
            $response->assertOk()->assertSee('Two weeks')->assertSee('Three weeks')->assertSee('Overall');
            foreach (['2026-11-17', '2026-11-10'] as $from) {
                $url = route('mdb-workflow.operator-progress', ['date_from' => $from, 'date_to' => '2026-11-30', 'operator_id' => $this->operator->id]);
                $response->assertSee(e($url), false);
                $this->get($url)->assertOk()->assertViewHas('selected', $this->operator->id);
            }
            $response->assertSee(e(route('mdb-workflow.operator-progress', ['period' => 'overall', 'operator_id' => $this->operator->id])), false);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_historical_activity_is_retained_for_users_with_other_current_roles(): void
    {
        $admin = User::factory()->create(['name' => 'Other Admin', 'role' => 'super_admin']);
        $verifier = User::factory()->create(['name' => 'Other Verifier', 'role' => 'survey_data_verifier']);
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 501, '2026-11-30 03:00:00', $admin);
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 502, '2026-11-30 03:00:00', $verifier);
        $this->event('mdb.operator_review_saved', NetworkTransformer::class, 503, '2026-11-30 03:00:00');
        $response = $this->get(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-30']));
        $response->assertOk()->assertSee('Other Admin')->assertSee('Other Verifier');
        $this->assertSame(3, $response->viewData('totals')['completed']);
        $this->get(route('mdb-workflow.operator-progress', ['operator_id' => $admin->id]))->assertOk();
    }

    public function test_pakistan_day_boundaries_also_work_with_utc_database_timestamps(): void
    {
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');
        try {
            $this->event('mdb.operator_review_saved', NetworkTransformer::class, 51, '2026-11-29 19:00:00');
            $this->event('mdb.operator_review_saved', NetworkTransformer::class, 52, '2026-11-30 19:00:00');
            $response = $this->get(route('mdb-workflow.operator-progress', ['date_from' => '2026-11-30']));
            $response->assertOk();
            $this->assertSame(1, $response->viewData('totals')['completed']);
            $this->assertSame(1, $response->viewData('people')->first()['days']['2026-11-30']['completed']);
        } finally {
            date_default_timezone_set('Asia/Karachi');
        }
    }
}
