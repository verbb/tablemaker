<?php
namespace verbb\tablemaker\columntypes;

use verbb\tablemaker\base\ColumnType;

use Craft;
use craft\helpers\DateTimeHelper;

use DateTimeInterface;

/**
 * Dates are wall values, stored as `Y-m-d` to match pk-date-picker.
 */
class Date extends ColumnType
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'date';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Date');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'date';
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($value), $parts)
            && !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            return null;
        }

        return $this->formatDateTime($value);
    }

    public function getGqlValue(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format($this->format());
        }

        // Already canonical (or legacy ISO8601) values are kept as strings.
        return $value !== null && $value !== '' ? self::stringifyValue($value) : null;
    }


    // Protected Methods
    // =========================================================================

    protected function format(): string
    {
        return 'Y-m-d';
    }

    /**
     * Canonical CP/storage forms match pk-date-picker (Y-m-d) and pk-time-picker
     * (H:i). Full ISO8601 from older saves is accepted on read so column edits no
     * longer wipe or NaN-corrupt cells (#54).
     */
    protected function formatDateTime(mixed $value): ?string
    {
        // These are wall values, not instants; converting time zones before
        // dropping the zone changes legacy values and drifts on every save.
        // Parse unzoned values in UTC so skipped local dates/hours cannot roll over.
        $dateTime = DateTimeHelper::toDateTime($value, false, false);

        if (!$dateTime) {
            return null;
        }

        return $dateTime->format($this->format());
    }
}
