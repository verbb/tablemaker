<?php
namespace verbb\tablemaker\models;

use verbb\tablemaker\helpers\TableValue;

use ArrayIterator;
use Traversable;

/**
 * A row of a field value. Reading a cell returns its column type's output value,
 * so rich-text element-link markers become current URLs, while `all()` keeps the
 * stored cell content.
 */
class TableRow extends DualAccessMap
{
    // Properties
    // =========================================================================

    // Linked to the table's own properties, so later changes to them reach its rows. Holding
    // the table itself would stop PHP comparing two tables, because each leads back to the other.
    private ?DualAccessMap $_columns = null;
    private ?int $_siteId = null;


    // Public Methods
    // =========================================================================

    public function __construct(array $items = [], ?TableMakerData $table = null)
    {
        parent::__construct($items);

        if ($table) {
            $this->_columns = &$table->columns;
            $this->_siteId = &$table->siteId;
        }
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
        if (!$this->_columns || $value === null || $value === '') {
            return $value;
        }

        $column = $this->_columns[$colId];

        if ($column instanceof DualAccessMap) {
            $column = $column->all();
        }

        if (!is_array($column)) {
            return $value;
        }

        return TableValue::columnType($column['type'] ?? '')->getOutputValue($value, $this->_siteId);
    }
}
