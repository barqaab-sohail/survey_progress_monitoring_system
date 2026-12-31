<details class="mdb-review-access">
    <summary>Review access</summary>
    <p>
        @if($holder)
            {{ $holder['pending'] ? 'Reserved for' : 'Reviewing' }} <strong>{{ $holder['name'] }}</strong>
        @else
            No active review or reservation
        @endif
    </p>
    <form method="POST" action="{{ route('mdb-workflow.review.access', $batch) }}"
          data-mdb-confirm="Transfer Batch #{{ $batch->id }} to the selected verifier? The current verifier will lose access.">
        @csrf
        <input type="hidden" name="action" value="transfer">
        <input type="hidden" name="holder_id" value="{{ $holder['id'] ?? 0 }}">
        <label>New Data Verifier
            <select name="verifier_id" class="form-select" required>
                <option value="">Select verifier</option>
                @foreach($reviewers as $reviewer)
                    @if($reviewer->id !== ($holder['id'] ?? null) && app(\App\Services\Mdb\WorkflowAccess::class)->eligibleVerifier($reviewer, $batch))
                        <option value="{{ $reviewer->id }}">{{ $reviewer->name }} ({{ $reviewer->email }})</option>
                    @endif
                @endforeach
            </select>
        </label>
        <button class="btn btn-sm btn-primary">Transfer review</button>
    </form>
    <form method="POST" action="{{ route('mdb-workflow.review.access', $batch) }}"
          data-mdb-confirm="Release Batch #{{ $batch->id }} for the next available verifier and open it as Super Admin?">
        @csrf
        <input type="hidden" name="action" value="release">
        <input type="hidden" name="holder_id" value="{{ $holder['id'] ?? 0 }}">
        <button class="btn btn-sm btn-light">Release and open</button>
    </form>
</details>
