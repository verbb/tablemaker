<?php
namespace verbb\tablemaker\columntypes;

use Craft;

/**
 * Craft Table “Row heading” parity. Editors type text, and rendered tables output
 * each cell as `<th scope="row">`.
 */
class RowHeading extends SingleLineText
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'heading';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Row heading');
    }


    // Public Methods
    // =========================================================================

    public function isRowHeading(): bool
    {
        return true;
    }
}
