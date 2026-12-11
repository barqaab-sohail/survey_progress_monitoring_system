<?php

namespace App\Services\Mdb;

use Illuminate\Validation\ValidationException;

class SecondaryMeterReadings
{
    public function apply(array $meters, array $sections, array $annualLoads, array $inputs): array
    {
        $byId = array_column($sections, null, 'SectionId');
        $children = [];
        foreach ($sections as $section) {
            $children[$section['FromNodeId']][] = $section['SectionId'];
        }
        $baseYear = array_column(array_filter($annualLoads, fn ($row) => $row['YearNumber'] === 0), null, 'SectionId');
        foreach ($meters as &$meter) {
            if ($meter['Type'] !== 'I' || ! $meter['Enabled']) {
                continue;
            }
            $id = $meter['SectionId'];
            $input = $inputs[$id] ?? [];
            if (! is_array($input)) {
                throw ValidationException::withMessages(['meter_inputs' => "Invalid meter readings for section $id."]);
            }
            $method = $input['method'] ?? null;
            unset($inputs[$id]);
            if ($method === 'draft') {
                continue;
            }
            if ($method === 'calculated') {
                $totals = [1 => 0.0, 2 => 0.0, 3 => 0.0];
                $pending = [$id];
                while ($pending !== []) {
                    $sectionId = array_pop($pending);
                    $section = $byId[$sectionId];
                    if (! isset($baseYear[$sectionId])) {
                        throw ValidationException::withMessages(['meter_inputs' => "Missing year 0 load for section $sectionId."]);
                    }
                    foreach ([1 => 'R', 2 => 'Y', 3 => 'B'] as $phase => $letter) {
                        $value = $baseYear[$sectionId]["Phase{$phase}Kva"];
                        if ($value === null && str_contains($section['SectionPhases'], $letter)) {
                            throw ValidationException::withMessages(['meter_inputs' => "Missing $letter phase kVA for section $sectionId."]);
                        }
                        $totals[$phase] += $value ?? 0;
                    }
                    foreach ($children[$section['ToNodeId']] ?? [] as $child) {
                        $pending[] = $child;
                    }
                }
                foreach ($totals as $phase => $kva) {
                    $input["Phase{$phase}Value"] = round(1.44 * $kva, 2);
                    $input["Phase{$phase}Value2"] = 80;
                }
                $note = 'Calculated: year 0 phase kVA x 1.44 A/kVA; PF 80%.';
            } elseif ($method === 'measured') {
                $note = 'Verified phase currents and power factors.';
            } else {
                throw ValidationException::withMessages(['meter_inputs' => "Select a meter reading source for section $id."]);
            }
            foreach ([1, 2, 3] as $phase) {
                $amps = $input["Phase{$phase}Value"] ?? null;
                $pf = $input["Phase{$phase}Value2"] ?? null;
                if (! is_numeric($amps) || ! is_finite((float) $amps) || $amps < 0
                    || ! is_numeric($pf) || ! is_finite((float) $pf) || $pf < 0 || $pf > 100 || ($amps > 0 && $pf == 0)) {
                    throw ValidationException::withMessages(['meter_inputs' => "Check phase $phase on meter $id. Enter current in amperes and power factor as a percentage."]);
                }
                $meter["Phase{$phase}Value"] = (float) $amps;
                $meter["Phase{$phase}Value2"] = (float) $pf;
            }
            if (max($meter['Phase1Value'], $meter['Phase2Value'], $meter['Phase3Value']) <= 0) {
                throw ValidationException::withMessages(['meter_inputs' => "Meter $id has zero current on every phase. Review its inputs or choose a draft export."]);
            }
            $meter['Note_'] = trim(($meter['Note_'] ?? '').' '.$note);
            if (mb_strlen($meter['Note_']) > 100) {
                throw ValidationException::withMessages(['meter_inputs' => "Shorten the configured meter note to leave room for the reading source on $id."]);
            }
        }
        unset($meter);
        if ($inputs !== []) {
            throw ValidationException::withMessages(['meter_inputs' => 'A submitted meter does not belong to the selected export.']);
        }

        return $meters;
    }
}
