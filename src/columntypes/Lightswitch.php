<?php
namespace verbb\tablemaker\columntypes;

use Craft;

class Lightswitch extends Checkbox
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'lightswitch';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Lightswitch');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'lightswitch';
    }
}
