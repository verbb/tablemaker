<?php
namespace verbb\tablemaker\models;

use WeakMap;

/**
 * A table as it was read, with its cells as their column types returned them. It's kept outside the
 * object, so PHP doesn't count it as a difference when it compares two tables.
 */
final class NormalizedCells
{
    // Static Properties
    // =========================================================================

    private static ?WeakMap $_cells = null;


    // Public Methods
    // =========================================================================

    public function __construct(?array $columns = null, array $rows = [], string $caption = '', array $colspans = [])
    {
        self::$_cells ??= new WeakMap();
        self::$_cells[$this] = [$columns, $rows, $caption, $colspans];
    }

    public function __serialize(): array
    {
        return self::$_cells[$this] ?? [];
    }

    public function __unserialize(array $data): void
    {
        $this->__construct(...$data);
    }

    public function matches(string $rowId, string $colId, string $type, mixed $value): bool
    {
        // A copy made by another library doesn't have any, so its cells are checked again.
        [$columns, $rows] = self::$_cells[$this] ?? [null, []];

        return isset($rows[$rowId][$colId])
            && $rows[$rowId][$colId] === $value
            && ($columns[$colId]['type'] ?? null) === $type;
    }

    /** Whether a table differs from this one. A table that was never read has nothing to differ from. */
    public function differs(array $columns, array $rows, string $caption, array $colspans): bool
    {
        $known = self::$_cells[$this] ?? [null];

        return $known[0] !== null && $known !== [$columns, $rows, $caption, $colspans];
    }
}
