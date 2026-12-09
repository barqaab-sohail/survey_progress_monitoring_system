<?php

namespace App\Services\Mdb;

use Illuminate\Validation\ValidationException;

/** Generate yearly switch positions for the meter sections. */
class InstMymSwDevPosTableGeneration
{
    public function apply(array $transformers, array $sections, ?array $profile = null, ?array $meterPoints = null): array
    {
        $profile ??= (new MdbTableDefaults)->table('InstMymSwDevPos');
        $sectionsById = array_column($sections, null, 'SectionId');
        $rows = $used = [];
        foreach ($meterPoints ?? $transformers as $device) {
            $id = $device['SectionId'] ?? null;
            $this->check(is_string($id) && $id !== '' && isset($sectionsById[$id])
                && ($sectionsById[$id]['SectionId'] ?? null) === $id,
                'InstMymSwDevPos: device SectionId must match an existing InstSection.SectionId exactly.');
            if ($meterPoints === null) {
                $section = $sectionsById[$id];
                $description = trim((string) ($section['Description'] ?? ''));
                $feederSide = ! empty($section['FeederId']) && ($section['FromNodeId'] ?? null) === $section['FeederId']
                    && ! empty($section['ToNodeId']) && $section['ToNodeId'] !== $section['FeederId'];
                $this->check($feederSide || $description === '' || strcasecmp($description, 'Transformer') === 0,
                    'InstMymSwDevPos: SectionId must reference the section carrying the primary transformer.');
            }
            $this->check(! isset($used[$id]), 'InstMymSwDevPos: duplicate device SectionId.');
            $used[$id] = true;
            foreach (range($profile['first_year'], $profile['last_year']) as $year) {
                $rows[] = ['SectionId' => $id, 'DeviceCode' => $profile['values']['DeviceCode'], 'YearNumber' => $year, 'IsOpen' => $profile['values']['IsOpen']];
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
