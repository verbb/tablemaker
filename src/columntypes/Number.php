<?php
namespace verbb\tablemaker\columntypes;

use verbb\tablemaker\base\ColumnType;

use Craft;
use craft\helpers\Json;

use Stringable;

class Number extends ColumnType
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'number';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Number');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'number';
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        // PHP and Twig can pass an option field's value, which turns into the option's own value.
        if ($value instanceof Stringable) {
            $value = (string)$value;
        }

        if (is_array($value)) {
            return '';
        }

        if ($value === null || $value === '') {
            return null;
        }

        // A column changed from Checkbox or Lightswitch holds booleans.
        if (is_bool($value) && $this->getInputType() === 'number') {
            return $value ? '1' : null;
        }

        if (is_string($value)) {
            // Numbers copied from a web page can have non-breaking spaces around them.
            $value = preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $value) ?? trim($value);

            if ($value === '') {
                return null;
            }

            // Keep exact digits across PHP, JSON and the browser. Native
            // number inputs omit a leading plus and a trailing decimal point.
            if (is_numeric($value)) {
                $value = ltrim($value, '+');
                $value = preg_replace('/\.(?=[eE]|$)/', '', $value) ?? $value;
            }

            return $value;
        }

        if ((is_int($value) && ($value > 9007199254740991 || $value < -9007199254740991))
            || (is_float($value) && !is_finite($value))) {
            return (string)$value;
        }

        return $value;
    }

    public function validateValue(mixed $value, ?string &$error = null): bool
    {
        if (!is_numeric($value) || !is_finite((float)$value)) {
            $error = Craft::t('tablemaker', 'Number cells must contain a finite number.');

            return false;
        }

        return true;
    }

    public function getEditorValue(mixed $value): mixed
    {
        // PHP and JavaScript spell some floats differently in JSON. Use the same
        // exact string for the initial form snapshot and the mounted editor.
        if (is_float($value)) {
            return Json::encode($value);
        }

        return parent::getEditorValue($value);
    }
}
