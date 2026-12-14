@php
    $approvedTransformers = $batch->approvedRevision?->snapshot['transformers'] ?? [];
    $mode = \App\Services\Mdb\SurveyNodeMode::class;
    $scope = $surveyScope ?? null;
    $defaultMode = $surveyDefaultMode ?? $mode::defaultFor($approvedTransformers, $scope);
    $customerScopes = array_values(array_map('strval', array_column(array_filter($approvedTransformers,
        fn ($transformer) => $mode::defaultFor([$transformer]) === $mode::CUSTOMERS), 'id')));
@endphp
<label>Survey type
    <select name="survey_node_mode" @if(!isset($surveyDefaultMode)) data-customer-scopes="{{ json_encode($customerScopes, JSON_THROW_ON_ERROR) }}" @endif required>
        <option value="poles" @selected(old('survey_node_mode', $defaultMode) === 'poles')>Type 2 · Pole waypoints with customer counts</option>
        <option value="customer_waypoints" @selected(old('survey_node_mode', $defaultMode) === 'customer_waypoints')>Type 1 · Pole and customer waypoints</option>
    </select>
</label>
@once
    @push('scripts')
        <script>
            document.querySelectorAll('select[data-customer-scopes]').forEach((mode) => {
                const scope = mode.form.elements.namedItem('transformer_id');
                if (!(scope instanceof HTMLSelectElement)) return;

                const customerScopes = JSON.parse(mode.dataset.customerScopes);
                scope.addEventListener('change', () => {
                    const hasCustomerWaypoints = scope.value === ''
                        ? customerScopes.length > 0
                        : customerScopes.includes(scope.value);
                    mode.value = hasCustomerWaypoints ? 'customer_waypoints' : 'poles';
                });
            });
        </script>
    @endpush
@endonce
