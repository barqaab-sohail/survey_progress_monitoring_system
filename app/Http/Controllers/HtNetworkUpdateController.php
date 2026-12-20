<?php

namespace App\Http\Controllers;

use App\Models\Feeder;
use App\Models\HtNetworkUpdate;
use App\Models\Mdb\SurveyBatch;
use App\Models\TransformerKmzImport;
use App\Models\User;
use App\Services\AuditService;
use App\Services\HtKmzService;
use App\Services\HtNetworkWorkflow;
use App\Services\HtUpdateSources;
use App\Services\Mdb\WorkflowAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class HtNetworkUpdateController extends Controller
{
    private function formData(Request $request, ?HtNetworkUpdate $update = null): array
    {
        $this->authorizeEdit($request, $update);
        $access = app(\App\Services\FieldSurveyAccess::class);
        $manager = $request->user()->hasAnyRole(['super_admin', 'project_manager']);
        $accessibleFeeders = ($manager ? Feeder::active()->whereHas('project', fn ($q) => $q->where('status', 'active')) : $access->feeders($request->user()))->orderBy('feeder_code')->get();
        $imports = TransformerKmzImport::whereIn('feeder_id', $accessibleFeeders->modelKeys())
            ->where('status', 'completed')->latest('id')->get(['feeder_id', 'stored_path'])->unique('feeder_id')->keyBy('feeder_id');
        $disk = Storage::disk('local');
        $availableImports = $imports->filter(fn (TransformerKmzImport $import) =>
            $import->stored_path && is_file($disk->path($import->stored_path)));
        $feeders = $accessibleFeeders->filter(fn (Feeder $feeder) => $availableImports->has($feeder->id))->values();
        $teams = ($manager ? \App\Models\SurveyTeam::where('status', 'active') : $access->teams($request->user()))->get();
        $feederId = $update?->feeder_id ?? $request->integer('feeder_id');
        $selected = $accessibleFeeders->firstWhere('id', $feederId);
        $selectionMessage = $feederId && ! $selected
            ? 'This feeder is unavailable to your account.' : null;
        $network = ['baseline_sha256' => null, 'features' => []];
        if ($selected) {
            try {
                $network = app(HtKmzService::class)->network($selected->id);
                $selectionMessage = match (true) {
                    ! $network['baseline_sha256'] => 'This feeder has no completed KMZ import. Import its client HT KMZ to load connections.',
                    $network['features'] === [] => 'The imported KMZ contains no usable 11 kV HT connections for this feeder.',
                    default => null,
                };
            } catch (HttpExceptionInterface $error) {
                if ($error->getStatusCode() !== 422) {
                    throw $error;
                }
                $selectionMessage = $error->getMessage();
            }
        }
        if ($selectionMessage && ! $request->isMethodSafe()) {
            throw ValidationException::withMessages(['feeder_id' => $selectionMessage]);
        }
        $batches = $selected ? $this->visibleBatches($request->user(), $selected->id)->latest('survey_date')->latest('id')->get(['id', 'survey_date']) : collect();

        return compact('update', 'feeders', 'teams', 'selected', 'network', 'selectionMessage', 'batches');
    }

    private function authorizeEdit(Request $request, ?HtNetworkUpdate $update): void
    {
        abort_unless(app(HtNetworkWorkflow::class)->canCreateWeb($request->user()), 403);
        if ($update) {
            $this->visible($request, $update);
            abort_unless(($update->collected_by === $request->user()->id || $request->user()->hasRole('super_admin')) && $update->status !== 'verified', 403);
        }
    }

    private function visibleBatches(User $user, int $feederId): Builder
    {
        $access = app(WorkflowAccess::class);

        return $access->visible($user)->where('feeder_id', $feederId)
            ->when(! $access->allows($user, 'view'), fn (Builder $query) => $query->whereRaw('1 = 0'));
    }

    public function create(Request $request)
    {
        return view('ht-updates.form', $this->formData($request));
    }

    public function edit(Request $request, HtNetworkUpdate $update)
    {
        return view('ht-updates.form', $this->formData($request, $update));
    }

    public function store(Request $request, ?HtNetworkUpdate $update = null)
    {
        $form = $this->formData($request, $update);
        $attachments = $request->validate([
            'survey_pdf' => ['nullable', 'file', 'extensions:pdf', 'max:'.((int) config('mdb_workflow.max_pdf_mb', 100) * 1024)],
            'gps_gpx' => ['nullable', 'file', 'extensions:gpx', 'max:10240'],
            'survey_batch_id' => ['nullable', 'integer', 'min:1'],
            'entry_action' => ['nullable', 'in:draft,next,submit'],
            'route_row' => ['nullable', 'integer', 'min:0', 'max:199'],
        ]);
        $action = $attachments['entry_action'] ?? 'submit';
        $draft = $action !== 'submit';
        $activeRow = (int) ($attachments['route_row'] ?? 0);
        if (isset($attachments['survey_batch_id']) && ! $form['batches']->contains('id', (int) $attachments['survey_batch_id'])) {
            throw ValidationException::withMessages(['survey_batch_id' => 'Choose an accessible LT survey batch for this feeder.']);
        }
        $sourceService = app(HtUpdateSources::class);
        $previousSources = $update?->payload['source_files'] ?? [];
        if ($request->hasFile('survey_pdf')) {
            $sourceService->validatePdf($request->file('survey_pdf'));
        }
        $workflow = app(HtNetworkWorkflow::class);
        $nodes = $request->input('nodes');
        $feature = collect($form['network']['features'])->firstWhere('id', $request->input('upstream_feature_id'));
        if ($feature && is_array($nodes[0] ?? null)) {
            $nodes[0] = $workflow->resolveStart($nodes[0], $feature, $form['network']['features']);
        }
        $gpxContents = $sourceService->gpxContents($request->file('gps_gpx'), $previousSources['gpx'] ?? null);
        if ($gpxContents !== null && is_array($nodes)) {
            $nodes = $sourceService->applyCoordinates($nodes, $sourceService->matches($gpxContents));
        }
        $request->merge(['nodes' => $nodes]);
        $data = $request->validate([
            'client_uuid' => 'required|uuid', 'base_revision' => 'required|integer|min:0',
            'feeder_id' => 'required|integer', 'survey_team_id' => 'required|integer',
            'transformer_code' => 'required|string|max:100', 'kind' => 'required|in:missing_transformer,ht_extension',
            'upstream_feature_id' => 'required|string|max:200', 'baseline_sha256' => 'required|string|size:64',
            'capacity_kva' => ['nullable', 'numeric', \Illuminate\Validation\Rule::in(\App\Services\Mdb\ApprovedWarehouse::capacities())],
            'make' => 'nullable|string|max:200', 'location' => 'nullable|string|max:500',
            'mounting' => 'nullable|in:S.Pole,D.Pole,Pad', 'phase' => 'nullable|in:R,Y,B,R-Y,Y-B,R-B,R-Y-B',
            'observed_on' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'remarks' => 'nullable|string|max:4000',
            'nodes' => 'required|array|list|min:2|max:200',
            'nodes.*' => 'array:waypoint,latitude,longitude,pole_type,pole_height,conductor_r,conductor_y,conductor_b',
            'nodes.*.waypoint' => ($draft ? 'nullable' : 'required').'|string|max:100'.($request->input('kind') === 'ht_extension' ? '|distinct' : ''),
            'nodes.*.latitude' => 'nullable|numeric|between:-90,90|required_with:nodes.*.longitude',
            'nodes.*.longitude' => 'nullable|numeric|between:-180,180|required_with:nodes.*.latitude',
            'nodes.*.pole_type' => 'nullable|string|max:100', 'nodes.*.pole_height' => 'nullable|numeric|min:0|max:1000',
            'nodes.*.conductor_r' => 'nullable|string|max:100', 'nodes.*.conductor_y' => 'nullable|string|max:100', 'nodes.*.conductor_b' => 'nullable|string|max:100',
            'photos' => 'nullable|array|max:3', 'photos.*' => 'file|mimes:jpg,jpeg,png|max:1024',
        ], [
            'nodes.*.waypoint.required' => 'Enter the waypoint name for route row #:position.',
        ], [
            'nodes.*.latitude' => 'route latitude',
            'nodes.*.longitude' => 'route longitude',
        ]);
        if ($action === 'next' && blank($data['nodes'][$activeRow]['waypoint'] ?? null)) {
            throw ValidationException::withMessages(['nodes.'.$activeRow.'.waypoint' => 'Enter the waypoint name for this route point before adding the next one.']);
        }
        abort_if($update && ($update->client_uuid !== $data['client_uuid'] || $update->feeder_id !== (int) $data['feeder_id']), 409, 'Keep the original HT update identity and feeder.');
        abort_unless($form['feeders']->contains('id', (int) $data['feeder_id']), 403);
        $data += array_fill_keys(['capacity_kva', 'make', 'location', 'mounting', 'phase', 'observed_on', 'remarks'], null);
        $data['upstream_reference'] = $feature['label'] ?? $data['upstream_feature_id'];
        $data['photos'] = $update?->payload['photos'] ?? [];
        foreach ($request->file('photos', []) as $photo) $data['photos'][] = base64_encode($photo->get());
        if (count($data['photos']) > 3) throw \Illuminate\Validation\ValidationException::withMessages(['photos' => 'A maximum of three photographs is allowed, including existing photographs.']);
        if (array_key_exists('survey_batch_id', $attachments)) {
            $data['survey_batch_id'] = isset($attachments['survey_batch_id']) ? (int) $attachments['survey_batch_id'] : null;
        }
        $uploaded = [];
        try {
            foreach (['pdf' => 'survey_pdf', 'gpx' => 'gps_gpx'] as $kind => $field) {
                if ($file = $request->file($field)) {
                    $uploaded[$kind] = $sourceService->store($file, $kind);
                }
            }
            if ($uploaded) {
                $data['source_files'] = array_replace($previousSources, $uploaded);
            }
            $saved = $workflow->syncWeb($request->user(), $data, $draft);
        } catch (Throwable $error) {
            $sourceService->delete($uploaded);
            if (! $error instanceof HttpExceptionInterface || $error->getStatusCode() !== 409) {
                throw $error;
            }
            $request->session()->flashInput($request->except(['photos', 'survey_pdf', 'gps_gpx', '_token']));
            $errors = new \Illuminate\Support\ViewErrorBag;
            $errors->put('default', new \Illuminate\Support\MessageBag([
                'base_revision' => 'This HT update changed or is already verified. Your entered values are shown below. Reload the latest HT update before applying corrections.',
            ]));
            return response()->view('ht-updates.form', array_merge($form, compact('errors')), 409);
        }
        $sourceService->delete(array_intersect_key($previousSources, $uploaded));

        if ($draft) {
            $lastRow = count($saved->payload['nodes']) - 1;
            $nextRow = min($activeRow + ($action === 'next' ? 1 : 0), $lastRow);
            $addPole = $action === 'next' && $data['kind'] === 'ht_extension' && $nextRow === $lastRow
                && $activeRow < $lastRow && $lastRow < 199;

            return redirect()->route('ht-updates.edit', [$saved, 'route_row' => $nextRow, 'add_pole' => $addPole ? 1 : null], 303)
                ->with('success', 'HT route draft saved.');
        }

        return redirect()->route('ht-updates.show', $saved)->with('success', 'HT network update submitted for HT verification. LT entry becomes available after HT approval.');
    }

    public function previewGpx(Request $request, ?HtNetworkUpdate $update = null): JsonResponse
    {
        $this->authorizeEdit($request, $update);
        $request->validate(['gps_gpx' => ['nullable', 'file', 'extensions:gpx', 'max:10240']]);
        $sources = app(HtUpdateSources::class);
        $contents = $sources->gpxContents($request->file('gps_gpx'), $update?->payload['source_files']['gpx'] ?? null);
        if ($contents === null) {
            throw ValidationException::withMessages(['gps_gpx' => 'Choose a GPX file to match the route waypoints.']);
        }

        return response()->json(['matches' => $sources->matches($contents)], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function index(Request $request, HtNetworkWorkflow $workflow)
    {
        $updates = $workflow->visible($request->user())->with(['feeder', 'collector'])->latest()->paginate(40);

        return view('ht-updates.index', compact('updates'));
    }

    public function destroy(Request $request, HtNetworkUpdate $update)
    {
        abort_unless($request->user()->hasRole('super_admin'), 403);
        $this->visible($request, $update);
        $data = $request->validate(['revision' => 'required|integer|min:1']);
        $sources = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $update, $data) {
            \App\Models\Feeder::whereKey($update->feeder_id)->lockForUpdate()->firstOrFail();
            $locked = HtNetworkUpdate::whereKey($update->id)->lockForUpdate()->firstOrFail();
            if ($locked->revision !== (int) $data['revision']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['ht_update' => 'This HT update changed. Refresh the list before deleting it.']);
            }
            if ($locked->status === 'verified' || $locked->transformer_id) {
                throw \Illuminate\Validation\ValidationException::withMessages(['ht_update' => 'Approved HT updates cannot be deleted because they form part of the feeder network.']);
            }
            $linked = \App\Models\FieldSurvey::withTrashed()->where('feeder_id', $locked->feeder_id)->get(['ht_network_update_id', 'transformer_code'])
                ->contains(fn ($survey) => $survey->ht_network_update_id === $locked->id
                    || \App\Support\FieldTransformerIdentity::key($survey->transformer_code) === $locked->transformer_key);
            if ($linked) {
                throw \Illuminate\Validation\ValidationException::withMessages(['ht_update' => 'This HT update has linked LT survey work and cannot be deleted.']);
            }
            app(AuditService::class)->record($request->user(), 'ht_update.deleted', $locked, $locked->summary());
            $locked->delete();

            return $locked->payload['source_files'] ?? [];
        });
        app(HtUpdateSources::class)->delete($sources);

        return redirect()->route('ht-updates.index')->with('success', 'HT network update deleted.');
    }

    private function visible(Request $request, HtNetworkUpdate $update): void
    {
        abort_unless(app(HtNetworkWorkflow::class)->visible($request->user())->whereKey($update->id)->exists(), 404);
    }

    public function show(Request $request, HtNetworkUpdate $update)
    {
        $this->visible($request, $update);
        $network = app(HtKmzService::class)->network($update->feeder_id);
        $batchId = $update->payload['survey_batch_id'] ?? null;
        $surveyBatch = $batchId ? $this->visibleBatches($request->user(), $update->feeder_id)->find($batchId) : null;

        return view('ht-updates.show', compact('update', 'network', 'surveyBatch'));
    }

    public function review(Request $request, HtNetworkUpdate $update, HtNetworkWorkflow $workflow)
    {
        $this->visible($request, $update);
        abort_unless($request->user()->hasAnyRole(['super_admin', 'project_manager']), 403);
        abort_if($update->collected_by === $request->user()->id && ! $request->user()->hasRole('super_admin'), 403, 'Only a Super Admin can verify their own HT update.');
        $data = $request->validate(['revision' => 'required|integer', 'decision' => 'required|in:verified,returned',
            'review_note' => 'required|string|max:4000', 'existing_transformer_id' => 'nullable|integer',
            'connection_confirmed' => 'exclude_unless:decision,verified|required|accepted',
            'nodes' => 'required_if:decision,verified|array', 'nodes.*.latitude' => 'required_if:decision,verified|nullable|numeric|between:-90,90',
            'nodes.*.longitude' => 'required_if:decision,verified|nullable|numeric|between:-180,180'], [
                'nodes.*.latitude.required_if' => 'Latitude is missing for route row #:position. Edit the HT update to complete its coordinates.',
                'nodes.*.longitude.required_if' => 'Longitude is missing for route row #:position. Edit the HT update to complete its coordinates.',
            ]);
        $workflow->review($request->user(), $update, $data);

        return back()->with('success', 'HT Network Update '.$data['decision'].'. Linked LT observations are retained.');
    }

    public function resolveGpx(Request $request, HtNetworkUpdate $update)
    {
        $this->visible($request, $update);
        abort_unless($request->user()->hasAnyRole(['super_admin', 'project_manager']), 403);
        $request->validate(['gpx' => 'nullable|file|extensions:gpx|max:10240', 'revision' => 'required|integer']);
        abort_unless($update->revision === $request->integer('revision') && $update->status === 'pending', 409, 'The HT update changed. Reload the review.');
        $sources = app(HtUpdateSources::class);
        $contents = $sources->gpxContents($request->file('gpx'), $update->payload['source_files']['gpx'] ?? null);
        if ($contents === null) {
            throw ValidationException::withMessages(['gpx' => 'Choose a GPX file to match the route waypoints.']);
        }
        $nodes = $sources->applyCoordinates($update->payload['nodes'], $sources->matches($contents), replace: true);

        // Preview only: approval explicitly commits these coordinates with an audit note.
        return redirect()->route('ht-updates.show', $update)->withInput(['nodes' => $nodes, 'revision' => $request->integer('revision')])->with('success', 'Exact GPX waypoint matches filled for review. Check every coordinate and confirm the actual upstream connection before verification.');
    }

    public function source(Request $request, HtNetworkUpdate $update, string $kind)
    {
        $this->visible($request, $update);
        $source = $update->payload['source_files'][$kind] ?? null;
        $disk = Storage::disk('local');
        abort_unless($source && $disk->exists($source['path']), 404);

        return response()->download($disk->path($source['path']), $source['name'], [
            'Content-Type' => $kind === 'pdf' ? 'application/pdf' : 'application/gpx+xml',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $kind === 'pdf' ? 'inline' : 'attachment');
    }

    public function photo(Request $request, HtNetworkUpdate $update, int $index)
    {
        $this->visible($request, $update);
        $photo = $update->payload['photos'][$index] ?? null;
        abort_unless($photo, 404);
        $bytes = base64_decode($photo, true);
        $mime = @getimagesizefromstring($bytes)['mime'] ?? 'application/octet-stream';

        return response($bytes, 200, ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function export(Request $request, Feeder $feeder, HtKmzService $kmz)
    {
        abort_unless($request->user()->hasAnyRole(['super_admin', 'project_manager']), 403);
        $path = $kmz->export($feeder);
        app(AuditService::class)->record($request->user(), 'ht_network.kmz_exported', $feeder, [], ['sha256' => hash_file('sha256', $path)]);

        return response()->download($path, 'HT_'.$feeder->feeder_code.'_verified_'.now()->format('Ymd_His').'.kmz', ['Content-Type' => 'application/vnd.google-earth.kmz', 'Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
    }
}
