# Custom Column Types

Table Maker comes with column types for text, numbers, dates, dropdowns and more. A custom column type adds your own choice to **Configure**, such as a star rating, a product picker or a value from another plugin. Each type decides how its cells are stored, validated, rendered in tables and edited in the control panel.

This guide builds a Rating type. Its cells hold a number of stars and a short note, and editors fill them in with a small JavaScript cell editor.

## Create the Column Type Class

A column type is a PHP class that extends `verbb\tablemaker\base\ColumnType`. The base class handles plain text values, so a type only overrides the methods it needs.

```php
<?php
namespace modules\sitemodule\columntypes;

use craft\helpers\Html;
use craft\helpers\Json;
use modules\sitemodule\assets\RatingAsset;
use verbb\tablemaker\base\ColumnType;

class Rating extends ColumnType
{
    public static function handle(): string
    {
        return 'site-rating';
    }

    public static function displayName(): string
    {
        return 'Rating';
    }

    public function getInputType(): string
    {
        return 'custom';
    }

    public function getDefaultValue(array $column = []): mixed
    {
        return ['stars' => 0, 'note' => ''];
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        // GraphQL mutations send each cell as a string.
        if (is_string($value)) {
            $value = Json::decodeIfJson($value);
        }

        if (!is_array($value)) {
            return null;
        }

        return [
            'stars' => (int)($value['stars'] ?? 0),
            'note' => trim((string)($value['note'] ?? '')),
        ];
    }

    public function validateValue(mixed $value, ?string &$error = null): bool
    {
        if ($value['stars'] < 1 || $value['stars'] > 5) {
            $error = 'Ratings need between 1 and 5 stars.';

            return false;
        }

        return true;
    }

    public function getCellHtml(mixed $value, ?int $siteId = null): string
    {
        if (!is_array($value)) {
            return '';
        }

        return Html::tag('span', str_repeat('★', $value['stars']), ['title' => $value['note']]);
    }

    public function getSearchKeywords(mixed $value): string
    {
        return is_array($value) ? $value['note'] : '';
    }

    public function registerInputAssets(): void
    {
        \Craft::$app->getView()->registerAssetBundle(RatingAsset::class);
    }
}
```

The handle is saved as each column’s `type`, and existing columns find their type through it. Use lowercase letters, numbers, hyphens and underscores, start with a letter, and keep it stable. Prefix it with your plugin or module name so it can’t clash with another type.

Return `false` from the static `isSelectable()` method to hide the type from **Configure** when it can’t be used, such as when a plugin it relies on is disabled. Columns that already use the type keep it.

## Register the Column Type

Table Maker finds column types through the `registerColumnTypes` event. Register your class from your module or plugin’s `init()` method.

```php
use craft\events\RegisterComponentTypesEvent;
use modules\sitemodule\columntypes\Rating;
use verbb\tablemaker\fields\TableMakerField;
use yii\base\Event;

Event::on(TableMakerField::class, TableMakerField::EVENT_REGISTER_COLUMN_TYPES, function(RegisterComponentTypesEvent $event) {
    $event->types[] = Rating::class;
});
```

The type then appears in each Table Maker field’s **Allowed Column Types** setting. Fields set to **All** offer it in **Configure** straight away.

Table Maker ignores a registration whose class doesn’t implement `verbb\tablemaker\base\ColumnTypeInterface` or whose handle isn’t valid, and logs a warning. A handle that’s already registered keeps its first class, so a custom type can’t replace a built-in one.

## Edit Cells With a Built-In Input

A type doesn’t need JavaScript when one of Table Maker’s own inputs suits its values. Return one of these from `getInputType()`:

| Input | Editor |
| --- | --- |
| `text` | Single-line text |
| `textarea` | Multi-line text |
| `number` | Number |
| `email` | Email address |
| `url` | URL |
| `select` | Dropdown of the column’s options |
| `checkbox` | Checkbox |
| `lightswitch` | Lightswitch |
| `color` | Color picker |
| `date` | Date picker |
| `time` | Time picker |
| `custom` | A JavaScript cell editor registered for the type |

Return `true` from `hasOptions()` to give columns of your type a list of options, edited in **Configure** like the Dropdown type’s. A `select` input offers those options, and a `custom` editor receives them.

## Edit Cells With a JavaScript Editor

A `custom` input renders the cell with an editor registered for the type’s handle. Register it from a script in an asset bundle, which `registerInputAssets()` loads whenever a field input that can use the type is shown.

```php
<?php
namespace modules\sitemodule\assets;

use craft\web\AssetBundle;

class RatingAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__ . '/dist';
        $this->js = ['rating.js'];

        parent::init();
    }
}
```

Push the editor onto `window.TableMakerColumnTypes`. This works whether your script runs before or after Table Maker’s own scripts.

```js
window.TableMakerColumnTypes = window.TableMakerColumnTypes || [];

window.TableMakerColumnTypes.push({
    handle: 'site-rating',

    render(context) {
        const element = document.createElement('div');
        const stars = document.createElement('select');
        const note = document.createElement('input');

        [0, 1, 2, 3, 4, 5].forEach((count) => {
            stars.append(new Option(`${count} stars`, String(count)));
        });

        note.type = 'text';
        note.placeholder = 'Note';
        stars.disabled = context.disabled;
        note.disabled = context.disabled;

        const save = () => context.setValue({ stars: Number(stars.value), note: note.value });

        stars.addEventListener('change', save);
        note.addEventListener('input', save);
        element.append(stars, note);
        this.update(element, context);

        return element;
    },

    update(element, context) {
        const [stars, note] = element.children;

        stars.value = String(context.value?.stars ?? 0);
        note.value = context.value?.note ?? '';
    },
});
```

Each definition has these properties:

- `handle` matches the PHP class’s `handle()`.
- `render(context)` builds the editor for one cell and returns its element.
- `update(element, context)` is optional. Table Maker calls it when a cell’s value changes outside the editor, such as after an undo. Without it, the cell is rendered again.
- `destroy(element)` is optional. Table Maker calls it when the cell is removed, so you can clean up listeners or third-party widgets.

The `context` object describes the cell:

- `value` is the cell’s current value, as `getEditorValue()` returned it.
- `rowId` is the row’s ID, such as `row0`.
- `column` holds the column’s `id`, `heading`, `type` and `options`.
- `disabled` is `true` when the field is read-only. Table Maker renders the cell again when it changes.
- `setValue(value)` saves a new value for the cell. It’s submitted with the rest of the table.

Once Table Maker’s scripts have loaded, `Craft.TableMaker.registerColumnType(definition)` registers a definition too.

## Store Structured Values

Cells can hold strings, numbers, booleans or arrays. Table Maker passes the stored value through `normalizeValue()` when the field loads, and saves the result of `serializeValue()`.

The value handed to the cell editor comes from `getEditorValue()`. It must match what the editor submits back unchanged, otherwise opening an entry creates a provisional draft. The default method passes arrays straight through for `custom` inputs, so a type that keeps its values as arrays rarely needs to change it.

Templates read cell values from `getOutputValue()`, so `row.col0` in the Rating example is an array with `stars` and `note` keys.

GraphQL `rows` lists every cell as a string. Arrays are encoded as JSON, such as `{"stars":4,"note":"Great"}`, and you can change this with `getGqlValue()`. Mutations also send cells as strings, so decode JSON in `normalizeValue()` when your type stores arrays.

## When a Type Is No Longer Registered

If a module or plugin stops registering a type, Table Maker keeps its columns and their saved values. Tables are still saved exactly as they were stored.

- Rendered tables show the type’s cells as empty.
- Templates and GraphQL receive the stored values.
- The control panel shows each cell as a read-only preview. Its values can’t be changed until the type is registered again.
- The type stays in each field’s **Allowed Column Types** setting, but new columns can’t use it.

The same preview appears if a type uses a `custom` input but its JavaScript editor hasn’t been registered.

## Methods

These are the methods a column type can override. The base `ColumnType` class provides a default for each, apart from `handle()` and `displayName()`.

::: reference
### `handle()`

**Returns:** `string`

The handle saved as each column’s `type`. This static method is required.
:::

::: reference
### `displayName()`

**Returns:** `string`

The type’s name in **Configure** and the **Allowed Column Types** setting. This static method is required.
:::

::: reference
### `isSelectable()`

**Returns:** `bool`

Whether editors can choose the type for new columns. Defaults to `true`.
:::

::: reference
### `getInputType()`

**Returns:** `string`

The input used to edit cells in the control panel. Defaults to `text`.
:::

::: reference
### `hasOptions()`

**Returns:** `bool`

Whether columns of the type have a list of options. Defaults to `false`.
:::

::: reference
### `isRowHeading()`

**Returns:** `bool`

Whether cells render as `<th scope="row">` instead of `<td>`. Defaults to `false`.
:::

::: reference
### `getDefaultValue(array $column = [])`

**Returns:** `mixed`

The value for cells in new rows. Defaults to an empty string.
:::

::: reference
### `normalizeValue(mixed $value, bool $fromRequest = false)`

**Returns:** `mixed`

Turns a stored or submitted value into the value held in memory. `$fromRequest` is `true` for values from the control panel or a GraphQL mutation. Defaults to the value as given.
:::

::: reference
### `serializeValue(mixed $value)`

**Returns:** `mixed`

The value to save. Defaults to the normalized value.
:::

::: reference
### `validateValue(mixed $value, ?string &$error = null)`

**Returns:** `bool`

Whether a cell’s value is valid when the element is saved. Set `$error` to the message shown on the field. Empty cells skip validation. Defaults to `true`.
:::

::: reference
### `getEditorValue(mixed $value)`

**Returns:** `mixed`

The value handed to the control panel cell editor.
:::

::: reference
### `getOutputValue(mixed $value, ?int $siteId = null)`

**Returns:** `mixed`

The value templates and GraphQL read from a row. Defaults to the stored value.
:::

::: reference
### `getCellHtml(mixed $value, ?int $siteId = null)`

**Returns:** `string`

The cell’s contents in the rendered `table`. Return safe HTML, encoding any text you output. Defaults to the encoded value.
:::

::: reference
### `getSearchKeywords(mixed $value)`

**Returns:** `string`

Text added to the element’s search keywords. Defaults to the value for strings and numbers, and nothing otherwise.
:::

::: reference
### `getGqlValue(mixed $value)`

**Returns:** `string|null`

The cell’s value in GraphQL `rows`. Receives the output value. Defaults to the value as a string, with arrays encoded as JSON.
:::

::: reference
### `registerInputAssets()`

**Returns:** `void`

Registers asset bundles the cell editor needs. Table Maker calls it whenever a field input that can use the type is shown.
:::
