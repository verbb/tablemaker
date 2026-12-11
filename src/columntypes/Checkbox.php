<?php
namespace verbb\tablemaker\columntypes;

use verbb\tablemaker\base\ColumnType;

use Craft;

class Checkbox extends ColumnType
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'checkbox';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Checkbox');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'checkbox';
    }

    public function getDefaultValue(array $column = []): mixed
    {
        return false;
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    public function getEditorValue(mixed $value): mixed
    {
        return $this->normalizeValue($value);
    }
}
