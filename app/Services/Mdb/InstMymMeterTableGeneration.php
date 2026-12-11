<?php

namespace App\Services\Mdb;

use Illuminate\Validation\ValidationException;

/** Generate base and forecast meter rows from the literal InstMymMeter.xlsx pattern. */
class InstMymMeterTableGeneration
{
    public function apply(array $meterPoints, array $sections, ?array $profile = null, bool $useCholistanPattern = false, array $meterInputs = []): array
    {
        $profile ??= (new MdbTableDefaults)->table('InstMymMeter');
        $sectionsById = array_column($sections, null, 'SectionId');
        $rows = $used = [];
        foreach ($meterPoints as $meterPoint) {
            $id = $meterPoint['SectionId'] ?? null;
            $this->check(is_string($id) && isset($sectionsById[$id])
                && ($sectionsById[$id]['SectionId'] ?? null) === $id,
                'InstMymMeter: meter-point SectionId does not match an InstSection.SectionId.');
            $this->check(! isset($used[$id]), 'InstMymMeter: duplicate meter-point section reference.');
            $used[$id] = true;

            $section = $sectionsById[$id];
            $from = $section['FromNodeId'] ?? '';
            $feederMeter = $useCholistanPattern && ($meterPoint['Type'] ?? null) === 'W'
                && $from === ($section['FeederId'] ?? null);
            $secondaryMeter = $useCholistanPattern && str_ends_with($from, '.1')
                && ($section['ToNodeId'] ?? null) === substr($from, 0, -2).'.2';
            $values = $profile['values'];
            if ($feederMeter || $secondaryMeter || isset($meterInputs[$id])) {
                $values = array_replace($values, array_intersect_key($meterPoint,
                    array_flip(InstMeterPointsTableGeneration::PHASE_READING_FIELDS)));
            }
            foreach ($feederMeter ? [0] : [0, 1] as $year) {
                $rows[] = ['SectionId' => $id, ...$values, 'YearNumber' => $year];
            }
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
