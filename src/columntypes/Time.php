<?php
namespace verbb\tablemaker\columntypes;

use Craft;

/**
 * Times are wall values, stored as `H:i` to match pk-time-picker.
 */
class Time extends Date
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'time';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Time');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'time';
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($value))) {
            // A time-only cell has no date to resolve through a DST transition.
            return trim($value);
        }

        return $this->formatDateTime($value);
    }


    // Protected Methods
    // =========================================================================

    protected function format(): string
    {
        return 'H:i';
    }
}
