<?php
namespace verbb\tablemaker\services;

use verbb\tablemaker\TableMaker;
use verbb\tablemaker\base\ColumnTypeInterface;
use verbb\tablemaker\columntypes\Checkbox;
use verbb\tablemaker\columntypes\Color;
use verbb\tablemaker\columntypes\Date;
use verbb\tablemaker\columntypes\Dropdown;
use verbb\tablemaker\columntypes\Email;
use verbb\tablemaker\columntypes\Lightswitch;
use verbb\tablemaker\columntypes\Missing;
use verbb\tablemaker\columntypes\MultiLineText;
use verbb\tablemaker\columntypes\Number;
use verbb\tablemaker\columntypes\RichText;
use verbb\tablemaker\columntypes\RowHeading;
use verbb\tablemaker\columntypes\SingleLineText;
use verbb\tablemaker\columntypes\Time;
use verbb\tablemaker\columntypes\Url;
use verbb\tablemaker\fields\TableMakerField;
use verbb\tablemaker\helpers\TableValue;

use craft\base\Component;
use craft\events\RegisterComponentTypesEvent;

use yii\base\Event;

/**
 * Collects the built-in and registered column types once per request. Every
 * cell is normalized through its type, so the event can't run for each lookup.
 */
class ColumnTypes extends Component
{
    // Constants
    // =========================================================================

    /** Lowercase so handles survive {@see TableValue::normalizeType()} unchanged. */
    public const HANDLE_PATTERN = '/^[a-z][a-z0-9_-]*$/';


    // Properties
    // =========================================================================

    private ?array $_columnTypes = null;
    private ?Missing $_missingColumnType = null;


    // Public Methods
    // =========================================================================

    /**
     * All registered column types, keyed by handle, including types that aren't
     * selectable right now (such as rich text while CKEditor is unavailable).
     */
    public function getAllColumnTypes(): array
    {
        if ($this->_columnTypes !== null) {
            return $this->_columnTypes;
        }

        $event = new RegisterComponentTypesEvent([
            'types' => [
                Checkbox::class,
                Color::class,
                Date::class,
                Dropdown::class,
                Email::class,
                Lightswitch::class,
                MultiLineText::class,
                Number::class,
                RichText::class,
                RowHeading::class,
                SingleLineText::class,
                Time::class,
                Url::class,
            ],
        ]);

        Event::trigger(TableMakerField::class, TableMakerField::EVENT_REGISTER_COLUMN_TYPES, $event);

        $columnTypes = [];

        foreach ($event->types as $class) {
            if (!is_string($class) || !is_subclass_of($class, ColumnTypeInterface::class)) {
                TableMaker::warning('Ignoring column type “{class}” because it doesn’t implement {interface}.', [
                    'class' => is_string($class) ? $class : get_debug_type($class),
                    'interface' => ColumnTypeInterface::class,
                ]);

                continue;
            }

            $handle = $class::handle();

            if (!preg_match(self::HANDLE_PATTERN, $handle)) {
                TableMaker::warning('Ignoring column type “{class}” because its handle “{handle}” isn’t lowercase letters, numbers, hyphens and underscores.', [
                    'class' => $class,
                    'handle' => $handle,
                ]);

                continue;
            }

            // The first registration wins, so a handler can't silently replace a
            // type that existing columns rely on. Remove a class to replace it.
            if (isset($columnTypes[$handle])) {
                TableMaker::warning('Ignoring column type “{class}” because “{handle}” is already registered by {existing}.', [
                    'class' => $class,
                    'handle' => $handle,
                    'existing' => $columnTypes[$handle]::class,
                ]);

                continue;
            }

            $columnTypes[$handle] = new $class();
        }

        return $this->_columnTypes = $columnTypes;
    }

    public function hasColumnType(string $handle): bool
    {
        return isset($this->getAllColumnTypes()[TableValue::normalizeType($handle)]);
    }

    /**
     * The column type for a handle. Unregistered handles get the shared
     * {@see Missing} type, which keeps their cells unchanged.
     */
    public function getColumnType(string $handle): ColumnTypeInterface
    {
        return $this->getAllColumnTypes()[TableValue::normalizeType($handle)]
            ?? ($this->_missingColumnType ??= new Missing());
    }

    /**
     * Collect the types again, for event handlers attached after the first lookup.
     */
    public function reset(): void
    {
        $this->_columnTypes = null;
    }
}
