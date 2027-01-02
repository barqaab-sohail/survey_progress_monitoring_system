<?php

namespace App\Http\Controllers;

use App\Jobs\Mdb\ProcessSourceFile;
use App\Models\AuditLog;
use App\Models\Feeder;
use App\Models\Mdb\Configuration;
use App\Models\Mdb\Consumer;
use App\Models\Mdb\EntryRow;
use App\Models\Mdb\ExportJob;
use App\Models\Mdb\GenerationInput;
use App\Models\Mdb\ModelValidation;
use App\Models\Mdb\NetworkSection;
use App\Models\Mdb\NetworkTransformer;
use App\Models\Mdb\PdfLine;
use App\Models\Mdb\PvRecord;
use App\Models\Mdb\SourceFile;
use App\Models\Mdb\SurveyBatch;
use App\Models\Mdb\Template;
use App\Models\Mdb\VerificationDecision;
use App\Models\Mdb\Waypoint;
use App\Models\Project;
use App\Models\SurveyTeam;
use App\Models\User;
use App\Services\Audit\Payload;
use App\Services\AuditService;
use App\Services\DriveStorage\FileStorage;
use App\Services\Mdb\ApprovedWarehouse;
use App\Services\Mdb\EngineeringDefaults;
use App\Services\Mdb\EntryService;
use App\Services\Mdb\ExporterFactory;
use App\Services\Mdb\ExportService;
use App\Services\Mdb\NetworkValidator;
use App\Services\Mdb\SnapshotService;
use App\Services\Mdb\SourceReplacement;
use App\Services\Mdb\SourceService;
use App\Services\Mdb\StartingPoleCoordinates;
use App\Services\Mdb\SurveyNodeMode;
use App\Services\Mdb\SurveyPhaseConsistency;
use App\Services\Mdb\TransformerIdentity;
use App\Services\Mdb\TransformerApproval;
use App\Services\Mdb\WorkflowAccess;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MdbWorkflowController extends Controller
{
    private const EARLIEST_SURVEY_DATE = '1900-01-01';

    public function __construct(private WorkflowAccess $access, private SnapshotService $snapshots, private AuditService $audit) {}

    public function index(Request $request)
    {
        Gate::authorize('mdb-workflow.view');
        $filters = $request->validate(['batch_id' => 'nullable|integer|min:1', 'project_id' => 'nullable|integer', 'feeder_id' => 'nullable|integer', 'survey_team_id' => 'nullable|integer', 'user_id' => 'nullable|integer|min:1',
            'survey_date' => 'nullable|date', 'date_from' => 'nullable|date', 'date_to' => 'nullable|date|after_or_equal:date_from', 'transformer' => 'nullable|string|max:255', 'status' => 'nullable|string|max:40', 'pdf_corrections' => 'nullable|in:open,resolved']);
        $query = $this->access->visible($request->user());
        $batchUsers = User::whereIn('id', (clone $query)->selectRaw('COALESCE(entry_assigned_to, entry_operator_id, created_by)'))
            ->orderBy('name')->get(['id', 'name']);
        $stageScope = (clone $query)->where('staged_workflow', true);
        $stageCounts = [
            'entry' => (clone $stageScope)->whereIn('survey_status', ['entry', 'returned'])->count(),
            'survey_verification' => (clone $stageScope)->where('survey_status', 'awaiting_verification')->count(),
            'mdb_creation' => (clone $stageScope)->readyForMdb()->count(),
            'draft' => (clone $stageScope)->where('survey_status', 'entry')->count(),
            'returned' => (clone $stageScope)->where('survey_status', 'returned')->count(),
            'created' => (clone $stageScope)->whereHas('exports', fn ($q) => $q->where('status', 'generated')->whereNull('superseded_at'))->count(),
            'verified' => (clone $stageScope)->readyForMdb()->whereDoesntHave('exports', fn ($q) => $q->where('status', 'generated')->whereNull('superseded_at'))->count(),
        ];
        if ($request->filled('queue')) {
            $queue = $request->validate(['queue' => 'required|in:entry,survey_verification,mdb_creation,processing,mdb_verification'])['queue'];
            $ability = match ($queue) {
                'entry' => 'edit', 'survey_verification' => 'surveyVerify', 'mdb_creation' => 'generate', 'processing' => 'process', 'mdb_verification' => 'analyze'
            };
            abort_unless($this->access->allows($request->user(), $ability), 403);
            $query->where('staged_workflow', true);
            match ($queue) {
                'entry' => $query->whereIn('survey_status', ['entry', 'returned']),
                'survey_verification' => $query->where('survey_status', 'awaiting_verification'),
                'mdb_creation' => $query->readyForMdb(),
                'processing' => $query->where('survey_status', 'approved')->whereNull('approved_revision_id'),
                'mdb_verification' => $query->whereHas('exports', fn ($q) => $q->where('status', 'generated')->whereNull('superseded_at')),
            };
        }
        if (isset($filters['batch_id'])) {
            $query->whereKey($filters['batch_id']);
        }
        foreach (['project_id', 'feeder_id', 'survey_team_id', 'survey_date'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['user_id'])) {
            $query->whereRaw('COALESCE(entry_assigned_to, entry_operator_id, created_by) = ?', [(int) $filters['user_id']]);
        }
        if (! empty($filters['pdf_corrections'])) {
            $query->whereHas('entryCorrections', fn ($q) => $q->where('status', $filters['pdf_corrections']));
        }
        if (! empty($filters['status'])) {
            if ($filters['status'] === 'mdb_created') {
                $query->whereHas('exports', fn ($q) => $q->where('status', 'generated')->whereNull('superseded_at'));
            } elseif ($request->input('queue') === 'mdb_creation' && $filters['status'] === 'approved') {
                $query->readyForMdb();
            } else {
                $status = $filters['status'];
                $query->where(fn ($q) => $q->where(fn ($legacy) => $legacy->where('staged_workflow', false)->where('status', $status))
                    ->orWhere(fn ($staged) => $staged->where('staged_workflow', true)->where('survey_status', $status === 'draft' ? 'entry' : $status)));
            }
        }
        if (! empty($filters['transformer'])) {
            $query->whereHas('transformers', fn ($q) => $q->where('code', 'like', '%'.$filters['transformer'].'%'));
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('survey_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('survey_date', '<=', $filters['date_to']);
        }
        $ids = (clone $query)->pluck('id');
        $transformers = NetworkTransformer::whereIn('batch_id', $ids);
        $metrics = [
            'surveyed_transformers' => (clone $transformers)->count(),
            'sections_entered' => NetworkSection::whereIn('transformer_id', (clone $transformers)->select('id'))->count(),
            'awaiting_verification' => (clone $query)->where('status', 'awaiting_verification')->count(),
            'approved_transformers' => (clone $transformers)->where(fn ($q) => $q
                ->whereHas('batch', fn ($batch) => $batch->whereNotNull('approved_revision_id'))
                ->orWhere(fn ($partial) => $partial->whereHas('batch', fn ($batch) => $batch->where('survey_status', 'awaiting_verification'))
                    ->whereHas('approval', fn ($approval) => $approval->whereNotNull('revision_id'))))->count(),
            'export_failures' => ExportJob::whereIn('batch_id', $ids)->whereIn('status', ['failed', 'worker_not_configured'])->count(),
            'mdb_generated' => ExportJob::whereIn('batch_id', $ids)->where('status', 'generated')->whereNull('superseded_at')->count(),
            'analysis_accepted' => ModelValidation::where('status', 'accepted')->whereIn('id', ModelValidation::selectRaw('MAX(id)')->groupBy('export_job_id'))
                ->whereHas('exportJob', fn ($q) => $q->whereIn('batch_id', $ids)->where('status', 'generated')->whereNull('superseded_at'))->count(),
        ];
        // Listing batches must not build full network snapshots. A changed revision or
        // expired cache previously triggered validation of every visible batch here,
        // which could exhaust PHP memory before the operator reached the list.
        // Current validation results remain available on each batch's review page.

        $batches = $query->with(['project', 'feeder', 'entryAssignee', 'verificationAssignee', 'mdbAssignee', 'entryOperator', 'creator', 'transformers', 'sources',
            'entryCorrections' => fn ($q) => $q->where('status', 'open')->latest('id')])->withCount(['transformers', 'sources', 'exports',
                'entryCorrections as open_pdf_corrections_count' => fn ($q) => $q->where('status', 'open')])->latest()->paginate(20)->withQueryString();
        $reviewers = collect();
        $holders = [];
        $canManageReviews = $request->user()->hasRole('super_admin');
        if ($canManageReviews || $request->user()->hasRole('survey_data_verifier')) {
            $pending = $batches->getCollection()->filter(fn ($batch) => $batch->staged_workflow && $batch->survey_status === 'awaiting_verification');
            if ($canManageReviews && $pending->isNotEmpty()) {
                $reviewers = User::role('survey_data_verifier')->where('status', 'active')->with(['roles', 'organization'])->orderBy('name')->get();
            }
            foreach ($pending as $pendingBatch) {
                $holders[$pendingBatch->id] = $this->access->reviewHolder($pendingBatch);
            }
        }

        return view('mdb-workflow.index', compact('batches', 'reviewers', 'holders', 'canManageReviews') + [
            'metrics' => $metrics, 'filters' => $filters, 'stageCounts' => $stageCounts, 'batchUsers' => $batchUsers] + $this->references($request));
    }

    public function create(Request $request)
    {
        Gate::authorize('mdb-workflow.upload');

        return view('mdb-workflow.create', $this->references($request, importedKmzOnly: true) + [
            'entryOperators' => User::where('status', 'active')->whereHas('roles', fn ($q) => $q->where('name', 'survey_data_entry_operator'))->orderBy('name')->get(),
            'earliestSurveyDate' => self::EARLIEST_SURVEY_DATE,
            'latestSurveyDate' => today()->toDateString(),
        ]);
    }

    public function previewDrive(Request $request)
    {
        Gate::authorize('mdb-workflow.upload');
        $data = $request->validate(['drive_file_id' => 'required|string|max:200']);
        try {
            return app(SourceService::class)->withDriveFile($request->user(), $data['drive_file_id'], function ($file) {
                abort_unless($file->getSize() <= (int) config('mdb_workflow.max_pdf_mb', 100) * 1024 * 1024, 422);
                $body = file_get_contents($file->getRealPath());
                if (! str_starts_with($body, '%PDF-')) {
                    throw ValidationException::withMessages(['drive_file_id' => 'The file content is not a PDF.']);
                }

                return response($body, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
            }, 'pdf');
        } catch (RequestException|ConnectionException $exception) {
            throw ValidationException::withMessages(['drive_file_id' => 'Could not retrieve this file. Check your Drive connection and file access, then retry.']);
        }
    }

    public function store(Request $request)
    {
        Gate::authorize('mdb-workflow.upload');
        $isProjectManager = $request->user()->hasRole('project_manager');
        $isEntryOperator = $request->user()->hasRole('survey_data_entry_operator');
        $data = $request->validate(['project_id' => 'required|exists:projects,id', 'feeder_id' => 'required|exists:feeders,id',
            'survey_team_id' => ['nullable', 'integer', 'exists:survey_teams,id'],
            'entry_assigned_to' => [$isProjectManager ? 'required' : 'prohibited', 'nullable', 'integer', Rule::exists('users', 'id')->where('status', 'active')],
            'survey_date' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:'.self::EARLIEST_SURVEY_DATE, 'before_or_equal:'.today()->toDateString()],
            'survey_pdf' => 'required_without:survey_pdf_drive_id|nullable|file|extensions:pdf',
            'gps_gpx' => 'required_without:gps_gpx_drive_id|nullable|file|extensions:gpx',
            'survey_pdf_drive_id' => 'nullable|string|regex:/^[A-Za-z0-9_-]{10,200}$/',
            'gps_gpx_drive_id' => 'nullable|string|regex:/^[A-Za-z0-9_-]{10,200}$/'], [
            'survey_date.date_format' => 'Enter a valid survey date with a four-digit year.',
            'survey_date.after_or_equal' => 'Enter a survey date on or after :date.',
            'survey_date.before_or_equal' => 'The survey date cannot be in the future.',
        ]);
        foreach (['survey_pdf', 'gps_gpx'] as $field) {
            if ($request->hasFile($field) && $request->filled($field.'_drive_id')) {
                throw ValidationException::withMessages([$field => 'Choose either a local file or a Drive file.']);
            }
        }
        $team = ! empty($data['survey_team_id']) ? SurveyTeam::findOrFail($data['survey_team_id']) : null;
        $feeder = Feeder::active()->findOrFail($data['feeder_id']);
        if (! Feeder::eligibleForBatch()->whereKey($feeder->id)->exists()) {
            throw ValidationException::withMessages(['feeder_id' => 'This feeder needs a completed KMZ import and at least one actual transformer record before a batch can be created. An imported transformer count alone is not sufficient.']);
        }
        if ($isProjectManager && ! User::whereKey($data['entry_assigned_to'])->whereHas('roles', fn ($q) => $q->where('name', 'survey_data_entry_operator'))->exists()) {
            throw ValidationException::withMessages(['entry_assigned_to' => 'Select an active Data Entry Operator.']);
        }
        abort_unless((! $team || ($team->status === 'active' && $team->project_id === (int) $data['project_id'])) && $feeder->project_id === (int) $data['project_id'], 422, 'Team, feeder and project must match.');
        if ($team && ! $isProjectManager && ! $isEntryOperator && ! $request->user()->hasRole('super_admin')) {
            if (! $team->members()->whereKey($request->user()->id)->exists()) {
                throw ValidationException::withMessages(['survey_team_id' => 'You are not a member of the selected survey team. Ask the Super Admin to add you to the team.']);
            }
            if (! $feeder->assignments()->where('survey_team_id', $team->id)->where('status', 'active')->whereDate('start_date', '<=', today())
                ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', today()))->exists()) {
                throw ValidationException::withMessages(['feeder_id' => 'This feeder is not currently assigned to the selected survey team. Ask the team leader or Super Admin to assign it first.']);
            }
        }
        $storedPaths = [];
        try {
            $batch = DB::transaction(function () use ($data, $request, &$storedPaths) {
                app(EngineeringDefaults::class)->initialize(Project::findOrFail($data['project_id']), $request->user());
                $batchData = array_intersect_key($data, array_flip(['project_id', 'feeder_id', 'survey_team_id', 'survey_date', 'entry_assigned_to']));
                if ($request->user()->hasRole('survey_data_entry_operator')) {
                    $batchData['entry_assigned_to'] = $request->user()->id;
                }
                $batch = SurveyBatch::create($batchData + ['created_by' => $request->user()->id, 'status' => 'draft', 'staged_workflow' => true]);
                foreach (['survey_pdf' => 'pdf', 'gps_gpx' => 'gpx'] as $field => $kind) {
                    try {
                        $service = app(SourceService::class);
                        $source = $request->hasFile($field)
                            ? $service->store($batch, $request->user(), $request->file($field))
                            : $service->importDrive($batch, $request->user(), $data[$field.'_drive_id'], expectedKind: $kind);
                        $storedPaths[] = $source->path;
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([$field => collect($exception->errors())->flatten()->all()]);
                    } catch (RequestException|ConnectionException $exception) {
                        throw ValidationException::withMessages([$field => 'Could not retrieve this Drive file. Check your connection and file access, then retry.']);
                    }
                }
                $this->audit->record($request->user(), 'mdb.batch_created', $batch, [], $batch->toArray());

                return $batch;
            });

        } catch (\Throwable $exception) {
            foreach ($storedPaths as $storedPath) {
                if (! SourceFile::where('path', $storedPath)->exists()) {
                    Storage::disk('local')->delete($storedPath);
                }
            }
            throw $exception;
        }

        return to_route('mdb-workflow.show', $batch)->with('success', 'Batch created. Source processing is queued.');
    }

    public function show(Request $request, SurveyBatch $batch)
    {
        $this->access->authorize($request->user(), $batch);

        return view('mdb-workflow.show', ['batch' => $batch->load(['project', 'feeder', 'surveyTeam', 'generationInputs', 'waypoints.generationInput']),
            'editorData' => app(EntryService::class)->editorData($batch), 'canEdit' => $this->access->canEdit($request->user(), $batch),
            'canUpload' => $this->access->canUpload($request->user(), $batch)]);
    }

    public function destroy(Request $request, SurveyBatch $batch)
    {
        abort_unless($request->user()->role?->value === 'super_admin', 403);
        $request->validate(['confirmed' => ['required', 'accepted']]);

        try {
            $filesToRemove = DB::transaction(function () use ($request, $batch) {
                $locked = SurveyBatch::query()->lockForUpdate()->findOrFail($batch->id);
                $sources = $locked->sources()->get();
                $transformerIds = $locked->transformers()->pluck('id');
                $sectionIds = NetworkSection::whereIn('transformer_id', $transformerIds)->pluck('id');
                $entryRowIds = EntryRow::whereIn('transformer_id', $transformerIds)->pluck('id');
                $exportIds = $locked->exports()->pluck('id');
                $pdfNames = $sources->where('kind', 'pdf')->pluck('original_name')->values()->all();
                $transformerCodes = $locked->transformers()->pluck('code')->values()->all();
                // Drive archive rows own their staging files. Other batches can
                // reuse the same archive through the content hash claim.
                $files = $sources->whereNull('drive_stored_file_id')->map(fn ($source) => ['disk' => $source->disk, 'path' => $source->path])->all();
                foreach ($sources as $source) {
                    foreach ($source->metadata['replacement_history'] ?? [] as $version) {
                        $files[] = ['disk' => 'local', 'path' => $version['archive_path']];
                        if (empty($version['drive_stored_file_id'])) {
                            $files[] = ['disk' => $version['disk'], 'path' => $version['path']];
                        }
                    }
                }
                $files = array_merge($files, DB::table('mdb_workflow_generation_inputs')->where('batch_id', $locked->id)->get(['disk', 'path'])->map(fn ($file) => (array) $file)->all());
                $files = array_merge($files, $locked->entryCorrections()->whereNotNull('screenshot_path')->pluck('screenshot_path')
                    ->map(fn ($path) => ['disk' => 'local', 'path' => $path])->all());
                $files = array_merge($files, $locked->exports()->get(['output_disk', 'output_path', 'payload_path'])->flatMap(fn ($export) => collect([
                    ['disk' => $export->output_disk, 'path' => $export->output_path], ['disk' => $export->output_disk, 'path' => $export->payload_path],
                ]))->all());

                $this->audit->record($request->user(), 'mdb.pdf_entry_deleted', $locked, [
                    'batch_id' => $locked->id, 'survey_date' => $locked->survey_date?->toDateString(), 'pdf_files' => $pdfNames,
                    'transformer_codes' => $transformerCodes, 'source_count' => $sources->count(),
                ], [], 'Super Admin permanently deleted PDF data entry Batch #'.$locked->id.'.');

                DB::table('mdb_workflow_model_validations')->whereIn('export_job_id', $exportIds)->delete();
                DB::table('mdb_workflow_exports')->where('batch_id', $locked->id)->delete();
                DB::table('mdb_workflow_decisions')->where('batch_id', $locked->id)->delete();
                DB::table('mdb_workflow_revisions')->where('batch_id', $locked->id)->delete();
                DB::table('mdb_workflow_pv_records')->whereIn('transformer_id', $transformerIds)->delete();
                DB::table('mdb_workflow_entry_rows')->whereIn('id', $entryRowIds)->delete();
                DB::table('mdb_workflow_consumers')->whereIn('section_id', $sectionIds)->delete();
                DB::table('mdb_workflow_sections')->whereIn('id', $sectionIds)->delete();
                DB::table('mdb_workflow_transformers')->whereIn('id', $transformerIds)->update(['source_waypoint_id' => null]);
                DB::table('mdb_workflow_transformers')->whereIn('id', $transformerIds)->delete();
                DB::table('mdb_workflow_waypoints')->where('batch_id', $locked->id)->delete();
                DB::table('mdb_workflow_sources')->where('batch_id', $locked->id)->update(['parent_source_id' => null]);
                DB::table('mdb_workflow_sources')->where('batch_id', $locked->id)->delete();
                $locked->delete();

                return ['files' => $files];
            });

            foreach ($filesToRemove['files'] as $file) {
                if (! empty($file['path']) && ! empty($file['disk'])) {
                    Storage::disk($file['disk'])->delete($file['path']);
                }
            }
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withErrors(['delete' => 'The PDF data entry could not be deleted. No entry data was changed. Please try again or contact support.']);
        }

        return to_route('mdb-workflow.index')->with('success', 'PDF data entry Batch #'.$batch->id.' was permanently deleted.');
    }

    public function manageReview(Request $request, SurveyBatch $batch)
    {
        $admin = $request->user();
        abort_unless($admin->hasRole('super_admin') && $this->access->allows($admin, 'surveyVerify'), 403);
        $data = $request->validate([
            'action' => 'required|in:release,transfer',
            'verifier_id' => 'required_if:action,transfer|nullable|integer',
            'holder_id' => 'required|integer',
        ]);

        $recipient = DB::transaction(function () use ($batch, $admin, $data) {
            $locked = SurveyBatch::lockForUpdate()->findOrFail($batch->id);
            abort_unless($locked->staged_workflow && $locked->survey_status === 'awaiting_verification', 409,
                'This batch is no longer pending verification.');
            $holder = $this->access->reviewHolder($locked);
            if ((int) $data['holder_id'] !== ($holder['id'] ?? 0)) {
                throw ValidationException::withMessages(['holder_id' => 'The reviewer changed. Refresh the batch list and try again.']);
            }
            $recipient = null;
            $before = ['holder' => $holder, 'verification_assigned_to' => $locked->verification_assigned_to];
            if ($data['action'] === 'transfer') {
                $recipient = User::findOrFail($data['verifier_id']);
                if (! $this->access->eligibleVerifier($recipient, $locked) || $recipient->id === ($holder['id'] ?? null)
                    || ! $this->access->visible($recipient)->whereKey($locked->id)->exists()) {
                    throw ValidationException::withMessages(['verifier_id' => 'Select another active verifier who did not enter this batch.']);
                }
                $locked->update(['verification_assigned_to' => $recipient->id]);
            }
            $this->audit->record($admin, $recipient ? 'mdb.review_transferred' : 'mdb.review_released', $locked,
                $before, ['verifier_id' => $recipient?->id, 'verification_assigned_to' => $locked->verification_assigned_to]);
            $this->access->changeReview($locked, $recipient);

            return $recipient;
        });

        return $recipient
            ? back()->with('success', "Batch #{$batch->id} transferred to {$recipient->name}.")
            : to_route('mdb-workflow.review', $batch)->with('success', 'Review released.');
    }

    public function renewReview(Request $request, SurveyBatch $batch)
    {
        abort_unless($this->access->reviewing($request->user(), $batch), 409);

        $this->access->authorize($request->user(), $batch, 'surveyVerify', renewOnly: true);

        return response()->noContent();
    }

    public function leaveReview(Request $request, SurveyBatch $batch)
    {
        $this->access->leaveReview($request->user(), $batch);

        return to_route('mdb-workflow.index', ['queue' => 'survey_verification']);
    }

    public function review(Request $request, SurveyBatch $batch)
    {
        $this->access->authorize($request->user(), $batch);
        $batch->load(['project', 'feeder', 'surveyTeam', 'sources', 'waypoints', 'transformers.entryRows', 'transformers.sections.consumers', 'exports.transformer', 'exports.revision', 'exports.generator', 'approvedRevision']);
        $approvals = $batch->staged_workflow ? app(TransformerApproval::class)->state($batch) : null;
        $defaultGenerationId = collect($approvals['items'] ?? [])->first(fn ($item) => $item['approved'] && $item['revision_id'])['id'] ?? null;
        $defaultId = $this->access->allowsForBatch($request->user(), $batch, 'generate')
            && ! $this->access->allowsForBatch($request->user(), $batch, 'surveyVerify') ? $defaultGenerationId : null;
        $active = $batch->transformers->firstWhere('id', (int) $request->input('transformer_id', $defaultId)) ?? $batch->transformers->first();
        $generationRevision = $batch->staged_workflow && $active ? app(TransformerApproval::class)->revision($batch, $active->id) : $batch->approvedRevision;

        return view('mdb-workflow.review', ['batch' => $batch, 'entryIssues' => app(EntryService::class)->issues($batch),
            'transformerApprovals' => $approvals, 'activeTransformerId' => $active?->id, 'generationRevision' => $generationRevision,
            'canCorrect' => $this->access->allowsForBatch($request->user(), $batch, 'surveyVerify') && ! in_array($request->user()->id, $batch->entry_actor_ids ?? [], true) && ($batch->staged_workflow ? $batch->survey_status === 'awaiting_verification' : in_array($batch->status, ['draft', 'submitted', 'returned', 'awaiting_verification'], true)),
            'canEdit' => $this->access->canEdit($request->user(), $batch),
            'canVerify' => $this->access->allowsForBatch($request->user(), $batch, 'surveyVerify') && ! in_array($request->user()->id, $batch->entry_actor_ids ?? [], true),
            'canCreateMdb' => (! $batch->staged_workflow || $generationRevision !== null) && $this->access->allowsForBatch($request->user(), $batch, $batch->staged_workflow ? 'generate' : 'export') && $this->access->allowsForBatch($request->user(), $batch, 'export'),
            'validation' => app(NetworkValidator::class)->validate($generationRevision && $active
                ? app(\App\Services\Mdb\TransformerSnapshotScope::class)->select($generationRevision->snapshot, $active->id) : $batch),
            'workerConfigured' => ExporterFactory::make()->configured(),
            'workflowHistory' => AuditLog::select(['id', 'user_id', 'action', 'created_at'])->selectRaw('SUBSTR(reason, 1, 2049) AS reason')->with('user')->where(function ($query) use ($batch) {
                $query->where(fn ($scope) => $scope->where('auditable_type', (new NetworkTransformer)->getMorphClass())->whereIn('auditable_id', $batch->transformers()->select('id')))
                    ->orWhere(fn ($scope) => $scope->where('auditable_type', (new EntryRow)->getMorphClass())->whereIn('auditable_id', EntryRow::whereIn('transformer_id', $batch->transformers()->select('id'))->select('id')))
                    ->orWhere(fn ($scope) => $scope->where('auditable_type', $batch->getMorphClass())->where('auditable_id', $batch->id))
                    ->orWhere(fn ($scope) => $scope->where('auditable_type', (new ExportJob)->getMorphClass())->whereIn('auditable_id', $batch->exports()->select('id')));
            })->whereIn('action', ['mdb.verifier_row_corrected', 'mdb.verifier_header_corrected', 'mdb.survey_submit', 'mdb.survey_approve', 'mdb.survey_return', 'mdb.survey_flag', 'mdb.survey_reopened', 'mdb_workflow.export_requested',
                'mdb.transformer_approved', 'mdb_workflow.export_generated', 'mdb_workflow.export_retried', 'mdb_workflow.export_failed', 'mdb.output_downloaded'])->orderBy('id')->get()
                ->each(fn ($event) => $event->setAttribute('reason', (new Payload)->text($event->reason)))]);
    }

    public function advanced(Request $request, SurveyBatch $batch)
    {
        $this->access->authorize($request->user(), $batch);
        $batch->load(['project', 'feeder', 'surveyTeam', 'approvedRevision', 'sources.waypoints', 'waypoints', 'transformers.sourceWaypoint', 'transformers.sections.consumers', 'transformers.pvRecords', 'decisions.verifier', 'decisions.revision', 'exports.validations.analyst', 'exports.revision', 'exports.template', 'exports.transformer']);
        $active = $batch->transformers->firstWhere('id', (int) $request->input('transformer_id')) ?? $batch->transformers->first();
        $generationRevision = $batch->staged_workflow && $active ? app(TransformerApproval::class)->revision($batch, $active->id) : $batch->approvedRevision;

        return view('mdb-workflow.advanced', ['batch' => $batch, 'generationRevision' => $generationRevision,
            'validation' => app(NetworkValidator::class)->validate($generationRevision && $active
                ? app(\App\Services\Mdb\TransformerSnapshotScope::class)->select($generationRevision->snapshot, $active->id) : $batch),
            'canEdit' => ! $batch->staged_workflow && $this->access->allows($request->user(), 'edit'),
            'canUpload' => $this->access->canUpload($request->user(), $batch), 'entryIssues' => app(EntryService::class)->issues($batch),
            'canVerify' => $this->access->allowsForBatch($request->user(), $batch, 'surveyVerify') && ! in_array($request->user()->id, $batch->entry_actor_ids ?? [], true),
            'canCreateMdb' => (! $batch->staged_workflow || $generationRevision !== null) && $this->access->allowsForBatch($request->user(), $batch, $batch->staged_workflow ? 'generate' : 'export'),
            'configuration' => Configuration::where('project_id', $batch->project_id)->first(), 'templates' => Template::where('active', true)->get(),
            'workerConfigured' => ExporterFactory::make()->configured()]);
    }

    public function upload(Request $request, SurveyBatch $batch)
    {
        if ($request->filled('parent_source_id')) {
            abort_unless($request->user()->role?->value === 'super_admin', 403);
        }
        $this->access->authorize($request->user(), $batch, 'upload');
        $request->validate(['file' => 'required_without:drive_file_id|file', 'drive_file_id' => 'required_without:file|nullable|string|max:200', 'parent_source_id' => 'nullable|integer']);
        $uploadedSource = null;
        $this->mutate($request, $batch, function (SurveyBatch $locked) use ($request, &$uploadedSource) {
            $parent = $request->filled('parent_source_id') ? $locked->sources()->findOrFail($request->input('parent_source_id')) : null;

            return $uploadedSource = $request->hasFile('file') ? app(SourceService::class)->store($locked, $request->user(), $request->file('file'), $parent)
                : app(SourceService::class)->importDrive($locked, $request->user(), $request->input('drive_file_id'), $parent);
        });
        $message = 'Source preserved and queued for processing.';
        if ($uploadedSource?->driveStoredFile?->duplicate_content) {
            $match = $uploadedSource->driveStoredFile->duplicate_details;
            $message .= ' This file has already been uploaded and will not be uploaded again. Existing file: '.$match['name'].'; feeder '.$match['feeder'].'; uploaded '.$match['uploaded_at'].'; uploader '.$match['uploader'].'.';
        }

        return back()->with('success', $message);
    }

    public function replaceSource(Request $request, SurveyBatch $batch, SourceFile $source)
    {
        abort_unless($request->user()->role?->value === 'super_admin', 403);
        $this->access->authorize($request->user(), $batch);
        abort_unless($source->batch_id === $batch->id, 404);
        $data = $request->validate(['file' => 'required|file', 'revision' => 'required|integer', 'reason' => 'required|string|min:5|max:2000']);
        app(SourceReplacement::class)->replace($batch, $source, $request->user(), $request->file('file'), (int) $data['revision'], $data['reason']);

        return to_route('mdb-workflow.show', $batch)->with('success', 'Source file replaced. Saved entries and source links were preserved. Review the entries against the new file; operators should refresh saved records before continuing.');
    }

    public function retrySource(Request $request, SurveyBatch $batch, SourceFile $source)
    {
        $this->access->authorize($request->user(), $batch, 'upload');
        abort_unless($source->batch_id === $batch->id && $source->status === 'failed', 422);
        $this->mutate($request, $batch, function () use ($source) {
            $source->update(['status' => 'queued']);
            ProcessSourceFile::dispatch($source->id)->afterCommit();

            return $source;
        });

        return back()->with('success', 'Source processing retry queued.');
    }

    public function source(Request $request, SurveyBatch $batch, SourceFile $source)
    {
        $this->access->authorize($request->user(), $batch);
        abort_unless($source->batch_id === $batch->id, 404);
        if ($request->filled('version') && (int) $request->input('version') !== $source->version) {
            abort_unless($request->user()->role?->value === 'super_admin', 403);
            $version = collect($source->metadata['replacement_history'] ?? [])->firstWhere('version', (int) $request->input('version'));
            abort_unless($version, 404);
            $source = new SourceFile($version);
        }
        if (! $source->drive_stored_file_id) {
            $disk = Storage::disk($source->disk);
            abort_unless($disk->exists($source->path), 404);
            abort_unless(hash_equals($source->sha256, hash_file('sha256', $disk->path($source->path))), 409, 'Original source hash verification failed.');
        }

        return app(FileStorage::class)->response($source->driveStoredFile, $source->disk, $source->path,
            $source->original_name, $source->mime, $request->boolean('download') || $source->kind !== 'pdf');
    }

    public function saveTransformer(Request $request, SurveyBatch $batch, ?NetworkTransformer $transformer = null)
    {
        return app(MdbOperatorEntryController::class)->header($request, $batch, $transformer);
        $this->access->authorize($request->user(), $batch, 'edit');
        if ($transformer) {
            abort_unless($transformer->batch_id === $batch->id, 404);
        }
        if (is_string($request->input('code'))) {
            $request->merge(['code' => trim($request->input('code'))]);
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:255', Rule::unique('mdb_workflow_transformers')->where('batch_id', $batch->id)->ignore($transformer?->id)],
            'capacity_kva' => 'required|numeric|gt:0|max:1000000', 'source_waypoint_id' => 'nullable|integer', 'header' => 'nullable|array', 'original_header' => 'nullable|array']);
        $data['header'] = array_replace($transformer?->header ?? [], $this->sanitizeJson($data['header'] ?? []));
        $data['header']['manually_verified'] = $request->boolean('header.manually_verified');
        // Continuation associations are changed only through the explicit confirmed route.
        unset($data['header']['pages']);
        $data['header']['pages'] = $transformer?->header['pages'] ?? [];
        if (! empty($data['source_waypoint_id'])) {
            $batch->waypoints()->findOrFail($data['source_waypoint_id']);
        }
        $this->mutate($request, $batch, function ($locked) use ($transformer, $data) {
            app(TransformerIdentity::class)->assertAvailable($locked, $data['code'], $transformer);

            return $transformer ? tap($transformer)->update($data) : $locked->transformers()->create($data);
        });

        return back()->with('success', 'Transformer header saved. Approval must be renewed after edits.');
    }

    public function saveSection(Request $request, SurveyBatch $batch, NetworkTransformer $transformer, ?NetworkSection $section = null)
    {
        $this->access->authorize($request->user(), $batch, $batch->staged_workflow ? 'process' : 'edit');
        abort_unless($transformer->batch_id === $batch->id && (! $section || $section->transformer_id === $transformer->id), 404);
        $entryRowsOwnHeight = $section?->entryRows()->exists() ?? false;
        $data = $request->validate(['start_reference' => 'nullable|string|max:255', 'end_reference' => 'nullable|string|max:255',
            'start_source_file_id' => 'nullable|integer', 'end_source_file_id' => 'nullable|integer', 'start_waypoint_id' => 'nullable|integer', 'end_waypoint_id' => 'nullable|integer',
            'phases' => 'nullable|array|max:4', 'phases.*' => 'required|in:R,Y,B,N', 'conductors' => 'nullable|array',
            'conductors.*' => ['nullable', 'string', 'max:255', Rule::in(ApprovedWarehouse::conductors())],
            'equipment_type' => 'nullable|string|max:255', 'equipment_ref' => 'nullable|string|max:255', 'pole_class' => 'nullable|string|max:255', 'pole_height' => ($entryRowsOwnHeight ? 'nullable|' : 'required|').'numeric|gt:0|max:10000',
            'pole_height_unit' => 'nullable|in:m,ft', 'source_pdf_id' => 'nullable|integer', 'source_page' => 'nullable|integer|min:1', 'source_row' => 'nullable|string|max:60',
            'original_entry' => 'nullable|array', 'geometry_json' => 'nullable|json', 'measured_length_m' => 'nullable|numeric|min:0.001|max:1000000', 'measured_length_reason' => 'nullable|string|max:4000',
            'consumers' => 'nullable|array', 'consumers.*.count' => 'nullable|integer|min:0|max:1000000', 'consumers.*.original_value' => 'nullable|string|max:1000', 'consumers.*.demand' => 'nullable|array']);
        foreach (['start', 'end'] as $endpoint) {
            if (! empty($data[$endpoint.'_source_file_id'])) {
                $batch->sources()->where('kind', 'gpx')->findOrFail($data[$endpoint.'_source_file_id']);
            }
            if (! empty($data[$endpoint.'_waypoint_id'])) {
                $selectedWaypoint = $batch->waypoints()->findOrFail($data[$endpoint.'_waypoint_id']);
                if ($selectedWaypoint->generation_input_id) {
                    abort_unless($endpoint === 'start', 422, 'A KMZ-only point can only be used as a section start waypoint.');
                    $data[$endpoint.'_source_file_id'] = null;
                    $data[$endpoint.'_reference'] = $selectedWaypoint->name;
                    $data['original_entry'][$endpoint.'_coordinate_source'] = 'kmz';
                }
            }
        }
        if (! empty($data['source_pdf_id'])) {
            $batch->sources()->where('kind', 'pdf')->findOrFail($data['source_pdf_id']);
        }
        if (($data['pole_height_unit'] ?? null) === 'm') {
            $data['pole_height'] = round((float) $data['pole_height'] * 3.280839895, 4);
        }
        $data['pole_height_unit'] = 'ft';
        $consumers = $data['consumers'] ?? [];
        unset($data['consumers']);
        $data['geometry'] = empty($data['geometry_json']) ? null : json_decode($data['geometry_json'], true, 64, JSON_THROW_ON_ERROR);
        unset($data['geometry_json']);
        $data['length_approved_by'] = null;
        $data['original_entry'] = $this->sanitizeJson($data['original_entry'] ?? []);
        $data['original_entry']['manually_verified'] = $request->boolean('original_entry.manually_verified');
        if ($section && $section->entryRows()->exists()) {
            // The operator rows own endpoints, conductors, counts and per-pole observations.
            // Keep engineering references/geometry/demand editable in the advanced screen.
            foreach (['start_reference', 'end_reference', 'start_source_file_id', 'end_source_file_id', 'start_waypoint_id', 'end_waypoint_id',
                'phases', 'conductors', 'equipment_type', 'pole_class', 'pole_height', 'pole_height_unit', 'source_pdf_id', 'source_page', 'source_row'] as $ownedField) {
                unset($data[$ownedField]);
            }
            $data['original_entry'] = $section->original_entry;
            foreach ($consumers as $category => &$consumer) {
                $stored = $section->consumers()->where('category', $category)->first();
                $consumer['count'] = $stored?->count;
                $consumer['original_value'] = $stored?->original_value;
            }
            unset($consumer);
        }
        if (! empty($data['original_entry']['ditto_copied_from_section_id'])) {
            $batch->transformers()->whereHas('sections', fn ($q) => $q->whereKey($data['original_entry']['ditto_copied_from_section_id']))->firstOrFail();
            $request->validate(['original_entry.ditto_copy_confirmed' => 'accepted']);
            $data['original_entry']['ditto_copy_confirmed'] = true;
        }
        $previousConductors = $section?->conductors ?? [];
        $this->mutate($request, $batch, function () use ($data, $consumers, $transformer, $section, $previousConductors) {
            $record = $section ? tap($section)->update($data) : $transformer->sections()->create($data);
            foreach ($consumers as $category => $consumer) {
                if (! in_array($category, ['rs', 'rl', 'sc', 'lc', 'si', 'li', 'pb', 'ag', 'st'], true)) {
                    continue;
                }
                $demand = $this->sanitizeJson($consumer['demand'] ?? []);
                unset($demand['approved_by']);
                if (isset($demand['phase_values'])) {
                    $demand['phase_values'] = array_filter($demand['phase_values'], fn ($values) => is_array($values) && count(array_filter($values, fn ($value) => $value !== null && $value !== '')) > 0);
                }
                $record->consumers()->updateOrCreate(['category' => $category], ['count' => $consumer['count'] ?? null, 'original_value' => $consumer['original_value'] ?? null, 'demand' => $demand ?: null]);
            }

            $phaseCheck = app(SurveyPhaseConsistency::class);
            $requiredPhases = array_values(array_filter(['R', 'Y', 'B'], fn ($phase) => $phaseCheck->availability($previousConductors[$phase] ?? null) === true
                && $phaseCheck->availability($record->conductors[$phase] ?? null) !== true));
            $phaseCheck->assertValid($phaseCheck->section($record->fresh('consumers')->toArray(), $record->entryRows()->get()->map->surveyData()->all(),
                'Transformer '.$transformer->code.', section '.$record->id.', E '.($record->end_reference ?? '?'), true, $requiredPhases));

            return $record;
        });

        return back()->with('success', 'Survey row saved with original values and explicit endpoints.');
    }

    public function associatePage(Request $request, SurveyBatch $batch, NetworkTransformer $transformer)
    {
        $this->access->authorize($request->user(), $batch, 'edit');
        abort_unless($transformer->batch_id === $batch->id, 404);
        $data = $request->validate(['source_pdf_id' => 'required|integer', 'page' => 'required|integer|min:1', 'role' => 'required|in:header,continuation,pv', 'confirmed' => 'accepted']);
        $pdf = $batch->sources()->where('kind', 'pdf')->where('status', 'ready')->findOrFail($data['source_pdf_id']);
        abort_unless($data['page'] <= ($pdf->metadata['page_count'] ?? 0), 422, 'Page is outside this PDF.');
        $this->mutate($request, $batch, function () use ($transformer, $data) {
            $header = $transformer->header ?? [];
            $header['pages'][] = ['source_pdf_id' => (int) $data['source_pdf_id'], 'page' => (int) $data['page'], 'role' => $data['role'], 'confirmed' => true];
            $transformer->update(['header' => $header]);

            return $transformer;
        });

        return $request->expectsJson()
            ? response()->json(app(EntryService::class)->editorData($batch->fresh()))
            : back()->with('success', 'Continuation page explicitly associated with this transformer header.');
    }

    public function savePv(Request $request, SurveyBatch $batch, NetworkTransformer $transformer, ?PvRecord $pv = null)
    {
        $this->access->authorize($request->user(), $batch, $batch->staged_workflow ? 'process' : 'edit');
        abort_unless($transformer->batch_id === $batch->id && (! $pv || $pv->transformer_id === $transformer->id), 404);
        if ($pv?->entry_row_id) {
            throw ValidationException::withMessages(['pv' => 'Edit this PV observation in its S/E row on the operator entry screen.']);
        }
        $data = $request->validate(['section_id' => 'nullable|integer', 'reference' => 'nullable|required_without:meter_number|string|max:255', 'meter_number' => 'nullable|required_without:reference|string|max:255', 'installed_capacity_kw' => 'nullable|numeric|min:0|max:1000000',
            'remarks' => 'nullable|string|max:10000', 'original_entry' => 'nullable|array']);
        $data['reference'] ??= '';
        if (! empty($data['section_id'])) {
            $transformer->sections()->findOrFail($data['section_id']);
        }
        if (isset($data['original_entry'])) {
            $data['original_entry']['manually_verified'] = $request->boolean('original_entry.manually_verified');
        }
        $this->mutate($request, $batch, fn () => $pv ? tap($pv)->update($data) : $transformer->pvRecords()->create($data));

        return back()->with('success', 'PV source record saved.');
    }

    public function removePage(Request $request, SurveyBatch $batch, NetworkTransformer $transformer, int $pageIndex)
    {
        $this->access->authorize($request->user(), $batch, 'edit');
        abort_unless($transformer->batch_id === $batch->id && isset($transformer->header['pages'][$pageIndex]), 404);
        $request->validate(['reason' => 'required|string|min:5|max:4000', 'confirmed' => 'accepted']);
        $this->mutate($request, $batch, function () use ($transformer, $pageIndex) {
            $header = $transformer->header;
            unset($header['pages'][$pageIndex]);
            $header['pages'] = array_values($header['pages']);
            $header['manually_verified'] = false;
            $transformer->update(['header' => $header]);

            return $transformer;
        }, $request->input('reason'));

        return back()->with('success', 'Incorrect page association removed. Recheck the header and any affected survey rows.');
    }

    public function removeSection(Request $request, SurveyBatch $batch, NetworkTransformer $transformer, NetworkSection $section)
    {
        $this->access->authorize($request->user(), $batch, $batch->staged_workflow ? 'process' : 'edit');
        abort_unless($transformer->batch_id === $batch->id && $section->transformer_id === $transformer->id, 404);
        if ($section->entryRows()->exists()) {
            throw ValidationException::withMessages(['section' => 'Delete individual S/E rows with confirmation on the operator entry screen.']);
        }
        $request->validate(['reason' => 'required|string|min:5|max:4000']);
        $this->mutate($request, $batch, function () use ($section) {
            $section->pvRecords()->update(['section_id' => null]);
            $section->consumers()->delete();
            $section->delete();

            return $section; // Retain the affected section ID in audit metadata after deletion.
        }, $request->input('reason'));

        return back()->with('success', 'Section removed from the current network. Previous entries remain in the audit and frozen revisions.');
    }

    public function correctWaypoint(Request $request, SurveyBatch $batch, Waypoint $waypoint)
    {
        $this->access->authorize($request->user(), $batch, 'verify');
        abort_unless($waypoint->batch_id === $batch->id, 404);
        $data = $request->validate(['latitude' => 'required|numeric|between:-90,90', 'longitude' => 'required|numeric|between:-180,180',
            'elevation' => 'sometimes|nullable|numeric|between:-500,9000',
            'reason' => 'required|string|min:5|max:4000', 'evidence' => 'required|string|min:3|max:4000']);
        $this->mutate($request, $batch, function () use ($waypoint, $data, $request) {
            $waypoint->update(['correction' => array_replace($waypoint->correction ?? [], $data), 'correction_approved_by' => $request->user()->id, 'correction_approved_at' => now('UTC')]);

            return $waypoint;
        }, $data['reason']);

        return back()->with('success', 'Verifier-approved correction recorded; original WGS84 coordinates are preserved.');
    }

    public function correctStartingElevation(Request $request, SurveyBatch $batch, NetworkTransformer $transformer)
    {
        $this->access->authorize($request->user(), $batch, 'verify');
        abort_unless($transformer->batch_id === $batch->id, 404);
        abort_unless(app(StartingPoleCoordinates::class)->registered($transformer->toArray()), 422, 'No captured registered starting coordinate is available.');
        $data = $request->validate(['elevation' => 'present|nullable|numeric|between:-500,9000',
            'reason' => 'required|string|min:5|max:4000', 'evidence' => 'required|string|min:3|max:4000']);
        $this->mutate($request, $batch, function () use ($transformer, $data, $request) {
            $header = $transformer->fresh()->header;
            $choice = $header['starting_pole_coordinates'];
            if (! array_key_exists('source_elevation', $choice)) {
                $choice['source_elevation'] = $choice['elevation'] ?? null;
            }
            $choice['elevation'] = $data['elevation'] === null ? null : (float) $data['elevation'];
            $choice['elevation_correction'] = $data + ['approved_by' => $request->user()->id, 'approved_at' => now('UTC')->toIso8601String()];
            $header['starting_pole_coordinates'] = $choice;
            $transformer->update(['header' => $header]);

            return $transformer;
        }, $data['reason']);

        return back()->with('success', 'Starting elevation correction recorded. Latitude/longitude and original source elevation are preserved; verify a fresh revision before generation.');
    }

    public function storeKmzWaypoint(Request $request, SurveyBatch $batch)
    {
        $this->access->authorize($request->user(), $batch, $batch->staged_workflow ? 'surveyVerify' : 'verify');
        abort_unless($batch->staged_workflow, 422, 'KMZ coordinate evidence is supported on staged survey batches.');
        $data = $request->validate([
            'revision' => 'required|integer', 'generation_input_id' => 'required|integer',
            'name' => 'required|string|max:100', 'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180', 'elevation' => 'nullable|numeric|between:-12000,100000',
            'reason' => 'required|string|min:5|max:4000', 'evidence' => 'required|string|min:3|max:4000',
        ]);
        $input = $batch->generationInputs()->where('kind', 'kmz')->findOrFail($data['generation_input_id']);
        $this->assertKmzInputIntegrity($input);
        $this->mutate($request, $batch, function (SurveyBatch $locked) use ($data, $request) {
            $input = $locked->generationInputs()->where('kind', 'kmz')->findOrFail($data['generation_input_id']);
            $this->assertKmzInputIntegrity($input);

            return $locked->waypoints()->create([
                'source_file_id' => null, 'generation_input_id' => $input->id,
                'name' => $data['name'], 'latitude' => $data['latitude'], 'longitude' => $data['longitude'],
                'elevation' => $data['elevation'] ?? null, 'description' => 'Verified KMZ survey start point',
                'original_entry' => ['coordinate_source' => 'kmz', 'generation_input_sha256' => $input->sha256,
                    'evidence' => $data['evidence'], 'reason' => $data['reason'], 'verified_by' => $request->user()->id],
            ]);
        }, $data['reason']);

        return back()->with('success', 'Verified KMZ waypoint recorded. Submit the changed survey revision for verification; the matching first S point will use these coordinates.');
    }

    private function assertKmzInputIntegrity(GenerationInput $input): void
    {
        $disk = Storage::disk($input->disk);
        if (! $disk->exists($input->path) || ! hash_equals($input->sha256, hash_file('sha256', $disk->path($input->path)))) {
            throw ValidationException::withMessages(['generation_input_id' => 'The original KMZ evidence file is missing or its checksum changed. Upload the verified KMZ again.']);
        }
    }

    public function approveLength(Request $request, SurveyBatch $batch, NetworkTransformer $transformer, NetworkSection $section)
    {
        $this->access->authorize($request->user(), $batch, 'verify');
        abort_unless($transformer->batch_id === $batch->id && $section->transformer_id === $transformer->id && $section->measured_length_m && $section->measured_length_reason, 422);
        $request->validate(['reason' => 'required|string|min:5|max:4000']);
        $this->mutate($request, $batch, fn () => tap($section)->update(['length_approved_by' => $request->user()->id]), $request->input('reason'));

        return back()->with('success', 'Measured-length override approved.');
    }

    public function approveDemand(Request $request, SurveyBatch $batch, NetworkTransformer $transformer, NetworkSection $section, Consumer $consumer)
    {
        $this->access->authorize($request->user(), $batch, 'verify');
        abort_unless($transformer->batch_id === $batch->id && $section->transformer_id === $transformer->id && $consumer->section_id === $section->id, 404);
        $request->validate(['reason' => 'required|string|min:5|max:4000']);
        $demand = $consumer->demand ?? [];
        if (empty($demand['method']) || empty($demand['evidence']) || empty($demand['phase_values'])) {
            throw ValidationException::withMessages(['demand' => 'Enter documented measured/estimated demand, evidence and phase allocation before approval.']);
        }
        $this->mutate($request, $batch, function () use ($consumer, $request, $demand) {
            $consumer->update(['demand' => array_replace($demand, ['approved_by' => $request->user()->id, 'approval_reason' => $request->input('reason'), 'approved_at' => now('UTC')->toIso8601String()])]);

            return $consumer;
        }, $request->input('reason'));

        return back()->with('success', 'Documented demand and phase allocation approved.');
    }

    public function reopen(Request $request, SurveyBatch $batch)
    {
        $data = $request->validate(['revision' => 'required|integer', 'remarks' => 'required|string|max:10000']);
        DB::transaction(function () use ($request, $batch, $data) {
            $locked = SurveyBatch::lockForUpdate()->findOrFail($batch->id);
            abort_unless($locked->staged_workflow && $locked->survey_status === 'approved', 422, 'Only verified surveys can be reopened.');
            // Reopening is an operator action, but normal edit authorization deliberately locks approved data.
            abort_unless($this->access->allowsForBatch($request->user(), $locked, 'edit')
                && $this->access->visible($request->user())->whereKey($locked->id)->exists(), 403);
            $this->assertRevision($locked, (int) $data['revision']);
            $before = $locked->toArray();
            $this->snapshots->invalidate($locked);
            app(TransformerApproval::class)->clear($locked);
            $locked->update(['survey_status' => 'returned', 'status' => 'returned', 'survey_remarks' => $data['remarks'],
                'survey_verifier_id' => null, 'survey_verified_at' => null, 'entry_completed_at' => null]);
            $this->access->recordEntry($locked, $request->user());
            $locked->increment('revision');
            $this->audit->record($request->user(), 'mdb.survey_reopened', $locked, $before, $locked->toArray(), $data['remarks']);
        });

        return to_route('mdb-workflow.show', $batch)->with('success', 'Reopened for correction. Previous MDB files are outdated; submit the revised data for verification.');
    }

    public function surveyDecision(Request $request, SurveyBatch $batch)
    {
        abort_if($request->user()->hasRole('survey_data_verifier') && in_array($request->input('action'), ['flag', 'return'], true),
            403, 'Data Verifiers must correct the survey and approve it. Flagging or returning surveys is not allowed.');
        $this->access->authorize($request->user(), $batch, $request->input('action') === 'submit' ? 'submit' : 'surveyVerify');
        $data = $request->validate(['revision' => 'required|integer', 'action' => 'required|in:submit,approve,return,flag',
            'transformer_id' => 'nullable|integer|min:1', 'remarks' => 'required_if:action,return,flag|nullable|string|max:10000']);
        $decisionResult = DB::transaction(function () use ($request, $batch, $data) {
            $locked = SurveyBatch::lockForUpdate()->findOrFail($batch->id);
            abort_unless($locked->staged_workflow, 422);
            $this->access->authorize($request->user(), $locked, $data['action'] === 'submit' ? 'submit' : 'surveyVerify');
            $this->assertRevision($locked, (int) $data['revision']);
            $before = $locked->toArray();
            $approval = null;
            $approvedTransformer = null;
            if ($data['action'] === 'submit') {
                abort_unless(in_array($locked->survey_status, ['entry', 'returned'], true), 422);
                if (! $locked->transformers()->exists()) {
                    throw ValidationException::withMessages([
                        'transformer_id' => 'Save at least one transformer header and its S/E rows in PDF Data Entry before submitting for verification. Uploading PDF and GPX files alone does not create a transformer entry.',
                    ])->redirectTo(route('mdb-workflow.show', $locked));
                }
                app(EntryService::class)->assertComplete($locked);
                // Entry guides are temporary; verification starts with a clean PDF.
                PdfLine::whereIn('source_file_id', $locked->sources()->select('id'))->delete();
                $this->snapshots->invalidate($locked);
                app(TransformerApproval::class)->clear($locked);
                $this->access->recordEntry($locked, $request->user());
                $locked->update(['survey_status' => 'awaiting_verification', 'status' => 'awaiting_verification', 'entry_completed_at' => now('UTC'),
                    'survey_verifier_id' => null, 'survey_verified_at' => null]);
            } else {
                abort_unless($locked->survey_status === 'awaiting_verification', 422);
                if ($data['action'] === 'approve') {
                    $this->access->assertSourcesReady($locked);
                    $transformerId = $data['transformer_id'] ?? ($locked->transformers()->count() === 1 ? $locked->transformers()->value('id') : null);
                    if (! $transformerId) {
                        throw ValidationException::withMessages(['transformer_id' => 'Select one transformer to approve. Other transformers in this batch require their own approval.']);
                    }
                    $approvedTransformer = $locked->transformers()->findOrFail($transformerId);
                    $approvals = app(TransformerApproval::class);
                    abort_if($approvals->state($locked)['items'][$approvedTransformer->id]['approved'], 422, 'This transformer is already approved. Select a pending transformer.');
                    app(EntryService::class)->assertComplete($locked, $approvedTransformer->id);
                    app(EntryService::class)->synchronizeTransformerLocation($approvedTransformer);
                    $approvedTransformer->update(['header' => array_replace($approvedTransformer->header ?? [], ['manually_verified' => true])]);
                    $approvedTransformer->entryRows()->update(['manually_verified' => true]);
                    foreach ($approvedTransformer->entryRows()->pluck('pair_number')->unique() as $pair) {
                        app(EntryService::class)->synchronizePair($approvedTransformer, $pair);
                    }
                    $approval = $approvals->record($locked, $approvedTransformer->id, $request->user()->id, $data['remarks'] ?? null);
                    if ($approval['complete']) app(EntryService::class)->assertComplete($locked);
                }
                if ($data['action'] === 'return') {
                    $this->snapshots->invalidate($locked);
                    app(TransformerApproval::class)->clear($locked);
                }
                if ($data['action'] === 'flag') {
                    $locked->update(['survey_remarks' => $data['remarks']]);
                } elseif ($data['action'] !== 'approve' || $approval['complete']) {
                    $locked->update(['survey_status' => $data['action'] === 'approve' ? 'approved' : 'returned',
                        'status' => $data['action'] === 'approve' ? 'approved' : 'returned',
                        'survey_verifier_id' => $request->user()->id, 'survey_verified_at' => now('UTC'), 'survey_remarks' => $data['remarks'] ?? null]);
                }
            }
            $locked->increment('revision');
            $revision = $this->snapshots->capture($locked, $request->user()->id,
                $approval && ! $approval['complete'] ? $approvedTransformer->id : null);
            if ($approval) app(TransformerApproval::class)->bindRevision($locked, $approvedTransformer->id, $revision);
            VerificationDecision::create(['batch_id' => $locked->id, 'revision_id' => $revision->id,
                'decided_by' => $request->user()->id, 'decision' => $data['action'], 'comments' => $data['remarks'] ?? null,
                'validation' => ['entry_issues' => app(EntryService::class)->issues($locked)]
                    + ($approval ? ['transformer_id' => $approvedTransformer->id, 'approved_transformers' => $approval['approved'], 'total_transformers' => $approval['total']] : [])]);
            if ($data['action'] === 'approve' && $approval['complete']) {
                $locked->update(['approved_revision_id' => $revision->id]);
            }
            if ($approval) {
                $this->audit->record($request->user(), 'mdb.transformer_approved', $approvedTransformer, [],
                    ['batch_id' => $locked->id, 'transformer_id' => $approvedTransformer->id, 'code' => $approvedTransformer->code,
                        'approved_transformers' => $approval['approved'], 'total_transformers' => $approval['total']],
                    $approvedTransformer->code.': '.($data['remarks'] ?? 'Approved after PDF verification.'));
            }
            if (! $approval || $approval['complete']) {
                $this->audit->record($request->user(), 'mdb.survey_'.$data['action'], $locked, $before, $locked->toArray(), $data['remarks'] ?? null);
            }

            if ($data['action'] === 'return' || ($data['action'] === 'approve' && $approval['complete'])) {
                $this->access->changeReview($locked, null);
            }

            return ['approval' => $approval, 'transformer_code' => $approvedTransformer?->code];
        });

        $message = match ($data['action']) {
            'submit' => 'Submitted for verification. Survey data is locked until returned for correction.',
            'approve' => $decisionResult['transformer_code'].' approved. '.$decisionResult['approval']['approved'].' of '.$decisionResult['approval']['total'].' transformers approved. '
                .($decisionResult['approval']['complete'] ? 'Batch #'.$batch->id.' is fully approved.' : 'Review and approve the remaining transformers individually.')
                .' This approved transformer is available for MDB generation.',
            'return' => 'Returned for correction with comments. The operator can edit the draft again.',
            'flag' => 'Discrepancy recorded. The survey remains pending verification.',
        };
        $approvalRedirect = $data['action'] === 'approve'
            ? ($decisionResult['approval']['complete'] ? route('mdb-workflow.index', ['queue' => 'survey_verification'])
                : route('mdb-workflow.review', [$batch, 'transformer_id' => $decisionResult['approval']['next_id']]))
            : null;
        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect_url' => $approvalRedirect ?? route('mdb-workflow.index')]);
        }

        if ($approvalRedirect) {
            return redirect()->to($approvalRedirect)->with('success', $message);
        }

        return back()->with('success', $message);
    }

    public function transition(Request $request, SurveyBatch $batch)
    {
        abort_if($batch->staged_workflow, 403, 'Use Submit for Verification or the Data Verifier approval and correction actions.');
        $data = $request->validate(['revision' => 'required|integer', 'action' => 'required|in:submit,review,reject,approve,comment', 'comment' => 'required_if:action,reject,comment|nullable|string|max:10000']);
        $ability = match ($data['action']) {
            'submit' => $batch->staged_workflow ? 'edit' : 'upload', 'review' => $batch->staged_workflow ? 'process' : 'edit', default => 'verify'
        };
        $this->access->authorize($request->user(), $batch, $ability);
        DB::transaction(function () use ($data, $batch, $request) {
            $locked = SurveyBatch::lockForUpdate()->findOrFail($batch->id);
            $this->access->authorize($request->user(), $locked, match ($data['action']) {
                'submit' => $locked->staged_workflow ? 'edit' : 'upload',
                'review' => $locked->staged_workflow ? 'process' : 'edit', default => 'verify',
            });
            $this->assertRevision($locked, $data['revision']);
            $allowed = match ($data['action']) {
                'submit' => ['draft', 'returned'], 'review' => ['draft', 'submitted', 'returned'],
                'reject', 'approve' => ['awaiting_verification'],
                'comment' => ['draft', 'submitted', 'returned', 'awaiting_verification', 'approved'],
            };
            if (! in_array($locked->status, $allowed, true)) {
                throw ValidationException::withMessages(['action' => 'This transition is unavailable from the current workflow status.']);
            }
            $validation = app(NetworkValidator::class)->validate($locked);
            if (in_array($data['action'], ['submit', 'review', 'approve'], true)) {
                app(EntryService::class)->assertComplete($locked);
            }
            if ($data['action'] === 'approve' && ! $validation['valid']) {
                throw ValidationException::withMessages(['validation' => 'Resolve all critical validation errors before approval.']);
            }
            if ($data['action'] === 'submit' && (! $locked->sources()->exists() || $locked->sources()->where('status', '!=', 'ready')->exists())) {
                throw ValidationException::withMessages(['sources' => 'Upload sources and wait for successful processing before submission.']);
            }
            $revision = $this->snapshots->capture($locked, $request->user()->id);
            VerificationDecision::create(['batch_id' => $locked->id, 'revision_id' => $revision->id, 'decided_by' => $request->user()->id,
                'decision' => $data['action'], 'comments' => $data['comment'] ?? null, 'validation' => $validation]);
            $status = match ($data['action']) {
                'submit' => 'submitted', 'review' => 'awaiting_verification', 'reject' => 'returned', 'approve' => 'approved', 'comment' => $locked->status
            };
            $locked->update(['status' => $status, 'approved_revision_id' => $data['action'] === 'comment' ? $locked->approved_revision_id : ($data['action'] === 'approve' ? $revision->id : null)]);
            $this->audit->record($request->user(), 'mdb.'.$data['action'], $locked, [], ['revision_id' => $revision->id, 'status' => $status], $data['comment'] ?? null);
        });

        return back()->with('success', 'Workflow decision recorded against the immutable revision.');
    }

    public function export(Request $request, SurveyBatch $batch)
    {
        $request->validate(['revision' => 'required|integer', 'transformer_id' => 'nullable|integer', 'template_id' => 'nullable|integer',
            'survey_node_mode' => SurveyNodeMode::RULE]);
        $transformerId = $request->filled('transformer_id') ? (int) $request->input('transformer_id') : null;
        $this->access->authorize($request->user(), $batch, 'export', $transformerId);
        $this->assertRevision($batch, (int) $request->input('revision'));
        $revision = $batch->staged_workflow && $transformerId !== null
            ? app(TransformerApproval::class)->revision($batch, $transformerId) : $batch->approvedRevision;
        if ($request->filled('template_id') && (int) $request->input('template_id') !== ($this->snapshots->engineeringInputs($batch)['template']['id'] ?? null)) {
            throw ValidationException::withMessages(['template_id' => 'The template changed. Reload the page to use the current engineering settings.']);
        }
        $surveyNodeMode = $request->input('survey_node_mode') ?? SurveyNodeMode::defaultFor(
            $revision?->snapshot['transformers'] ?? [], $transformerId);
        $export = app(ExportService::class)->request($batch, $request->user(), $transformerId, $surveyNodeMode);

        return back()->with('success', $export->status === 'worker_not_configured' ? 'MDB export worker not configured. The intermediate payload is recorded; no MDB was generated.' : 'Export request recorded: '.$export->status.'.');
    }

    public function retryExport(Request $request, ExportJob $export)
    {
        $this->access->authorize($request->user(), $export->batch, 'export', $export->transformer_id);
        app(ExportService::class)->retry($export, $request->user());

        return back()->with('success', 'Export retry requested.');
    }

    public function download(Request $request, ExportJob $export)
    {
        $this->access->authorize($request->user(), $export->batch, 'export', $export->transformer_id);
        abort_unless($export->status === 'generated' && app(ExportService::class)->isCurrent($export, $export->batch), 409, 'Only the current approved transformer MDB can be downloaded.');
        app(ExportService::class)->assertApproved($export->batch, $export->transformer_id);
        app(ExportService::class)->assertGenerationInputs($export, $export->batch);
        $disk = Storage::disk($export->output_disk);
        abort_unless($export->output_path && $disk->exists($export->output_path), 404);
        abort_unless(hash_equals($export->output_sha256, hash_file('sha256', $disk->path($export->output_path))), 409, 'Output hash verification failed.');
        $this->audit->record($request->user(), 'mdb.output_downloaded', $export);
        if ($this->access->allows($request->user(), 'analyze')) {
            if (! $export->validations()->where('status', 'downloaded')->exists()) {
                ModelValidation::create(['export_job_id' => $export->id, 'recorded_by' => $request->user()->id, 'status' => 'downloaded']);
            }
        }

        return $disk->download($export->output_path, 'batch-'.$export->batch_id.'-revision-'.$export->revision->number.'.mdb', ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function analyze(Request $request, ExportJob $export)
    {
        $this->access->authorize($request->user(), $export->batch, 'analyze');
        abort_unless($export->status === 'generated' && ! $export->superseded_at, 409);
        $data = $request->validate(['status' => 'required|in:downloaded,opened,connectivity_checked,load_flow_checked,accepted,returned',
            'comments' => 'required_if:status,returned|nullable|string|max:10000', 'synergee_version' => 'required_unless:status,downloaded|nullable|string|max:60', 'evidence_json' => 'nullable|json', 'evidence' => 'nullable|array']);
        DB::transaction(function () use ($request, $export, $data) {
            $batch = SurveyBatch::lockForUpdate()->findOrFail($export->batch_id);
            $locked = ExportJob::lockForUpdate()->findOrFail($export->id);
            abort_unless($locked->status === 'generated' && app(ExportService::class)->isCurrent($locked, $batch), 409);
            $events = $locked->validations()->orderBy('id')->get();
            $lastReturnedId = $events->where('status', 'returned')->last()?->id ?? 0;
            $completed = $events->where('id', '>', $lastReturnedId)->pluck('status')->all();
            $prerequisites = match ($data['status']) {
                'opened' => ['downloaded'], 'connectivity_checked' => ['opened'], 'load_flow_checked' => ['opened', 'connectivity_checked'],
                'accepted' => ['downloaded', 'opened', 'connectivity_checked', 'load_flow_checked'], default => [],
            };
            if (array_diff($prerequisites, $completed)) {
                throw ValidationException::withMessages(['status' => 'Record the earlier SynerGEE validation steps before this result.']);
            }
            $event = ModelValidation::create(array_intersect_key($data, array_flip(['status', 'comments', 'synergee_version'])) + ['export_job_id' => $locked->id,
                'recorded_by' => $request->user()->id, 'evidence' => empty($data['evidence_json']) ? ($data['evidence'] ?? null) : json_decode($data['evidence_json'], true)]);
            $this->audit->record($request->user(), 'mdb.model_validation', $event, [], $event->toArray(), $data['comments'] ?? null);
            if ($data['status'] === 'returned') {
                $this->snapshots->invalidate($batch);
                $batch->increment('revision');
                $batch->update(['status' => 'returned']);
                if ($batch->staged_workflow) {
                    $batch->update(['survey_status' => 'returned', 'survey_remarks' => $data['comments']]);
                }
            }
        });

        return back()->with('success', 'Analysis result recorded separately from MDB generation.');
    }

    public function configuration(Request $request, Project $project)
    {
        Gate::authorize('mdb-workflow.configure');

        return view('mdb-workflow.configuration', ['project' => $project, 'configuration' => Configuration::where('project_id', $project->id)->first(), 'templates' => Template::all()]);
    }

    public function saveConfiguration(Request $request, Project $project)
    {
        Gate::authorize('mdb-workflow.configure');
        if (data_get(Configuration::where('project_id', $project->id)->first()?->settings, 'engineering.version')) {
            throw ValidationException::withMessages(['configuration' => 'Update the central Engineering Configuration module for this project.']);
        }
        $data = $request->validate(['epsg' => 'nullable|integer|between:1000,999999', 'settings_json' => 'required|json|max:262144', 'load_assumptions_json' => 'required|json|max:262144',
            'approved' => 'nullable|boolean', 'revision' => 'required|integer', 'reason' => 'required|string|min:5|max:4000',
            'entry_year_start' => 'nullable|integer|min:1800|max:9900', 'entry_height_unit' => 'nullable|in:ft,m']);
        DB::transaction(function () use ($request, $project, $data) {
            Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $config = Configuration::where('project_id', $project->id)->lockForUpdate()->first();
            if (data_get($config?->settings, 'engineering.version')) {
                throw ValidationException::withMessages(['configuration' => 'Update the central Engineering Configuration module for this project.']);
            }
            if (($config?->revision ?? 0) !== (int) $data['revision']) {
                throw ValidationException::withMessages(['revision' => 'Configuration changed. Reload before saving.']);
            }
            $old = $config?->toArray() ?? [];
            $config ??= new Configuration(['project_id' => $project->id]);
            $settings = $this->jsonObject($data['settings_json'], 'settings_json');
            validator($settings, ['entry' => 'nullable|array'])->validate();
            if ($request->has('entry_year_start')) {
                $settings['entry']['two_digit_year_start'] = isset($data['entry_year_start']) ? (int) $data['entry_year_start'] : null;
            }
            if ($request->has('entry_height_unit')) {
                $settings['entry']['pole_height_unit'] = $data['entry_height_unit'] ?? null;
            }
            validator($settings, ['entry' => 'nullable|array', 'entry.two_digit_year_start' => 'nullable|integer|min:1800|max:9900', 'entry.pole_height_unit' => 'nullable|in:ft,m'])->validate();
            $config->fill(['epsg' => $data['epsg'] ?? null, 'settings' => $settings,
                'load_assumptions' => $this->jsonObject($data['load_assumptions_json'], 'load_assumptions_json'), 'revision' => ($config->revision ?? 0) + 1,
                'approved_by' => $request->boolean('approved') ? $request->user()->id : null, 'approved_at' => $request->boolean('approved') ? now('UTC') : null])->save();
            $this->audit->record($request->user(), 'mdb.configuration_changed', $config, $old, $config->toArray(), $data['reason']);
        });

        return back()->with('success', 'Project settings saved. Download fresh JSON to use the new settings.');
    }

    public function storeTemplate(Request $request)
    {
        Gate::authorize('mdb-workflow.configure');
        $data = $request->validate(['template_file' => 'required|file|max:102400', 'code' => 'required|string|max:100', 'version' => 'required|string|max:60',
            'synergee_version' => 'required|string|max:60', 'metadata_json' => 'required|json|max:262144', 'approved' => 'nullable|boolean']);
        $file = $request->file('template_file');
        $handle = fopen($file->getRealPath(), 'rb');
        $magic = fread($handle, 24);
        fclose($handle);
        if (strtolower($file->getClientOriginalExtension()) !== 'mdb' || ! str_contains($magic, 'Standard Jet DB')) {
            throw ValidationException::withMessages(['template_file' => 'An actual Microsoft Access Jet MDB template is required.']);
        }
        $metadata = $this->jsonObject($data['metadata_json'], 'metadata_json');
        $metadata = $this->validatedTemplateMetadata($metadata, 'metadata_json');
        if (Template::where('code', $data['code'])->where('version', $data['version'])->exists()) {
            throw ValidationException::withMessages(['version' => 'This template code/version already exists. Register a new version.']);
        }
        $path = 'mdb-workflow/templates/'.Str::uuid().'.mdb';
        $file->storeAs(dirname($path), basename($path), 'local');
        DB::transaction(function () use ($data, $file, $path, $metadata, $request) {
            $template = Template::create(array_intersect_key($data, array_flip(['code', 'version', 'synergee_version'])) + ['disk' => 'local', 'path' => $path,
                'sha256' => hash_file('sha256', $file->getRealPath()), 'metadata' => $metadata, 'active' => $request->boolean('approved'),
                'approved_by' => $request->boolean('approved') ? $request->user()->id : null, 'approved_at' => $request->boolean('approved') ? now('UTC') : null]);
            $this->audit->record($request->user(), 'mdb.template_registered', $template, [], $template->toArray());
        });

        return back()->with('success', 'Template registered. Worker will verify cleanliness, schema and hash before export.');
    }

    public function reviseTemplate(Request $request, Template $template)
    {
        Gate::authorize('mdb-workflow.configure');
        $data = $request->validate([
            'version' => 'required|string|max:60',
            'metadata_json' => 'required|json|max:262144',
            'reason' => 'required|string|min:5|max:4000',
            'approved' => 'required|accepted',
        ]);
        abort_unless($template->active && $template->approved_by && $template->approved_at, 422,
            'Only an active, approved clean template can be used as the source for a reviewed version.');
        if (Template::where('code', $template->code)->where('version', $data['version'])->exists()) {
            throw ValidationException::withMessages(['version' => 'This template code/version already exists. Choose a new version label.']);
        }
        $metadata = $this->validatedTemplateMetadata($this->jsonObject($data['metadata_json'], 'metadata_json'), 'metadata_json');
        $disk = Storage::disk($template->disk);
        if (! $disk->exists($template->path)) {
            throw ValidationException::withMessages(['template' => 'The source MDB template file is missing. Register a retrievable clean MDB before creating a reviewed version.']);
        }
        $bytes = $disk->get($template->path);
        if (! hash_equals((string) $template->sha256, hash('sha256', $bytes))) {
            throw ValidationException::withMessages(['template' => 'The source MDB no longer matches its registered SHA-256. Register a verified clean MDB before creating a reviewed version.']);
        }

        $path = 'mdb-workflow/templates/'.Str::uuid().'.mdb';
        $newDisk = Storage::disk($template->disk);
        if (! $newDisk->put($path, $bytes)) {
            throw ValidationException::withMessages(['template' => 'The source MDB could not be copied to create a new template version.']);
        }
        try {
            DB::transaction(function () use ($request, $template, $data, $metadata, $path) {
                $newTemplate = Template::create([
                    'code' => $template->code,
                    'version' => $data['version'],
                    'disk' => $template->disk,
                    'path' => $path,
                    'sha256' => $template->sha256,
                    'synergee_version' => $template->synergee_version,
                    'metadata' => $metadata,
                    'active' => true,
                    'approved_by' => $request->user()->id,
                    'approved_at' => now('UTC'),
                ]);
                $this->audit->record($request->user(), 'mdb.template_version_registered', $newTemplate,
                    ['source_template_id' => $template->id], $newTemplate->toArray(), $data['reason']);
            });
        } catch (\Throwable $exception) {
            $newDisk->delete($path);
            throw $exception;
        }

        return back()->with('success', 'Reviewed template version created from the unchanged MDB file. Select the new version in Engineering Configuration, save the project configuration, then download fresh JSON.');
    }

    private function validatedTemplateMetadata(array $metadata, string $field): array
    {
        $references = $metadata['equipment_references'] ?? null;
        if (! is_array($references)) {
            throw ValidationException::withMessages([$field => 'Add equipment_references with conductor, transformer and configuration ID lists.']);
        }
        foreach (['conductors', 'transformers', 'configurations'] as $library) {
            $values = $references[$library] ?? null;
            if (! is_array($values) || ! array_is_list($values) || $values === []) {
                throw ValidationException::withMessages([$field => 'The equipment_references.'.$library.' list must contain the exact reviewed IDs from the SynerGEE template.']);
            }
            foreach ($values as $value) {
                if (! is_string($value) || trim($value) === '' || strlen($value) > 200) {
                    throw ValidationException::withMessages([$field => 'Every equipment reference must be a nonempty text ID of at most 200 characters.']);
                }
            }
            if (count(array_unique($values, SORT_STRING)) !== count($values)) {
                throw ValidationException::withMessages([$field => 'Remove duplicate IDs from the equipment_references.'.$library.' list.']);
            }
        }
        if (isset($metadata['permitted_static_tables']) && ! is_array($metadata['permitted_static_tables'])) {
            throw ValidationException::withMessages([$field => 'permitted_static_tables must be a JSON array.']);
        }

        return $metadata;
    }

    private function mutate(Request $request, SurveyBatch $batch, callable $operation, ?string $reason = null): void
    {
        $request->validate(['revision' => 'required|integer']);
        DB::transaction(function () use ($request, $batch, $operation, $reason) {
            $locked = SurveyBatch::lockForUpdate()->findOrFail($batch->id);
            if ($locked->staged_workflow) {
                $elevationRoute = $request->routeIs('mdb-workflow.transformers.starting-elevation');
                $entryRoute = ! $elevationRoute && $request->routeIs('mdb-workflow.transformers.*', 'mdb-workflow.pages.*');
                $sourceRoute = $request->routeIs('mdb-workflow.sources.*');
                $kmzWaypointRoute = $request->routeIs('mdb-workflow.kmz-waypoints.store');
                $ability = $elevationRoute ? 'verify' : ($kmzWaypointRoute ? 'surveyVerify' : ($entryRoute ? 'edit' : ($sourceRoute ? 'upload' : 'process')));
                $this->access->authorize($request->user(), $locked, $ability);
                if ($entryRoute) {
                    $this->access->recordEntry($locked, $request->user());
                }
            }
            $this->assertRevision($locked, (int) $request->input('revision'));
            // SourceService already records upload identity/hash; do not duplicate it with a batch snapshot.
            $sourceUpload = $request->routeIs('mdb-workflow.sources.store');
            $old = $sourceUpload ? [] : $this->snapshots->snapshot($locked);
            $this->snapshots->invalidate($locked);
            $result = $operation($locked);
            if ($locked->staged_workflow) app(TransformerApproval::class)->pruneInvalid($locked);
            $locked->increment('revision');
            if (! $sourceUpload) {
                $this->audit->record($request->user(), 'mdb.data_edited', $result ?? $locked, $old, $this->snapshots->snapshot($locked), $reason);
            }
        });
    }

    private function assertRevision(SurveyBatch $batch, int $revision): void
    {
        if ($batch->revision !== $revision) {
            throw ValidationException::withMessages(['revision' => 'This batch changed. Reload before saving.']);
        }
    }

    private function sanitizeJson(array $data): array
    {
        // Bound user-supplied provenance/settings without interpreting handwriting.
        if (strlen(json_encode($data, JSON_THROW_ON_ERROR)) > 256 * 1024) {
            throw ValidationException::withMessages(['data' => 'Structured entry exceeds 256 KB.']);
        }

        return $data;
    }

    private function jsonObject(string $value, string $field): array
    {
        $decoded = json_decode($value, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw ValidationException::withMessages([$field => 'Enter a JSON object.']);
        }

        return $this->sanitizeJson($decoded);
    }

    private function references(Request $request, bool $importedKmzOnly = false): array
    {
        $user = $request->user();
        $canSelectAnyFeeder = $user->hasAnyRole(['super_admin', 'project_manager', 'survey_data_entry_operator']);
        $teamsQuery = SurveyTeam::where('status', 'active');
        if (! $canSelectAnyFeeder) {
            $teamsQuery->whereHas('members', fn ($q) => $q->where('users.id', $user->id));
        }
        $visibleProjects = $canSelectAnyFeeder ? null : $this->access->visible($user)->select('project_id')->distinct();
        $teams = $teamsQuery->orderBy('name')->get();
        $teamIds = $teams->modelKeys();
        $projectIds = $teams->pluck('project_id')->merge($visibleProjects ? $visibleProjects->pluck('project_id') : [])->unique();
        $activeTeamAllocation = fn ($query) => $query->whereIn('survey_team_id', $teamIds)->where('status', 'active')
            ->whereDate('start_date', '<=', today())->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', today()));
        $feedersQuery = Feeder::active()->when($visibleProjects, fn ($q) => $q->whereIn('project_id', $projectIds))
            ->when($importedKmzOnly, fn ($q) => $q->eligibleForBatch())
            ->with(['assignments' => $activeTeamAllocation]);
        if (! $canSelectAnyFeeder) {
            $feedersQuery->whereHas('assignments', $activeTeamAllocation);
        }
        $feeders = $feedersQuery->orderBy('feeder_name')->get();

        return ['projects' => Project::where('status', 'active')->when($visibleProjects, fn ($q) => $q->whereIn('id', $projectIds))->orderBy('name')->get(),
            'feeders' => $feeders, 'teams' => $teams];
    }
}
