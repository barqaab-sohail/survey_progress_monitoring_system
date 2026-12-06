<?php

namespace App\Services\Mdb;

use Illuminate\Validation\ValidationException;

/** Generate base and forecast meter rows from the literal InstMymMeter.xlsx pattern. */
class InstMymMeterTableGeneration
{
    public function apply(array $meterPoints, array $sections, ?array $profile = null): array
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

            foreach ([0, 1] as $year) {
                $rows[] = ['SectionId' => $id, ...$profile['values'], 'YearNumber' => $year];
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
