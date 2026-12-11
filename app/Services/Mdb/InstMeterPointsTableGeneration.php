<?php

namespace App\Services\Mdb;

use Illuminate\Validation\ValidationException;

/** Generate meter rows on the final network sections. */
class InstMeterPointsTableGeneration
{
    public const PHASE_READING_FIELDS = ['Phase1Value', 'Phase2Value', 'Phase3Value', 'Phase1Value2', 'Phase2Value2', 'Phase3Value2'];

    public function apply(array $transformers, array $sections, ?array $profile = null, array $contexts = [], array $provenance = []): array
    {
        $profile ??= (new MdbTableDefaults)->table('InstMeterPoints');
        $sectionsById = array_column($sections, null, 'SectionId');
        $rows = $used = [];
        foreach ($transformers as $transformer) {
            $context = collect($contexts)->first(fn ($context) => $context['transformer']['code'] === $transformer['UniqueDeviceId']);
            $this->check($context !== null, 'InstMeterPoints: transformer survey context is missing.');
            $survey = $context['transformer'];
            if (isset($context['survey_node_mode']) && collect($survey['entry_rows'] ?? [])->contains(fn ($row) => isset($row['composite_identifier']))) {
                foreach ($this->cholistanMeters($transformer, $sectionsById, $profile['values']) as $meter) {
                    $id = $meter['SectionId'];
                    $this->check(! isset($used[$id]), 'InstMeterPoints: duplicate transformer meter section.');
                    $used[$id] = true;
                    $rows[] = $meter;
                }

                continue;
            }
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

    private function cholistanMeters(array $transformer, array $sections, array $defaults): array
    {
        $feederLink = $sections[$transformer['SectionId'] ?? ''] ?? null;
        $start = $feederLink['ToNodeId'] ?? '';
        $this->check($feederLink !== null && $feederLink['FromNodeId'] === $feederLink['FeederId'] && str_ends_with($start, '.1'),
            'InstMeterPoints: the primary transformer must reference its feeder-side link.');
        $secondary = array_values(array_filter($sections, fn ($row) => $row['FeederId'] === $feederLink['FeederId']
            && $row['FromNodeId'] === $start && $row['ToNodeId'] === substr($start, 0, -2).'.2'));
        $this->check(count($secondary) === 1, 'InstMeterPoints: the transformer must have one secondary link from .1 to .2.');

        $defaults = array_replace($defaults, array_fill_keys(self::PHASE_READING_FIELDS, null));

        return [
            array_replace($defaults, ['SectionId' => $feederLink['SectionId'], 'Description' => $feederLink['FeederId'],
                'Phase1Value' => 0, 'Phase2Value' => 0, 'Phase3Value' => 0,
                'Phase1Value2' => 100, 'Phase2Value2' => 100, 'Phase3Value2' => 100,
                'Type' => 'W', 'Enabled' => 0, 'NearFromNode' => 1, 'OverriddenUpstream' => 1, 'RGBColor' => '125,125,0']),
            array_replace($defaults, ['SectionId' => $secondary[0]['SectionId'], 'Description' => '',
                'Type' => 'I', 'Enabled' => 1, 'NearFromNode' => 0, 'OverriddenUpstream' => 0, 'RGBColor' => '102,205,170']),
        ];
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['export' => $message]);
        }
    }
}
