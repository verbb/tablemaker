<?php
namespace verbb\tablemaker\models;

use verbb\tablemaker\helpers\TableValue;

use craft\helpers\Template;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use Traversable;

use Twig\Markup;

/**
 * Normalized field value: columns + rows (+ optional caption). `.table` HTML is
 * built lazily and never participates in serialize/DB storage.
 *
 * Public `$columns` / `$rows` are DualAccessMap so Twig can use either named
 * `colN`/`rowN` keys or legacy positional indexes (`columns[loop.index0]`).
 * Each row is a TableRow, which outputs current URLs for rich-text element links.
 * Cells spanning columns live in `$colspans`, so the row shape stays unchanged.
 */
class TableMakerData implements ArrayAccess, IteratorAggregate, Countable
{
    // Properties
    // =========================================================================

    public DualAccessMap $columns;
    public DualAccessMap $rows;
    /** Optional per-value table caption (#60). */
    public string $caption = '';
    /** Owning element site used to resolve Craft reference tags at render time. */
    public ?int $siteId = null;
    /** Body cells spanning columns, as `rowId => [colId => span]` (#63). */
    public array $colspans = [];
    private ?NormalizedCells $_normalizedCells = null;
    /** The columns that the spans were set for, and the spans themselves. */
    private ?array $_spanColumnIds = null;
    private array $_spans = [];


    // Public Methods
    // =========================================================================

    public function __construct(array|DualAccessMap $columns = [], array|DualAccessMap $rows = [], string $caption = '', array $colspans = [])
    {
        $this->columns = $this->_wrapColumns($columns);
        $this->rows = $this->_wrapRows($rows);
        $this->caption = $caption;
        $this->colspans = $colspans;
        $this->_normalizedCells = new NormalizedCells();
        $this->colspansArray();
    }

    public function __wakeup(): void
    {
        // Tables cached by earlier versions hold rows linked to the table itself, and have no normalized cells.
        $this->rows = $this->_wrapRows($this->rows);
        $this->_normalizedCells ??= new NormalizedCells();
        $this->colspansArray();
    }

    public function __clone(): void
    {
        // Rows are linked to these properties, so the copy needs its own.
        $columns = $this->columns;
        $siteId = $this->siteId;
        unset($this->columns, $this->siteId);

        $this->columns = $columns;
        $this->siteId = $siteId;
    }

    /**
     * Encoded HTML preview — same Twig API as before (`entry.field.table`).
     * Optional attribute bag for the root `<table>` (#4).
     */
    public function getTable(?array $attributes = null): Markup
    {
        // Always render from current data — a bare HTML cache diverged when callers
        // mutated public columns/rows/caption directly (DATA-06).
        $attrs = TableValue::normalizeTableAttributes($attributes);

        return Template::raw(TableValue::renderHtml(
            $this->columns->all(),
            $this->_rowsAsStorage(),
            $attrs,
            $this->caption,
            $this->siteId,
            $this->colspansArray(),
        ));
    }

    /** Twig `{{ entry.field.table({ class: 'specs' }) }}` resolves as a method call. */
    public function table(?array $attributes = null): Markup
    {
        return $this->getTable($attributes);
    }

    /**
     * Twig `value.colspan(rowId, columnId)`: how many columns a cell spans, or `0`
     * when an earlier cell in the row covers it. Accepts named or positional IDs.
     */
    public function colspan(string|int $rowId, string|int $columnId): int
    {
        $rowKey = $this->_resolveKey($this->rows, $rowId);
        $columnKey = $this->_resolveKey($this->columns, $columnId);

        $rowSpans = $this->colspansArray()[$rowKey] ?? null;

        if ($rowKey === null || $columnKey === null || $rowSpans === null) {
            return 1;
        }

        return TableValue::rowColspans($this->columns->keys(), $rowSpans)[$columnKey] ?? 1;
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['columns', 'rows', 'caption', 'colspans', 'table'], true);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'columns' => $this->columns,
            'rows' => $this->rows,
            'caption' => $this->caption,
            'colspans' => $this->colspansArray(),
            'table' => $this->getTable(),
            default => null,
        };
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_string($offset) && $this->__isset($offset);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return is_string($offset) ? $this->__get($offset) : null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        if (in_array($offset, ['columns', 'rows'], true) && !$value instanceof DualAccessMap) {
            $value = TableValue::unwrapItems($value);
        }

        if ($offset === 'columns' && (is_array($value) || $value instanceof DualAccessMap)) {
            $this->columns = $this->_wrapColumns($value);
        } elseif ($offset === 'rows' && (is_array($value) || $value instanceof DualAccessMap)) {
            $this->rows = $this->_wrapRows($value);
        } elseif ($offset === 'caption') {
            $this->caption = trim((string)$value);
        } elseif ($offset === 'colspans' && is_array($value)) {
            $this->colspans = $value;

            // If the columns have changed, these are for the new ones, even if they're the same as before.
            if ($this->_spanColumnIds !== $this->columns->keys()) {
                $this->_spanColumnIds = null;
            }
        }
    }

    public function offsetUnset(mixed $offset): void
    {
        if ($offset === 'columns') {
            $this->columns = new DualAccessMap();
        } elseif ($offset === 'rows') {
            $this->rows = new DualAccessMap();
        } elseif ($offset === 'caption') {
            $this->caption = '';
        } elseif ($offset === 'colspans') {
            $this->colspans = [];
        }
    }

    public function getIterator(): Traversable
    {
        $parts = [
            'columns' => $this->columns,
            'rows' => $this->rows,
            'caption' => $this->caption,
            'table' => $this->getTable(),
        ];

        // Optional like in storage, so tables without spans output the same parts as before.
        $colspans = $this->colspansArray();

        if ($colspans !== []) {
            $parts['colspans'] = $colspans;
        }

        return new ArrayIterator($parts);
    }

    public function count(): int
    {
        return $this->colspansArray() === [] ? 4 : 5;
    }

    /**
     * Whether there's nothing to save. Column definitions, blank rows and captions
     * are authored data even without populated cells.
     */
    public function isEmpty(): bool
    {
        return count($this->columns) === 0 && count($this->rows) === 0 && $this->caption === '';
    }

    /** Persistable payload — never includes derived `table` HTML. */
    public function toStorage(): array
    {
        return TableValue::toStorage($this->columns->all(), $this->_rowsAsStorage(), $this->caption, $this->colspansArray());
    }

    /** The spans for the current columns, which callers can change after normalizing. */
    public function colspansArray(): array
    {
        if ($this->colspans === []) {
            $this->_spanColumnIds = null;
            $this->_spans = [];

            return [];
        }

        $columnIds = $this->columns->keys();

        if ($this->_spanColumnIds !== null && $this->_spanColumnIds !== $columnIds) {
            $remapped = TableValue::remapColspans($this->colspans, $this->_spanColumnIds, $columnIds);

            foreach ($this->colspans as $rowId => $rowSpans) {
                // Rows whose spans the caller has changed as well are already for the new columns.
                if ($rowSpans !== ($this->_spans[$rowId] ?? null)) {
                    continue;
                }

                if (isset($remapped[$rowId])) {
                    $this->colspans[$rowId] = $remapped[$rowId];
                } else {
                    unset($this->colspans[$rowId]);
                }
            }

            if ($this->colspans === []) {
                return $this->colspansArray();
            }
        }

        $this->_spanColumnIds = $columnIds;
        $this->_spans = $this->colspans;

        return $this->colspans;
    }

    /** Remember the table, with its cells as their column types returned them. */
    public function markNormalized(): void
    {
        $this->_normalizedCells = new NormalizedCells($this->columnsArray(), $this->rowsArray(), $this->caption, $this->colspansArray());
    }

    /** Whether PHP has changed the table since `markNormalized()`. */
    public function isModified(): bool
    {
        return (bool)$this->_normalizedCells?->differs($this->columnsArray(), $this->rowsArray(), $this->caption, $this->colspansArray());
    }

    /**
     * Whether a cell is still what its column type returned. That can be invalid text
     * the type kept for `validateValue()` to report, so it mustn't be converted again.
     */
    public function isNormalizedCell(string $rowId, string $colId, string $type, mixed $value): bool
    {
        return (bool)$this->_normalizedCells?->matches($rowId, $colId, $type, $value);
    }

    /** A separate table with the same content, so changing one leaves the other as it was. */
    public function copy(): static
    {
        $copy = clone $this;
        $copy->columns = new DualAccessMap($this->columnsArray());
        $copy->rows = $copy->_wrapRows($this->rowsArray());

        return $copy;
    }

    public function columnsArray(): array
    {
        return $this->columns->all();
    }

    public function rowsArray(): array
    {
        return $this->_rowsAsStorage();
    }


    // Private Methods
    // =========================================================================

    private function _rowsAsStorage(): array
    {
        $out = [];

        foreach ($this->rows->all() as $rowId => $row) {
            if ($row instanceof DualAccessMap) {
                $out[(string)$rowId] = $row->all();
            } elseif (is_array($row)) {
                $out[(string)$rowId] = $row;
            }
        }

        return $out;
    }

    private function _resolveKey(DualAccessMap $map, string|int $offset): ?string
    {
        $keys = $map->keys();

        if (is_int($offset) || ctype_digit($offset)) {
            return $keys[(int)$offset] ?? null;
        }

        return in_array($offset, $keys, true) ? $offset : null;
    }

    private function _wrapColumns(array|DualAccessMap $columns): DualAccessMap
    {
        if ($columns instanceof DualAccessMap) {
            return $columns;
        }

        return new DualAccessMap($columns);
    }

    private function _wrapRows(array|DualAccessMap $rows): DualAccessMap
    {
        $wrapped = [];

        foreach ($rows as $rowId => $row) {
            $wrapped[(string)$rowId] = new TableRow(
                $row instanceof DualAccessMap ? $row->all() : (is_array($row) ? $row : []),
                $this,
            );
        }

        return new DualAccessMap($wrapped);
    }
}
