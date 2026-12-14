<?php

namespace App\Services\Mdb;

/** Review thresholds flag source evidence for correction, never replace measured elevations. */
class SpanElevationReview
{
    public const MIN_ELEVATION_M = -500;

    public const MAX_ELEVATION_M = 9000;

    public const MIN_VERTICAL_CHANGE_M = 3;

    public const MAX_LENGTH_RATIO = 2;

    public function effective(array $point): array
    {
        return ! empty($point['correction']) && ! empty($point['correction_approved_by'])
            && ! empty($point['correction_approved_at']) && ! empty($point['correction']['reason'])
            ? array_replace($point, $point['correction']) : $point;
    }

    public function inspect(array $route, string $method = SpanLengthMethod::ELEVATION): array
    {
        $horizontalOnly = SpanLengthMethod::validate($method) === SpanLengthMethod::HORIZONTAL;
        $route = array_map($this->effective(...), array_values($route));
        $messages = [];
        $horizontal = $calculated = 0.0;
        $complete = count($route) >= 2;
        foreach ($route as $index => $point) {
            $elevation = $point['elevation'] ?? null;
            if ($elevation !== null && (! is_numeric($elevation) || ! is_finite((float) $elevation)
                || $elevation < self::MIN_ELEVATION_M || $elevation > self::MAX_ELEVATION_M)) {
                $messages[] = 'Recorded elevation '.(is_scalar($elevation) ? $elevation : 'invalid').' m is outside the survey review range (-500 to 9,000 m).';
            }
            if ($index === 0) {
                continue;
            }
            $previous = $route[$index - 1];
            foreach ([$previous, $point] as $endpoint) {
                foreach (['latitude', 'longitude'] as $axis) {
                    if (! is_numeric($endpoint[$axis] ?? null) || ! is_finite((float) $endpoint[$axis])) {
                        return ['messages' => array_values(array_unique($messages)), 'horizontal_m' => null, 'calculated_m' => null,
                            'length_method' => $method, 'blocking' => ! $horizontalOnly];
                    }
                }
            }
            $lat1 = deg2rad((float) $previous['latitude']);
            $lat2 = deg2rad((float) $point['latitude']);
            $a = sin(($lat2 - $lat1) / 2) ** 2 + cos($lat1) * cos($lat2)
                * sin(deg2rad((float) $point['longitude'] - (float) $previous['longitude']) / 2) ** 2;
            $distance = 6371008.8 * 2 * asin(sqrt(min(1, max(0, $a))));
            $horizontal += $distance;
            if ($horizontalOnly) {
                $calculated += $distance;
            }
            $oldElevation = $previous['elevation'] ?? null;
            if (! is_numeric($elevation) || ! is_numeric($oldElevation)
                || ! is_finite((float) $elevation) || ! is_finite((float) $oldElevation)) {
                $complete = $horizontalOnly && $complete;

                continue;
            }
            $change = abs((float) $elevation - (float) $oldElevation);
            $length = hypot($distance, $change);
            if (! $horizontalOnly) {
                $calculated += $length;
            }
            if ($change >= self::MIN_VERTICAL_CHANGE_M && $length > self::MAX_LENGTH_RATIO * $distance) {
                $messages[] = $horizontalOnly
                    ? sprintf('Recorded elevation changes from %.2f m to %.2f m over approximately %.2f m horizontally. Elevation is excluded from the configured horizontal length.', $oldElevation, $elevation, $distance)
                    : sprintf('Elevation changes from %.2f m to %.2f m over approximately %.2f m horizontally, producing %.2f m of conductor. Check the elevation source/units; a KMZ altitude of zero may be unrecorded.', $oldElevation, $elevation, $distance, $length);
            }
        }

        return ['messages' => array_values(array_unique($messages)), 'horizontal_m' => $horizontal,
            'calculated_m' => $complete ? $calculated : null, 'length_method' => $method, 'blocking' => ! $horizontalOnly];
    }

    public function approvedMeasurement(array $section): bool
    {
        $length = $section['measured_length_m'] ?? null;

        return is_numeric($length) && is_finite((float) $length) && $length > 0
            && trim((string) ($section['measured_length_reason'] ?? '')) !== '' && ! empty($section['length_approved_by']);
    }

    /** Resolve saved S/E rows independently, so one incomplete pair cannot hide other bad spans. */
    public function transformer(array $transformer, array $points, string $method = SpanLengthMethod::ELEVATION): array
    {
        $rows = $transformer['entry_rows'] ?? $transformer['rows'] ?? [];
        $waypoints = new SurveyWaypoint;
        $first = $waypoints->firstPair($transformer);
        $registered = app(StartingPoleCoordinates::class)->registered($transformer);
        $reviews = [];
        foreach ($transformer['sections'] ?? [] as $section) {
            $pair = array_values(array_filter($rows, fn ($row) => isset($row['section_id'])
                ? $row['section_id'] == $section['id']
                : ($row['pair_number'] ?? null) == ($section['original_entry']['entry_pair_number'] ?? null)));
            $startRows = array_values(array_filter($pair, fn ($r) => $r['designation'] === 'S'));
            $endRows = array_values(array_filter($pair, fn ($r) => $r['designation'] === 'E'));
            $start = $end = null;
            if (count($startRows) === 1 && count($endRows) === 1) {
                $ends = $waypoints->matches($endRows[0], $points);
                $starts = $waypoints->matches($startRows[0], $points);
                $end = count($ends) === 1 ? $ends[0] : null;
                $start = $startRows[0]['pair_number'] == $first['number'] ? ($registered ?? $end)
                    : (count($starts) === 1 ? $starts[0] : null);
            } else {
                foreach ($points as $point) {
                    if ((string) $point['id'] === (string) ($section['start_waypoint_id'] ?? '')) {
                        $start = $point;
                    }
                    if ((string) $point['id'] === (string) ($section['end_waypoint_id'] ?? '')) {
                        $end = $point;
                    }
                }
            }
            if (! $start || ! $end) {
                continue;
            }
            if ($registered && count($startRows) === 1 && $first['number'] !== null && $startRows[0]['pair_number'] == $first['number']) {
                $start = app(StartingPoleCoordinates::class)->modelPoint($registered, $end);
            }
            $review = $this->inspect([$start, ...($section['geometry'] ?? []), $end], $method);
            $reviews[] = $review + ['section_id' => $section['id'], 'pair_number' => $endRows[0]['pair_number'] ?? null,
                'entry_row_id' => $endRows[0]['id'] ?? null, 'transformer_id' => $transformer['id'],
                'start_reference' => $section['start_reference'], 'end_reference' => $section['end_reference'],
                'start_elevation_m' => $this->effective($start)['elevation'] ?? null,
                'elevation_assumption' => $start['elevation_assumption'] ?? null,
                'end_elevation_m' => $this->effective($end)['elevation'] ?? null,
                'measured_length_m' => $section['measured_length_m'] ?? null,
                'geometry' => $section['geometry'] ?? [],
                'approved_measurement' => $this->approvedMeasurement($section),
                'source_pdf_id' => $section['source_pdf_id'] ?? null, 'source_page' => $section['source_page'] ?? null,
                'source_row' => $section['source_row'] ?? null];
        }

        return $reviews;
    }
}
