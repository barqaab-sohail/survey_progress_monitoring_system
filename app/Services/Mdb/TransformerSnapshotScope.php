<?php

namespace App\Services\Mdb;

use Illuminate\Validation\ValidationException;

/** Copy only a selected transformer's dependency closure; never change frozen observations. */
class TransformerSnapshotScope
{
    public function select(array $snapshot, int $transformerId): array
    {
        $selected = array_values(array_filter($snapshot['transformers'] ?? [], fn ($t) => (int) $t['id'] === $transformerId));
        if (count($selected) !== 1) {
            throw ValidationException::withMessages(['file' => 'Choose a transformer from this verified survey.']);
        }
        $snapshot['transformers'] = $selected;
        $transformer = $selected[0];
        $points = $snapshot['waypoints'] ?? [];
        $pointIds = $sourceIds = $inputIds = [];
        $networks = $snapshot['configuration']['settings']['mapping']['networks'] ?? [];
        $network = $networks[$transformer['code']] ?? [];
        if (isset($snapshot['configuration']['settings']['mapping']['networks'])) {
            $snapshot['configuration']['settings']['mapping']['networks'] = array_intersect_key($networks, [$transformer['code'] => true]);
        }
        $references = function (array $data) use (&$references, &$pointIds, &$sourceIds, &$inputIds): void {
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $references($value);
                } elseif ($value !== null && is_numeric($value)) {
                    if (in_array($key, ['source_waypoint_id', 'start_waypoint_id', 'end_waypoint_id', 'meter_waypoint_id', 'waypoint_id', 'gpx_waypoint_id'], true)) {
                        $pointIds[(string) $value] = true;
                    } elseif (in_array($key, ['source_file_id', 'source_pdf_id', 'pdf_source_id', 'gpx_source_id', 'start_source_file_id', 'end_source_file_id'], true)) {
                        $sourceIds[(string) $value] = true;
                    } elseif ($key === 'generation_input_id') {
                        $inputIds[(string) $value] = true;
                    }
                }
            }
        };
        $references($transformer);
        $references($network);
        // Explicit reviewed source links can refer directly to wp:<ID>.
        foreach ($network['source_sections'] ?? [] as $section) {
            foreach (['from', 'to'] as $end) {
                if (str_starts_with((string) ($section[$end] ?? ''), 'wp:')) {
                    $pointIds[substr($section[$end], 3)] = true;
                }
            }
        }
        $includeMatches = function (array $row) use ($points, &$pointIds): void {
            // Keep all matching candidates: pruning must not turn an ambiguous point into a unique one.
            foreach ($points as $point) {
                if (($row['waypoint_reference'] ?? null) !== null && (string) $point['name'] === (string) $row['waypoint_reference']
                    && (empty($row['gpx_source_id']) || ($point['source_file_id'] ?? null) == $row['gpx_source_id'])) {
                    $pointIds[(string) $point['id']] = true;
                }
            }
        };
        $rows = $transformer['entry_rows'] ?? [];
        $firstPair = $rows ? min(array_column($rows, 'pair_number')) : null;
        foreach ($rows as $row) {
            // First S has a separate registered/shared-first-E location, never an unrelated GPX point with the same short name.
            if (($row['designation'] ?? null) === 'S' && ($row['pair_number'] ?? null) == $firstPair) {
                continue;
            }
            $includeMatches($row);
        }
        foreach ($transformer['sections'] ?? [] as $section) {
            foreach (['start', 'end'] as $end) {
                $firstStart = $end === 'start' && $rows && collect($rows)->contains(fn ($row) => ($row['designation'] ?? null) === 'S'
                    && ($row['pair_number'] ?? null) == $firstPair && ($row['section_id'] ?? null) == $section['id']);
                if (! $firstStart) {
                    $includeMatches(['waypoint_reference' => $section[$end.'_reference'] ?? null, 'gpx_source_id' => $section[$end.'_source_file_id'] ?? null]);
                }
            }
            foreach ($section['service_cables'] ?? [] as $cable) {
                $includeMatches($cable);
            }
        }
        foreach ($transformer['service_cables'] ?? [] as $cable) {
            $includeMatches($cable);
        }
        $retained = [];
        do {
            $changed = false;
            foreach ($points as $point) {
                $id = (string) $point['id'];
                if (isset($pointIds[$id]) && ! isset($retained[$id])) {
                    $retained[$id] = true;
                    $references($point);
                    $changed = true;
                }
            }
        } while ($changed);
        $snapshot['waypoints'] = array_values(array_filter($points, fn ($point) => isset($retained[(string) $point['id']])));
        $snapshot['sources'] = array_values(array_filter($snapshot['sources'] ?? [], fn ($source) => isset($sourceIds[(string) $source['id']])));
        if (isset($snapshot['generation_inputs'])) {
            $snapshot['generation_inputs'] = array_values(array_filter($snapshot['generation_inputs'], fn ($input) => isset($inputIds[(string) $input['id']])));
        }

        return $snapshot;
    }
}
