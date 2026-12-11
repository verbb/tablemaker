<?php
namespace verbb\tablemaker\columntypes;

use verbb\tablemaker\base\ColumnType;

use Craft;

/**
 * Stands in for a column type that is no longer registered, such as one whose
 * plugin was uninstalled. Cells keep their saved values untouched, render as
 * plain text and stay read-only in the control panel until the type returns.
 */
class Missing extends ColumnType
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return '';
    }

    public static function displayName(): string
    {
        return Craft::t('tablemaker', 'Missing column type');
    }

    public static function isSelectable(): bool
    {
        return false;
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'custom';
    }
}
