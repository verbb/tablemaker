<?php
namespace verbb\tablemaker\models;

use verbb\tablemaker\helpers\TableValue;

use ArrayIterator;
use Traversable;

/**
 * A row of a field value. Reading a rich-text cell converts its element-link
 * markers into current URLs, while `all()` keeps the stored cell content.
 */
class TableRow extends DualAccessMap
{
    // Properties
    // =========================================================================

    private ?TableMakerData $_table;


    // Public Methods
    // =========================================================================

    public function __construct(array $items = [], ?TableMakerData $table = null)
    {
        parent::__construct($items);

        $this->_table = $table;
    }

    public function &offsetGet(mixed $offset): mixed
    {
        // Copy rather than reference, so a resolved URL can't reach stored content.
        $value = parent::offsetGet($offset);
        $key = $this->keyForOffset($offset);

        if ($key !== null) {
            $value = $this->_resolveCell($key, $value);
        }

        return $value;
    }

    public function getIterator(): Traversable
    {
        $cells = [];

        foreach (parent::getIterator() as $key => $value) {
            $cells[$key] = $this->_resolveCell((string)$key, $value);
        }

        return new ArrayIterator($cells);
    }


    // Private Methods
    // =========================================================================

    private function _resolveCell(string $colId, mixed $value): mixed
    {
        if (!$this->_table || !is_string($value) || $value === '') {
            return $value;
        }

        $column = $this->_table->columns[$colId];

        if ($column instanceof DualAccessMap) {
            $column = $column->all();
        }

        if (!is_array($column) || TableValue::normalizeType($column['type'] ?? '') !== 'richtext') {
            return $value;
        }

        return TableValue::resolveRichTextLinks($value, $this->_table->siteId);
    }
}
