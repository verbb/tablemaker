<?php
namespace verbb\tablemaker\columntypes;

use verbb\tablemaker\base\ColumnType;

use Craft;
use craft\fields\data\ColorData;
use craft\validators\ColorValidator;

class Color extends ColumnType
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'color';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Color');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'color';
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        if (is_array($value)) {
            return '';
        }

        if ($value instanceof ColorData) {
            return (string)$value;
        }

        if (!$value || $value === '#') {
            return null;
        }

        $value = strtolower((string)$value);

        if ($value[0] !== '#') {
            $value = '#' . $value;
        }

        if (strlen($value) === 4) {
            $value = '#' . $value[1] . $value[1] . $value[2] . $value[2] . $value[3] . $value[3];
        }

        return (string)(new ColorData($value));
    }

    public function validateValue(mixed $value, ?string &$error = null): bool
    {
        if ($value instanceof ColorData) {
            $value = $value->getHex();
        }

        $validator = new ColorValidator();
        $validator->message = str_replace('{attribute}', '{value}', (string)$validator->message);

        return $validator->validate($value, $error);
    }
}
