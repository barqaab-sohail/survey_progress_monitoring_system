<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Mdb\AccessPowerShell;
use App\Services\Mdb\SynergeeTransfer;
use App\Services\Mdb\WindowsExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\SynergeeSnapshot;
use Tests\TestCase;

class SynergeeConductorReviewTest extends TestCase
{
    use RefreshDatabase;

    private function package(): array
    {
        $snapshot = SynergeeSnapshot::make();
        $snapshot['configuration']['settings']['mapping']['networks']['T-SYNTHETIC']['transformer_fields']['TransformerType'] = '100 KVA';
        $snapshot['template']['metadata']['equipment_references']['transformers'] = ['100 KVA'];
        $snapshot['transformers'][0]['sections'][0]['conductors'] = ['R' => 'PVC7/0.052', 'N' => 'PVC7/0.052'];
        $snapshot['template']['metadata']['equipment_references']['conductors'] = ['DOG', 'WASP', 'ANT', 'PVC 7/0.052', 'PVC7/0.052'];

        return SynergeeSnapshot::package($snapshot);
    }

    public function test_upload_shows_review_and_download_cannot_bypass_confirmation_or_selections(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') $this->markTestSkipped('Windows-only local UI');
        config(['mdb_workflow.offline_enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        $package = $this->package();
        $json = json_encode($package, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $report = app(SynergeeTransfer::class)->inspect($package);
        $this->assertSame([], $report['issues']);
        $this->assertCount(1, $report['conductorReview']);
        $this->assertEqualsCanonicalizing(['DOG', 'WASP', 'ANT'], $report['conductorOptions']);
        $key = $report['conductorReview'][0]['key'];
        $this->post(route('mdb-workflow.offline-synergee.preview'), [
            'file' => UploadedFile::fake()->createWithContent('survey.json', $json),
        ])->assertOk()->assertSee('Review conductor replacements (1)')->assertSee('Fields: R/N')
            ->assertSee('name="conductor_inputs['.$key.']"', false)->assertSee('name="conductor_confirmed"', false);
        $this->mock(WindowsExporter::class)->shouldNotReceive('export');
        $this->post(route('mdb-workflow.offline-synergee.download'), ['package' => $json])
            ->assertUnprocessable()->assertSee('Confirm the conductor replacements')
            ->assertViewHas('package', $package);
        $this->post(route('mdb-workflow.offline-synergee.download'), [
            'package' => $json, 'conductor_confirmed' => '1',
        ])->assertUnprocessable()->assertSee('Choose an approved replacement');
        $inputs = [$key => 'WASP'];
        $this->post(route('mdb-workflow.offline-synergee.download'), [
            'package' => $json, 'conductor_inputs' => $inputs,
        ])->assertUnprocessable()->assertViewHas('conductorInputs', $inputs)->assertSee('Confirm the conductor replacements')
            ->assertSessionMissing('_old_input.package');
        $this->post(route('mdb-workflow.offline-synergee.download'), [
            'package' => $json, 'conductor_confirmed' => '1', 'conductor_inputs' => [$key => ''],
        ])->assertUnprocessable()->assertSee('Choose an approved replacement');
    }

    public function test_confirmed_correction_generates_native_mdb_and_preserves_original_checksummed_package(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || ! is_file(AccessPowerShell::defaultPath())) {
            $this->markTestSkipped('Native MDB readback requires Windows Access DAO/ACE');
        }
        Storage::fake('local');
        config(['mdb_workflow.export.powershell' => AccessPowerShell::defaultPath(), 'mdb_workflow.offline_enabled' => true]);
        $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));
        $package = $this->package();
        $json = json_encode($package, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $transfer = app(SynergeeTransfer::class);
        $read = $transfer->read($json);
        $report = $transfer->inspect($read);
        $key = $report['conductorReview'][0]['key'];
        // The real writer and ReadbackVerifier check corrected values in every table.
        $response = $this->post(route('mdb-workflow.offline-synergee.download'), [
            'package' => $json, 'conductor_inputs' => [$key => 'WASP'], 'conductor_confirmed' => '1',
        ]);
        $this->assertSame(200, $response->getStatusCode(), $response->getStatusCode() === 422 ? implode(' ', $response->viewData('meterErrors')) : 'MDB download failed.');
        $response->assertDownload();
        $this->assertSame($package, $transfer->read($json));
        $this->assertSame('PVC7/0.052', $read['snapshot']['transformers'][0]['sections'][0]['conductors']['N']);
    }
}
