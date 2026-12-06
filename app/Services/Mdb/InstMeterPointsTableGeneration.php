<?php

namespace App\Services\Mdb;

use Illuminate\Validation\ValidationException;

/** Generate meter rows from the literal InstMeterPoints.xlsx reference row. */
class InstMeterPointsTableGeneration
{
    public function apply(array $transformers, array $sections, ?array $profile = null, array $contexts = [], array $provenance = []): array
    {
        $profile ??= (new MdbTableDefaults)->table('InstMeterPoints');
        $sectionsById = array_column($sections, null, 'SectionId');
        $rows = $used = [];
        foreach ($transformers as $transformer) {
            $context = collect($contexts)->first(fn ($context) => $context['transformer']['code'] === $transformer['UniqueDeviceId']);
            $this->check($context !== null, 'InstMeterPoints: transformer survey context is missing.');
            $survey = $context['transformer'];
            $end = (new SurveyWaypoint)->firstPair($survey)['end'];
            if (($survey['entry_rows'] ?? []) !== []) {
                $this->check($end !== null, 'InstMeterPoints: first E waypoint is missing or ambiguous.');
                $matches = array_values(array_filter($survey['sections'], fn ($section) => isset($end['section_id'])
                    ? $end['section_id'] == $section['id']
                    : ($section['original_entry']['entry_pair_number'] ?? null) == $end['pair_number']));
            } else {
                // Older survey snapshots contain ordered sections without entry rows.
                $matches = array_slice($survey['sections'], 0, 1);
            }
            $this->check(count($matches) === 1, 'InstMeterPoints: first E waypoint must resolve to one survey section.');
            $links = array_values(array_filter($provenance, fn ($row) => $row['survey_section_id'] == $matches[0]['id']));
            $this->check(count($links) === 1, 'InstMeterPoints: first E section mapping is missing or ambiguous.');
            $id = $links[0]['section_id'];
            $this->check(is_string($id) && isset($sectionsById[$id])
                && ($sectionsById[$id]['SectionId'] ?? null) === $id,
                'InstMeterPoints: first E SectionId does not match an InstSection.SectionId.');
            $this->check(! isset($used[$id]), 'InstMeterPoints: duplicate first E section reference.');
            $used[$id] = true;
            $rows[] = ['SectionId' => $id, ...$profile['values']];
        }

        return $rows;
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['export' => $message]);
        }
    }
}
