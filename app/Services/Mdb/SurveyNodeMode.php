<?php

namespace App\Services\Mdb;

use Illuminate\Validation\ValidationException;

class SurveyNodeMode
{
    public const POLES = 'poles';

    public const CUSTOMERS = 'customer_waypoints';

    public const RULE = 'nullable|in:poles,customer_waypoints';

    public static function defaultFor(array $transformers, ?int $transformerId = null): string
    {
        foreach ($transformers as $transformer) {
            if (($transformerId === null || (int) $transformer['id'] === $transformerId)
                && ! empty($transformer['service_cables'])) {
                return self::CUSTOMERS;
            }
        }

        return self::POLES;
    }

    public static function connections(array $section, array $transformer, string $label, ?string $mode): array
    {
        $plan = (new ConsumerPhaseConnections)->build($section, $transformer['entry_rows'] ?? [], $transformer['pv_records'] ?? [], $label, $mode !== null);
        if ($mode !== self::CUSTOMERS) {
            return $plan;
        }

        $customers = [];
        foreach ($plan as $connection) {
            if ($connection['kind'] === 'pv') {
                $customers[] = $connection;
                continue;
            }
            $cable = app(ServiceCableService::class)->forConnection($section, $connection);
            if (! $cable) {
                throw ValidationException::withMessages(['export' => $label.': link a surveyed customer waypoint to '.strtoupper($connection['category']).' customer '.($connection['consumer_number'] ?? 'at this pole').'.']);
            }
            $id = $cable['composite_identifier'];
            if (! isset($customers[$id])) {
                // Keep the physical customer suffix when merging a three-phase connection.
                $customers[$id] = $connection + ['cable' => $cable, 'phase_legs' => []];
            }
            $phase = $connection['phase'];
            $customers[$id]['phase_legs'][$phase] = ($customers[$id]['phase_legs'][$phase] ?? 0) + 1;
            $customers[$id]['phase'] = implode('', array_intersect(['R', 'Y', 'B'], array_keys($customers[$id]['phase_legs'])));
        }

        foreach ($section['service_cables'] ?? [] as $cable) {
            // PV observations use the separate generator mapping.
            if ($cable['category'] === 'pv') {
                continue;
            }
            $id = $cable['composite_identifier'];
            if (! isset($customers[$id])) {
                throw ValidationException::withMessages(['export' => $label.': customer waypoint '.$id.' has no matching customer count.']);
            }
            if (! empty($cable['phase_exception'])) {
                if ($error = app(ServiceCableService::class)->phaseError($cable, str_split($customers[$id]['phase']))) {
                    throw ValidationException::withMessages(['export' => $label.': '.$error]);
                }
                if ($customers[$id]['phase'] !== $cable['phase']) {
                    throw ValidationException::withMessages(['export' => $label.': supply exception phases differ from the generated connection.']);
                }
            } elseif (! in_array($cable['category'], EntryLookups::SINGLE_PHASE_CONSUMERS, true) && $customers[$id]['phase'] !== 'RYB') {
                throw ValidationException::withMessages(['export' => $label.': three-phase customer waypoint '.$id.' requires all three pole phases.']);
            }
        }

        return array_values($customers);
    }
}
