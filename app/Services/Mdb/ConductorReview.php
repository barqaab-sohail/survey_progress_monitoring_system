<?php

namespace App\Services\Mdb;

use Illuminate\Validation\ValidationException;

/** User-confirmed corrections to the modelling copy, after final section IDs are known. */
class ConductorReview
{
    private const FLAGGED = ['PVC 7/0.052', 'PVC 19/0.083'];

    private const FIELDS = ['PhaseConductorId' => 'R', 'PhaseConductor2Id' => 'Y',
        'PhaseConductor3Id' => 'B', 'NeutralConductorId' => 'N'];

    public function options(array $package): array
    {
        $codes = ApprovedWarehouse::selectableConductors();
        if (! GenerationMode::simple($package['snapshot']['configuration'] ?? null)) {
            $codes = array_intersect($codes, $package['snapshot']['template']['metadata']['equipment_references']['conductors'] ?? []);
        }

        return array_values(array_diff($codes, self::FLAGGED));
    }

    public function inspect(array $payload, array $options): array
    {
        // Provenance identifies surveyed pole spans and excludes generated feeder,
        // transformer and customer service links, which have their own mapping rules.
        $surveyIds = array_fill_keys(array_column($payload['provenance'], 'section_id'), true);
        $sections = array_values(array_filter($payload['tables']['InstSection'], fn ($row) => isset($surveyIds[$row['SectionId']])));
        $upstream = $downstream = [];
        foreach ($sections as $index => $row) {
            $upstream[$row['FeederId']][$row['ToNodeId']][] = $index;
            $downstream[$row['FeederId']][$row['FromNodeId']][] = $index;
        }
        $review = [];
        foreach ($sections as $row) {
            $groups = [];
            foreach (self::FIELDS as $field => $phase) {
                $code = EntryLookups::libraryCode($row[$field] ?? null);
                if (in_array($code, self::FLAGGED, true)) {
                    $groups[$code][$field] = $phase;
                }
            }
            foreach ($groups as $code => $fields) {
                $previous = $this->nearby($sections, $upstream[$row['FeederId']] ?? [], $row['FromNodeId'], 'FromNodeId', array_keys($fields), $options);
                $next = $this->nearby($sections, $downstream[$row['FeederId']] ?? [], $row['ToNodeId'], 'ToNodeId', array_keys($fields), $options);
                $review[] = ['key' => hash('sha256', $row['SectionId'].'|'.$code), 'section_id' => $row['SectionId'],
                    'from_node' => $row['FromNodeId'], 'to_node' => $row['ToNodeId'], 'old' => $code,
                    'fields' => array_keys($fields), 'phases' => implode('/', $fields), 'previous' => $previous, 'next' => $next];
            }
        }

        return $review;
    }

    private function nearby(array $sections, array $links, string $node, string $endpoint, array $fields, array $options): array
    {
        $queue = [$node];
        $seen = $found = [];
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($links[$queue[$i]] ?? [] as $index) {
                if (isset($seen[$index])) continue;
                $seen[$index] = true;
                $row = $sections[$index];
                $codes = array_values(array_unique(array_filter(array_map(
                    fn ($field) => EntryLookups::libraryCode($row[$field] ?? null), $fields),
                    fn ($code) => in_array($code, $options, true))));
                if ($codes !== []) {
                    foreach ($codes as $code) {
                        $found[$row['SectionId'].'|'.$code] = ['code' => $code, 'section_id' => $row['SectionId']];
                    }
                } else {
                    $queue[] = $row[$endpoint];
                }
            }
        }

        return array_values($found);
    }

    public function apply(array $payload, array $options, array $inputs, bool $confirmed): array
    {
        $review = $this->inspect($payload, $options);
        $errors = [];
        if ($review !== [] && ! $confirmed) {
            $errors['conductor_confirmed'] = 'Confirm the conductor replacements before generating the MDB.';
        }
        $keys = array_column($review, 'key');
        if (array_diff(array_keys($inputs), $keys) !== []) {
            $errors['conductor_inputs'] = 'The conductor review changed. Use the replacements shown for this JSON.';
        }
        foreach ($review as $item) {
            if (! in_array($inputs[$item['key']] ?? null, $options, true)) {
                $errors['conductor_inputs.'.$item['key']] = 'Choose an approved replacement for '.$item['old'].' in section '.$item['section_id'].'.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $indexes = array_flip(array_column($payload['tables']['InstSection'], 'SectionId'));
        foreach ($review as $item) {
            $replacement = $inputs[$item['key']];
            foreach ($item['fields'] as $field) {
                $payload['tables']['InstSection'][$indexes[$item['section_id']]][$field] = $replacement;
            }
            $payload['conductor_corrections'][] = ['section_id' => $item['section_id'], 'fields' => $item['fields'],
                'original' => $item['old'], 'replacement' => $replacement, 'confirmed' => true];
        }
        // Keep the transformer-side link aligned with the first survey span,
        // including a conductor corrected in this same generation request.
        foreach ($payload['provenance'] as $span) {
            if (! isset($span['starting_link_section_id'])) continue;
            $source = $payload['tables']['InstSection'][$indexes[$span['section_id']]];
            $link = $indexes[$span['starting_link_section_id']];
            foreach (['PhaseConductorId', 'PhaseConductor2Id', 'PhaseConductor3Id'] as $field) {
                $payload['tables']['InstSection'][$link][$field] = $source[$field];
            }
            $payload['tables']['InstSection'][$link]['NeutralConductorId'] = null;
        }

        return $payload;
    }
}
