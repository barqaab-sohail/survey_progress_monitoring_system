<?php

namespace App\Services;

use App\Services\Mdb\GpxParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class HtUpdateSources
{
    public function validatePdf(UploadedFile $file): void
    {
        if (file_get_contents($file->getRealPath(), length: 5) !== '%PDF-') {
            throw ValidationException::withMessages(['survey_pdf' => 'Choose a valid survey PDF.']);
        }
    }

    public function matches(string $contents): array
    {
        try {
            $points = app(GpxParser::class)->parse($contents)['waypoints'];
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['gps_gpx' => $exception->validator->errors()->first()]);
        }

        return collect($points)->groupBy(fn ($point) => 'waypoint:'.$point['name'])->map(function ($group) {
            if ($group->count() !== 1) {
                return null;
            }

            return array_intersect_key($group->first(), array_flip(['latitude', 'longitude']));
        })->all();
    }

    public function gpxContents(?UploadedFile $upload, ?array $saved): ?string
    {
        if ($upload) {
            return $upload->get();
        }

        return isset($saved['path']) ? Storage::disk('local')->get($saved['path']) : null;
    }

    public function applyCoordinates(array $nodes, array $matches, bool $replace = false): array
    {
        foreach ($nodes as &$node) {
            if (! is_array($node) || ! is_string($node['waypoint'] ?? null)) {
                continue;
            }
            $match = $matches['waypoint:'.trim($node['waypoint'])] ?? null;
            if ($match && ($replace || blank($node['latitude'] ?? null) || blank($node['longitude'] ?? null))) {
                $node = array_replace($node, $match);
            }
        }

        return $nodes;
    }

    public function store(UploadedFile $file, string $kind): array
    {
        $path = $file->store('ht-network-updates/sources', 'local');
        if ($path === false) {
            throw new RuntimeException('Private HT source storage failed.');
        }

        return [
            'path' => $path,
            'name' => mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255),
            'kind' => $kind,
        ];
    }

    public function delete(array $files): void
    {
        Storage::disk('local')->delete(array_column($files, 'path'));
    }
}
