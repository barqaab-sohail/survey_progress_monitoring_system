<?php

namespace App\Services\Mdb;

use App\Jobs\Mdb\GenerateMdbExport;
use App\Models\Mdb\ExportJob;
use App\Models\Mdb\Revision;
use App\Models\Mdb\SourceFile;
use App\Models\Mdb\SurveyBatch;
use App\Models\Mdb\Template;
use App\Models\User;
use App\Services\AuditService;
use App\Services\DriveStorage\FileStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ExportService
{
    public function __construct(
        private readonly ExportPayloadBuilder $payloads,
        private readonly SnapshotService $snapshots,
        private readonly Exporter $exporter,
        private readonly ReadbackVerifier $readback,
        private readonly WorkflowAccess $access,
        private readonly AuditService $audit,
    ) {}

    public function request(SurveyBatch $batch, User $actor, ?int $transformerId = null, ?string $surveyNodeMode = null): ExportJob
    {
        if ($batch->staged_workflow) {
            $this->access->authorize($actor, $batch, 'generate', $transformerId);
        }
        $this->access->authorize($actor, $batch, 'export', $transformerId);

        return DB::transaction(function () use ($batch, $actor, $transformerId, $surveyNodeMode) {
            $locked = SurveyBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $this->access->authorize($actor, $locked, $locked->staged_workflow ? 'generate' : 'export', $transformerId);
            $revision = $this->assertApproved($locked, $transformerId);
            // Keep the original approval identity and freeze current engineering in the job payload.
            $revision = clone $revision;
            $revision->snapshot = $this->snapshots->exportView($locked, $revision, $transformerId);
            app(\App\Services\TransformerRegistryService::class)->assertForBatch($locked, $transformerId);
            $manifest = $locked->staged_workflow ? app(GenerationInputService::class)->manifest($locked, $revision, $transformerId) : [];
            $template = Template::find($revision->snapshot['template']['id'] ?? null);
            $this->require($template !== null, 'Select a current MDB template in Engineering Configuration.');
            $simple = GenerationMode::simple($revision->snapshot['configuration'] ?? []);
            if ($simple) {
                $validationSnapshot = $revision->snapshot;
                if ($transformerId !== null) $validationSnapshot['transformers'] = array_values(array_filter($validationSnapshot['transformers'], fn ($t) => (int) $t['id'] === $transformerId));
                $validation = app(NetworkValidator::class)->validate($validationSnapshot);
                $this->require($validation['valid'], implode(' ', array_column($validation['errors'], 'message')));
            }
            $mappingVersion = $revision->snapshot['configuration']['settings']['mapping']['version'] ?? ($simple ? ExportPayloadBuilder::EXTENDED_VERSION : ExportPayloadBuilder::VERSION);
            $identity = [$revision->sha256, $this->snapshots->hash($revision->snapshot), $transformerId ?? 'feeder', $template->sha256, $mappingVersion, ProjectionService::LENGTH_METHOD, ExportPayloadBuilder::EXPORT_REVISION];
            if ($surveyNodeMode !== null) {
                $identity[] = 'survey-layout-v10:'.$surveyNodeMode;
            }
            if ($manifest) {
                $identity[] = $this->snapshots->hash($manifest);
            }
            $key = hash('sha256', implode('|', $identity));
            $existing = ExportJob::where('idempotency_key', $key)->first();
            if ($existing) {
                return $existing;
            }
            $payload = $surveyNodeMode === null
                ? $this->payloads->build($revision, $template, $transformerId, $key)
                : $this->payloads->build($revision, $template, $transformerId, $key, $surveyNodeMode);
            if ($manifest) {
                $payload['generation_inputs'] = $manifest;
            }
            $disk = config('mdb_workflow.disk', 'local');
            $this->assertPrivateDisk($disk);
            $job = ExportJob::create([
                'batch_id' => $locked->id, 'revision_id' => $revision->id, 'transformer_id' => $transformerId,
                'template_id' => $template->id, 'idempotency_key' => $key, 'status' => 'queued',
                'mapping_version' => $mappingVersion, 'template_version' => $template->version,
                'settings' => $payload['settings'] + ($manifest ? ['generation_inputs' => $manifest] : []), 'requested_by' => $actor->id, 'output_disk' => $disk,
            ]);
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            $path = 'mdb-workflow/exports/'.$job->id.'/approved-payload.json';
            if (! Storage::disk($disk)->put($path, $json)) {
                throw new \RuntimeException('Could not retain the approved export payload.');
            }
            $job->update(['payload_path' => $path, 'payload_sha256' => hash('sha256', $json)]);
            $this->audit->record($actor, 'mdb_workflow.export_requested', $job, [], ['revision_id' => $revision->id, 'revision_sha256' => $revision->sha256, 'payload_sha256' => $job->payload_sha256, 'template_version' => $template->version, 'mapping_version' => $mappingVersion]);
            GenerateMdbExport::dispatch($job->id)->onQueue(config('mdb_workflow.queue', 'mdb'))->afterCommit();

            return $job;
        });
    }

    public function retry(ExportJob $export, User $actor): ExportJob
    {
        if ($export->batch->staged_workflow) {
            $this->access->authorize($actor, $export->batch, 'generate', $export->transformer_id);
        }
        $this->access->authorize($actor, $export->batch, 'export', $export->transformer_id);

        return DB::transaction(function () use ($export, $actor) {
            $batch = SurveyBatch::whereKey($export->batch_id)->lockForUpdate()->firstOrFail();
            $this->access->authorize($actor, $batch, $batch->staged_workflow ? 'generate' : 'export', $export->transformer_id);
            $locked = ExportJob::whereKey($export->id)->lockForUpdate()->firstOrFail();
            $revision = $this->assertApproved($batch, $locked->transformer_id);
            $this->assertGenerationInputs($locked, $batch);
            $this->require($revision->id === $locked->revision_id && ! $locked->superseded_at, 'Export belongs to a superseded revision. Request export of the current approval.');
            $this->require(in_array($locked->status, ['failed', 'worker_not_configured'], true), 'Only failed exports or exports waiting for a worker can be retried.');
            $old = ['status' => $locked->status];
            $locked->update(['status' => 'queued', 'completed_at' => null, 'log' => ($locked->log ? $locked->log."\n" : '').'Retry requested at '.now('UTC')->toIso8601String()]);
            $this->audit->record($actor, 'mdb_workflow.export_retried', $locked, $old, ['status' => 'queued']);
            GenerateMdbExport::dispatch($locked->id)->onQueue(config('mdb_workflow.queue', 'mdb'))->afterCommit();

            return $locked;
        });
    }

    /** A status lease and queue overlap lock protect duplicate deliveries. Completion rechecks approval. */
    public function run(int $id): void
    {
        $metadata = ExportJob::findOrFail($id);
        try {
            $job = DB::transaction(function () use ($id, $metadata) {
                $batch = SurveyBatch::whereKey($metadata->batch_id)->lockForUpdate()->firstOrFail();
                $job = ExportJob::whereKey($id)->lockForUpdate()->firstOrFail();
                if (! $this->isCurrent($job, $batch)) {
                    $job->update(['status' => 'superseded', 'superseded_at' => $job->superseded_at ?? now('UTC')]);

                    return null;
                }
                if (in_array($job->status, ['generated', 'worker_not_configured'], true)) {
                    return null;
                }
                if ($job->status === 'running' && $job->started_at?->gt(now('UTC')->subSeconds((int) config('mdb_workflow.export.timeout', 180) + 60))) {
                    return null;
                }
                $this->assertApproved($batch, $job->transformer_id);
                $this->assertGenerationInputs($job, $batch);
                $job->update(['status' => 'running', 'started_at' => now('UTC'), 'attempts' => $job->attempts + 1]);

                return $job;
            });
        } catch (Throwable $exception) {
            ExportJob::whereKey($id)->whereNull('superseded_at')->where('status', '!=', 'generated')->update(['status' => 'failed', 'log' => mb_substr($exception->getMessage(), 0, 60000), 'completed_at' => now('UTC')]);
            $this->audit->record(User::findOrFail($metadata->requested_by), 'mdb_workflow.export_failed', $metadata, [], ['status' => 'failed'], mb_substr($exception->getMessage(), 0, 4000));
            throw $exception;
        }
        if (! $job) {
            return;
        }
        $stage = storage_path('app/private/mdb-worker-staging/'.$id.'/'.Str::uuid());
        File::ensureDirectoryExists($stage);
        try {
            $this->assertPrivateDisk($job->output_disk);
            $json = Storage::disk($job->output_disk)->get($job->payload_path);
            $this->require(hash_equals($job->payload_sha256, hash('sha256', $json)), 'Retained approved export payload SHA-256 differs.');
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $primaryTransformers = collect($payload['tables']['InstPrimaryTransformers'] ?? []);
            $this->require($primaryTransformers->isNotEmpty() && $primaryTransformers->every(
                fn ($row) => is_string($row['TransformerType'] ?? null) && trim($row['TransformerType']) !== ''
            ), 'TransformerType is required for every transformer. Correct the capacity-to-type mapping and request a new MDB export.');
            $template = $job->template;
            $simple = GenerationMode::simple(['settings' => $payload['settings'] ?? []]);
            $this->require(($simple || ($template->approved_by && $template->approved_at)) && $template->active && hash_equals($template->sha256, $payload['template']['sha256']), 'MDB template has changed or been revoked.');
            $output = $stage.'/approved.mdb';
            $result = $this->exporter->export($payload, $template, $output);
            $readback = $this->readback->verify($output, $payload, $result);
            DB::transaction(function () use ($job, $output, $readback, $result) {
                $batch = SurveyBatch::whereKey($job->batch_id)->lockForUpdate()->firstOrFail();
                $locked = ExportJob::whereKey($job->id)->lockForUpdate()->firstOrFail();
                if (! $this->isCurrent($locked, $batch)) {
                    $locked->update(['status' => 'superseded', 'superseded_at' => now('UTC'), 'log' => 'Approval changed while the worker was running; artifact withheld.']);

                    return;
                }
                $this->assertApproved($batch, $locked->transformer_id);
                $this->assertGenerationInputs($locked, $batch);
                $path = 'mdb-workflow/exports/'.$locked->id.'/approved.mdb';
                $stream = fopen($output, 'rb');
                try {
                    $this->require(Storage::disk($locked->output_disk)->put($path, $stream), 'MDB artifact could not be retained in private storage.');
                } finally {
                    fclose($stream);
                }
                $locked->update([
                    'status' => 'generated', 'output_path' => $path, 'output_sha256' => hash_file('sha256', $output),
                    'readback' => $readback, 'log' => mb_substr((string) ($result['log'] ?? 'DAO readback verified. SynerGEE engineering acceptance pending.'), 0, 60000),
                    'completed_at' => now('UTC'), 'generated_at' => now('UTC'),
                ]);
                $this->audit->record(User::findOrFail($locked->requested_by), 'mdb_workflow.export_generated', $locked, ['status' => 'running'], ['status' => 'generated', 'output_sha256' => $locked->output_sha256, 'revision_id' => $locked->revision_id, 'synergee_validation' => 'pending']);
            });
        } catch (WorkerNotConfigured $exception) {
            ExportJob::whereKey($id)->whereNull('superseded_at')->update(['status' => 'worker_not_configured', 'log' => $exception->getMessage(), 'completed_at' => now('UTC')]);
            $this->audit->record(User::findOrFail($job->requested_by), 'mdb_workflow.export_waiting_for_worker', $job, [], ['status' => 'worker_not_configured'], $exception->getMessage());
        } catch (Throwable $exception) {
            ExportJob::whereKey($id)->whereNull('superseded_at')->where('status', '!=', 'generated')->update(['status' => 'failed', 'log' => mb_substr($exception->getMessage(), 0, 60000), 'completed_at' => now('UTC')]);
            $this->audit->record(User::findOrFail($job->requested_by), 'mdb_workflow.export_failed', $job, [], ['status' => 'failed'], mb_substr($exception->getMessage(), 0, 4000));
            throw $exception;
        } finally {
            $resolved = realpath($stage);
            $root = realpath(storage_path('app/private/mdb-worker-staging'));
            if ($resolved !== false && $root !== false && str_starts_with(strtolower($resolved), strtolower($root).DIRECTORY_SEPARATOR)) {
                File::deleteDirectory($resolved);
            }
        }
    }

    public function assertApproved(SurveyBatch $batch, ?int $transformerId = null): Revision
    {
        $revision = $this->assertApprovedSnapshot($batch, $transformerId);
        $batch->loadMissing('sources.driveStoredFile');
        $sourceRecords = $batch->sources->keyBy('id');
        $snapshot = $transformerId === null ? $revision->snapshot : app(TransformerSnapshotScope::class)->select($revision->snapshot, $transformerId);
        foreach ($snapshot['sources'] ?? [] as $source) {
            $record = $sourceRecords->get($source['id'] ?? null);
            $this->require($record instanceof SourceFile && $record->batch_id === $batch->id
                && $record->disk === $source['disk'] && $record->path === $source['path']
                && $record->sha256 === $source['sha256'],
                'An approved original source record is missing or differs from the frozen revision. Reverify the survey.');
            try {
                app(FileStorage::class)->withPath(
                    $record->driveStoredFile, $source['disk'], $source['path'],
                    function (string $path) use ($source): void {
                        $this->require(is_file($path), 'An approved original source file is no longer retrievable.');
                        $actual = hash_file('sha256', $path);
                        $this->require(is_string($actual) && hash_equals($source['sha256'], $actual),
                            'Approved original source SHA-256 differs: '.$source['original_name'].'.');
                    });
            } catch (ValidationException $exception) {
                throw $exception;
            } catch (Throwable) {
                $this->require(false, 'An approved original source file could not be retrieved from private storage. Check its Google Drive connection and retry.');
            }
        }

        return $revision;
    }

    /** Validate approval and live database records without opening source files. */
    public function assertApprovedSnapshot(SurveyBatch $batch, ?int $transformerId = null): Revision
    {
        $individual = $batch->staged_workflow && $transformerId !== null
            && $batch->transformerApprovals()->where('transformer_id', $transformerId)->whereNotNull('revision_id')->exists();
        if ($individual) {
            $revision = app(TransformerApproval::class)->revision($batch, $transformerId);
            $this->require($revision && $revision->batch_id === $batch->id, 'Approve the selected transformer before generating its MDB.');
            $this->require($batch->decisions()->where('revision_id', $revision->id)->where('decision', 'approve')
                ->whereNotIn('decided_by', $batch->entry_actor_ids ?? [])->exists(), 'A separate Data Verifier must approve this transformer.');
            $this->require(hash_equals($revision->sha256, $this->snapshots->hash($revision->snapshot)), 'The approved transformer revision checksum differs.');
            $scope = app(TransformerSnapshotScope::class);
            $frozen = $scope->select($revision->snapshot, $transformerId);
            $live = $this->snapshots->approvalView($batch, $frozen, $transformerId);
            // Other transformers may advance the batch revision. Generation files
            // are separately frozen and verified by the export's input manifest.
            unset($frozen['batch']['revision'], $frozen['generation_inputs'], $live['batch']['revision'], $live['generation_inputs']);
            $this->require(hash_equals($this->snapshots->hash($frozen), $this->snapshots->hash($live)),
                'This transformer changed after approval. Reverification is required.');
            app(SurveyPhaseConsistency::class)->assertValid(app(SurveyPhaseConsistency::class)->transformer($frozen['transformers'][0]));

            return $revision;
        }
        $revision = $batch->approvedRevision;
        $this->require($batch->status === 'approved' && $revision !== null && $revision->batch_id === $batch->id, 'Final MDB export requires a current approved immutable revision.');
        foreach ($revision->snapshot['transformers'] ?? [] as $transformer) {
            app(SurveyPhaseConsistency::class)->assertValid(app(SurveyPhaseConsistency::class)->transformer($transformer));
        }
        if ($batch->staged_workflow) {
            $this->require($batch->survey_status === 'approved' && $batch->decisions()->where('revision_id', $revision->id)
                ->where('decision', 'approve')->whereNotIn('decided_by', $batch->entry_actor_ids ?? [])->exists(),
                'MDB creation requires approval of this data revision by a separate Data Verifier.');
        }

        $this->require(hash_equals($revision->sha256, $this->snapshots->hash($revision->snapshot)), 'Approved revision SHA-256 differs from its frozen contents.');
        $live = $this->snapshots->approvalView($batch, $revision->snapshot, null);
        $this->require(hash_equals($revision->sha256, $this->snapshots->hash($live)), 'Survey data differ from the approved revision. Reverification is required.');

        return $revision;
    }

    public function isCurrent(ExportJob $export, SurveyBatch $batch): bool
    {
        if ($export->superseded_at) return false;
        try {
            return $this->assertApprovedSnapshot($batch, $export->transformer_id)->id === $export->revision_id;
        } catch (ValidationException) {
            return false;
        }
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['export' => $message]);
        }
    }

    public function assertGenerationInputs(ExportJob $export, SurveyBatch $batch): void
    {
        app(\App\Services\TransformerRegistryService::class)->assertForBatch($batch, $export->transformer_id);
        if ($batch->staged_workflow) {
            $manifest = $export->settings['generation_inputs'] ?? [];
            $this->require(($manifest['approved_revision_id'] ?? null) === $export->revision_id,
                'This MDB needs a frozen input package for its approved data revision.');
            app(GenerationInputService::class)->assertUnchanged($manifest);
        }
    }

    private function assertPrivateDisk(string $disk): void
    {
        $this->require($disk !== 'public' && config('filesystems.disks.'.$disk.'.visibility', 'private') !== 'public', 'MDB workflow payloads and outputs require a private storage disk.');
    }
}
