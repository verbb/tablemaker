<?php
namespace verbb\tablemaker\models;

/**
 * A submitted table that was too large to accept. It reads as the last saved
 * table, when there is one, and carries the errors to show on validation.
 */
final class RejectedTableData extends TableMakerData
{
    // Properties
    // =========================================================================

    public ?TableMakerData $savedData = null;


    // Public Methods
    // =========================================================================

    public function __construct(private array $_validationErrors, ?TableMakerData $savedData = null)
    {
        parent::__construct(
            $savedData?->columnsArray() ?? [],
            $savedData?->rowsArray() ?? [],
            $savedData?->caption ?? '',
            $savedData?->colspansArray() ?? [],
        );

        $this->savedData = $savedData;
        $this->siteId = $savedData?->siteId;
    }

    public function validationErrors(): array
    {
        return $this->_validationErrors;
    }
}
