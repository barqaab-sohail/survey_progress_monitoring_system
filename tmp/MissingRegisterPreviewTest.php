<?php

class MissingRegisterPreviewTest extends \Tests\Feature\MdbMissingTransformerTest
{
    public function test_preview_register_layout(): void
    {
        $this->test_operator_records_missing_transformer_with_trusted_identity_and_idempotent_retry();
        $this->actingAs(\App\Models\User::where('role', 'super_admin')->firstOrFail());
        $record = \App\Models\Mdb\MissingTransformer::firstOrFail();
        $record->update(['transformer_code' => 'T-12345678', 'feeder_code' => '12803', 'pdf_name' => 'G_191026_09 (1).pdf', 'gpx_name' => 'G_191026_9 (2).gpx']);
        $response = $this->get(route('mdb-workflow.missing-transformers.index'))->assertOk();
        file_put_contents(base_path('tmp/missing-register-preview.html'), $response->getContent());
    }
}
