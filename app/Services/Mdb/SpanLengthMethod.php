<?php

namespace App\Services\Mdb;

use InvalidArgumentException;

/** Frozen project policy; never erase or rewrite the survey elevations. */
class SpanLengthMethod
{
    public const ELEVATION = 'elevation';

    public const HORIZONTAL = 'horizontal';

    public static function fromConfiguration(?array $configuration): string
    {
        return self::validate($configuration['settings']['engineering']['length_method'] ?? self::ELEVATION);
    }

    public static function validate(string $method): string
    {
        if (! in_array($method, [self::ELEVATION, self::HORIZONTAL], true)) {
            throw new InvalidArgumentException('Choose a valid pole-span length method: horizontal or elevation.');
        }

        return $method;
    }

    public static function label(string $method): string
    {
        return $method === self::HORIZONTAL ? 'Horizontal length — ignore elevation' : '3D length — use elevation';
    }
}
