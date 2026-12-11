<?php
namespace verbb\tablemaker\columntypes;

use verbb\tablemaker\base\ColumnType;

use Craft;
use craft\helpers\StringHelper;

class SingleLineText extends ColumnType
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'singleline';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Single-line text');
    }


    // Public Methods
    // =========================================================================

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        // Drifted date/time picker payloads and other structured values.
        if (is_array($value)) {
            return '';
        }

        if ($value === null) {
            return null;
        }

        $value = (string)$value;

        if (!$fromRequest) {
            $value = StringHelper::unescapeShortcodes(StringHelper::shortcodesToEmoji($value));
        }

        // StringHelper::convertLineBreaks requires Craft 5.9; retain the
        // same Unicode normalization on the supported Craft 5.6 baseline.
        $value = preg_replace('/\R/u', "\n", $value) ?? $value;

        return $this->trimsWhitespace() ? trim($value) : $value;
    }


    // Protected Methods
    // =========================================================================

    protected function trimsWhitespace(): bool
    {
        return true;
    }
}
