<?php

declare(strict_types=1);

namespace Tests\Support;

use verbb\tablemaker\base\ColumnType;

/** Converts a typed price to cents, and saves it with a prefix that only stored values have. */
final class CentsColumnType extends ColumnType
{
    public static function handle(): string
    {
        return 'tablemaker-test-cents';
    }

    public static function displayName(): string
    {
        return 'Cents';
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!$fromRequest) {
            return (int)substr((string)$value, 6);
        }

        return is_numeric($value) ? (int)round((float)$value * 100) : $value;
    }

    public function serializeValue(mixed $value): mixed
    {
        return $value === null ? null : 'cents:' . $value;
    }

    public function validateValue(mixed $value, ?string &$error = null): bool
    {
        if (is_int($value)) {
            return true;
        }

        $error = "“{$value}” isn’t a price.";

        return false;
    }
}
