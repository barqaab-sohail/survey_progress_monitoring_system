<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\MdbWorkflowPermissionSeeder;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManagementViewerAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_management_login_ignores_other_intended_pages(): void
    {
        $user = User::factory()->create(['role' => 'management_viewer', 'password' => 'KnownPassword123!']);

        $this->withSession(['url.intended' => route('reports.index')])
            ->post(route('login.store'), ['email' => $user->email, 'password' => 'KnownPassword123!'])
            ->assertRedirect(route('mdb-workflow.operator-progress'))
            ->assertSessionMissing('url.intended');
        $this->assertAuthenticatedAs($user);
    }

    public function test_management_only_sees_operator_progress_navigation(): void
    {
        $this->seed(MdbWorkflowPermissionSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'management_viewer']))
            ->get(route('mdb-workflow.operator-progress'))
            ->assertOk()->assertSee('Operator daily progress')->assertSee('Sign out')
            ->assertDontSee('My Profile')->assertDontSee('Overview Dashboard')
            ->assertDontSee('MDB Creation &amp; Validation', false)
            ->assertDontSee('Progress Reports')->assertDontSee('View batch');
    }

    public function test_management_cannot_open_other_pages_or_submit_changes(): void
    {
        $user = User::factory()->create(['role' => 'management_viewer']);
        $this->actingAs($user);

        foreach (['dashboard', 'profile.edit', 'reports.index', 'mdb-workflow.index', 'pv-consumers.index', 'field-surveys.index'] as $route) {
            $this->get(route($route))->assertRedirect(route('mdb-workflow.operator-progress'));
        }

        $this->put(route('profile.update'), ['name' => 'Changed name'])->assertForbidden();
        $this->assertSame($user->name, $user->fresh()->name);
        $this->getJson(route('pv-consumers.index'))->assertForbidden();
        $this->assertFalse($user->canAccessPanel(Panel::make()->id('admin')));
        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
