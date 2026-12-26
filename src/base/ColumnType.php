<?php
namespace verbb\tablemaker\base;

use craft\base\Component;
use craft\helpers\Html;
use craft\helpers\Json;

use JsonSerializable;
use Stringable;

/**
 * Base class for column types. Its defaults keep any value as it was submitted,
 * including arrays, so a type only overrides the behaviour it needs.
 */
abstract class ColumnType extends Component implements ColumnTypeInterface
{
    // Static Methods
    // =========================================================================

    /**
     * Spell native floats the way JSON storage does. PHP's display precision can
     * otherwise truncate decimals that storage preserves.
     */
    protected static function stringifyValue(mixed $value): string
    {
        return is_float($value) && is_finite($value) ? Json::encode($value) : (string)$value;
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'text';
    }

    public function hasOptions(): bool
    {
        return false;
    }

    public function isRowHeading(): bool
    {
        return false;
    }

    public function getDefaultValue(array $column = []): mixed
    {
        return '';
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        return $value;
    }

    public function serializeValue(mixed $value): mixed
    {
        return $this->normalizeValue($value, true);
    }

    public function validateValue(mixed $value, ?string &$error = null): bool
    {
        return true;
    }

    public function getEditorValue(mixed $value): mixed
    {
        if ($value === null || is_object($value)) {
            return '';
        }

        // Only JavaScript cell editors can hold structured values. Built-in cells
        // would show an array as text, so they start blank like the browser does.
        if (is_array($value)) {
            return $this->getInputType() === 'custom' ? $value : '';
        }

        // A column changed from Checkbox or Lightswitch holds booleans. Other cells use `1`
        // or nothing for them, as rendered tables do, and not the word "true" or "false".
        // Dropdowns keep them, as they match options with the values `true` and `false`.
        if (is_bool($value) && !in_array($this->getInputType(), ['checkbox', 'lightswitch', 'select', 'custom'], true)) {
            return $value ? '1' : '';
        }

        return $value;
    }

    public function getOutputValue(mixed $value, ?int $siteId = null): mixed
    {
        return $value;
    }

    public function getCellHtml(mixed $value, ?int $siteId = null): string
    {
        return Html::encode($this->cellText($value));
    }

    public function getSearchKeywords(mixed $value): string
    {
        if (!is_scalar($value) || is_bool($value)) {
            return '';
        }

        return self::stringifyValue($value);
    }

    public function getGqlValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        if (is_array($value) || $value instanceof JsonSerializable) {
            return Json::encode($value);
        }

        if (is_object($value) && !$value instanceof Stringable) {
            return null;
        }

        return self::stringifyValue($value);
    }

    public function registerInputAssets(): void
    {
    }


    // Protected Methods
    // =========================================================================

    /**
     * The plain text shown for a cell in rendered tables. Booleans show as `1` or
     * nothing, and structured values have no text of their own.
     */
    protected function cellText(mixed $value): string
    {
        if ($value === null || $value === '' || $value === false || is_array($value)) {
            return '';
        }

        if ($value === true) {
            return '1';
        }

        if (is_object($value) && !$value instanceof Stringable) {
            return '';
        }

        return self::stringifyValue($value);
    }
}
