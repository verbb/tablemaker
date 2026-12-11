<?php
namespace verbb\tablemaker\base;

use craft\base\ComponentInterface;

/**
 * A Table Maker column type: how its cells are stored, validated, rendered and
 * edited. Types are registered through {@see \verbb\tablemaker\fields\TableMakerField::EVENT_REGISTER_COLUMN_TYPES}.
 *
 * Each value method receives a single cell value. Stored values have already been
 * decoded from the field's JSON cell encoding, so types work with plain PHP values.
 */
interface ColumnTypeInterface extends ComponentInterface
{
    // Static Methods
    // =========================================================================

    /**
     * The handle saved as the column's `type`. Keep it stable, because existing
     * columns find their type by it.
     */
    public static function handle(): string;


    // Public Methods
    // =========================================================================

    /**
     * The `pk-editable-table` cell used to edit values in the control panel, such as
     * `text`, `number` or `select`, or `custom` for a cell editor registered in JavaScript.
     */
    public function getInputType(): string;
    /** Whether columns of this type have a list of options, edited like the Dropdown type's. */
    public function hasOptions(): bool;
    /** Whether body cells render as `<th scope="row">` rather than `<td>`. */
    public function isRowHeading(): bool;
    /** The value given to cells in new rows. */
    public function getDefaultValue(array $column = []): mixed;
    /**
     * Coerce a stored or submitted value into the value held in memory. Values from
     * the request may come straight from an editor, while stored values were saved
     * through {@see serializeValue()}.
     */
    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed;
    /** The value to save. Strings are JSON-encoded on the way into storage. */
    public function serializeValue(mixed $value): mixed;
    /** Validate a normalized, non-empty value. */
    public function validateValue(mixed $value, ?string &$error = null): bool;
    /**
     * The value handed to the control-panel cell editor. It must match what the
     * editor submits back unchanged, so opening an element doesn't create a draft.
     */
    public function getEditorValue(mixed $value): mixed;
    /** The value templates and GraphQL read from a row, such as `row.col0`. */
    public function getOutputValue(mixed $value, ?int $siteId = null): mixed;
    /** Safe HTML for the cell in the table's rendered `<table>`. */
    public function getCellHtml(mixed $value, ?int $siteId = null): string;
    /** Text added to the element's search keywords. */
    public function getSearchKeywords(mixed $value): string;
    /** The cell's value in the GraphQL `rows` list. Receives the output value. */
    public function getGqlValue(mixed $value): ?string;
    /**
     * Register any asset bundles the cell editor needs. Called when a field input
     * that can use this type is rendered.
     */
    public function registerInputAssets(): void;
}
