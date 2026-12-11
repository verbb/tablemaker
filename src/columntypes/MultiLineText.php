<?php
namespace verbb\tablemaker\columntypes;

use Craft;
use craft\helpers\Html;

class MultiLineText extends SingleLineText
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'multiline';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Multi-line text');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'textarea';
    }

    public function getCellHtml(mixed $value, ?int $siteId = null): string
    {
        // Encode first so nl2br only injects safe <br> tags. Line breaks stay in
        // the saved value; they only become markup in rendered tables.
        return nl2br(Html::encode($this->cellText($value)), false);
    }


    // Protected Methods
    // =========================================================================

    protected function trimsWhitespace(): bool
    {
        return false;
    }
}
