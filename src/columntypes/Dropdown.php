<?php
namespace verbb\tablemaker\columntypes;

use verbb\tablemaker\base\ColumnType;

use Craft;
use craft\helpers\StringHelper;

use Stringable;

class Dropdown extends ColumnType
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'select';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Dropdown');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'select';
    }

    public function hasOptions(): bool
    {
        return true;
    }

    public function getDefaultValue(array $column = []): mixed
    {
        $options = $column['options'] ?? [];

        foreach ($options as $option) {
            if (!empty($option['default'])) {
                return $option['value'];
            }
        }

        return $options[0]['value'] ?? '';
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        // PHP and Twig can pass an option field's value, which turns into the option's own value.
        if ($value instanceof Stringable) {
            return (string)$value;
        }

        if (is_array($value) || is_object($value)) {
            return '';
        }

        // Dropdown values are escaped on storage too; decode without trimming
        // so the saved value still matches the option's exact identifier.
        return is_string($value) && !$fromRequest
            ? StringHelper::unescapeShortcodes(StringHelper::shortcodesToEmoji($value))
            : $value;
    }
}
