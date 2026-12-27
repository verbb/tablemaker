# Changelog

## 5.3.1 - 2026-12-28

### Changed
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.
- Improved the performance of loading, saving and outputting tables with rich-text cells.
- Number cells are now text inputs, without step buttons or arrow-key steps, and numbers can be typed with the user’s own separators or a currency symbol.
- Custom column types now only get `$fromRequest` as `true` for values from the control panel or a GraphQL mutation, as documented, and not for plain lists set from PHP. Types that worked around this need the workaround removed.
- Encoding `rows` as JSON now gives the same values as looping over them. Use `rowsArray()` for the stored values, including the reference markers in rich-text element links.
- An empty table is now stored as nothing, and `serializeValue()` returns `null` for it.
- The editor now stops at Table Maker’s own limits of 1,000 rows and 100 columns when a field has no lower maximum.

### Fixed
- Fixed table rows on screen not matching the saved rows after dragging a row.
- Fixed tables on an entry’s other sites being replaced with older content when only another field was changed.
- Fixed drafts losing their whole table when an autosave went over the maximum table size. They now keep the last saved table, and can’t be published until the table fits.
- Fixed dates and times saved in Table Maker 5.0 changing to a different day or being cleared when an entry was saved in another language.
- Fixed tables losing column types and text after using “Copy value from site” when the field’s column types are restricted.
- Fixed tables showing another table’s rows, or older ones, after pressing Back in Chrome or Edge, and saving them with the next edit.
- Fixed tables being saved empty when set from another table’s `columns` and `rows` in PHP or Twig.
- Fixed changes to a duplicated entry’s table also affecting other copies made from the same entry in PHP.
- Fixed a fatal error when comparing two table values in PHP or Twig.
- Fixed inline rich-text edits being lost when the table was changed afterwards.
- Fixed text just typed in an inline rich-text cell being lost when applying a draft, closing Preview, or saving with some keyboard layouts.
- Fixed leaving the page straight after typing in an inline rich-text cell not showing a warning.
- Fixed the first click after editing a rich-text cell inline often being ignored.
- Fixed entry, category and asset links not being added to rich-text cells that are edited inline.
- Fixed an inline rich-text cell that was slow to open taking the focus, and what was being typed, from another field.
- Fixed keyboard focus being lost when tabbing from one inline rich-text cell to another.
- Fixed rich-text cells not opening in Safari when the top of the table was scrolled out of view.
- Fixed the rich-text cell editor sometimes opening without focus.
- Fixed opening and closing a rich-text cell without changing it creating a draft.
- Fixed turning off a **Rich Text Toolbar** button removing that formatting from existing cells when they’re opened.
- Fixed rich-text cells showing a CKEditor error when **Link** is turned off in the field’s **Rich Text Toolbar** setting.
- Fixed rich-text cells offering list styles that were lost when saving.
- Fixed text pasted from Google Docs into rich-text cells becoming bold.
- Fixed lists pasted from Word into rich-text cells becoming paragraphs.
- Fixed pasting text that includes a nested entry into a rich-text cell’s dialog doing nothing.
- Fixed query parameters being renamed or dropped from element links in rich-text cells.
- Fixed Craft reference tags not resolving when used as link addresses in rich-text cells.
- Fixed rich-text links showing an internal marker in their address when their link type is no longer registered.
- Fixed rich-text element links outputting their old URL and reference marker when rows are encoded as JSON.
- Fixed rich-text cells being edited left to right on Arabic, Hebrew, Persian and Urdu sites.
- Fixed rich-text cells overlapping the rows below them in Firefox.
- Fixed long rich-text cells being cut off in revisions and read-only fields.
- Fixed bulleted lists in rich-text cells not showing their bullets until the cell is opened.
- Fixed the toolbar scrolling out of view in longer rich-text cells, and **Link** not showing its form there.
- Fixed Escape closing a rich-text cell’s dialog and losing changes when a toolbar list or tooltip was open.
- Fixed the menu on a linked entry, category or asset opening behind a rich-text cell’s dialog.
- Fixed toolbar tooltips being hidden or out of place in a rich-text cell’s dialog.
- Fixed CKEditor’s keyboard help being cut off when it’s opened from a rich-text cell’s dialog.
- Fixed Escape in a table dialog, row menu or date cell also closing the slideout or Preview behind it.
- Fixed Cmd+S and Ctrl+S in a table dialog saving the entry without the dialog’s changes.
- Fixed keyboard focus being lost after closing a table dialog with **Done** or **Cancel**.
- Fixed keyboard focus being lost after adding or deleting a row, column or dropdown option.
- Fixed entries failing to save after a checkbox or lightswitch column was changed to Number.
- Fixed cells saying “true” or “false” after a checkbox or lightswitch column was changed to a text column.
- Fixed text in Number columns, such as formatted numbers pasted from a spreadsheet, looking blank.
- Fixed numbers typed with separators or currency symbols being saved as blank in Firefox.
- Fixed numbers changing when scrolling over a focused Number cell in Chrome, or when clicking a Number cell in a narrow column.
- Fixed rows pasted into Time and Dropdown cells overwriting dates in another column.
- Fixed rows not being pasted into Time cells in Firefox, or Date and Time cells in Safari.
- Fixed typing a time such as “2:30 PM”, or a dropdown option with a space in its name, choosing a different option.
- Fixed times in the user’s own format being saved 12 hours out, or left blank, when they’re pasted or their column is changed to Time.
- Fixed Time and Dropdown cells keeping their list open after tabbing out of them.
- Fixed the calendar in date cells ignoring a user’s **Week Start Day** preference.
- Fixed Color cells cutting off the last digit of a pasted color that starts with `#`.
- Fixed Dropdown and Number cells losing their value when set from another field’s option value.
- Fixed dropdown options saving blank values when a list of labels was pasted in.
- Fixed dropdown options being lost when a column’s type is changed and changed back.
- Fixed columns with no alignment being set to left when a table is edited.
- Fixed a draft being created when opening an entry whose table contained a line separator character.
- Fixed rows not being draggable after their Matrix block was moved.
- Fixed merged cells missing from table values output as JSON.
- Fixed the GraphQL `default` field returning `null` for dropdown options that aren’t the default.
- Fixed text next to a merged cell being deleted when columns are changed from PHP.
- Fixed search keywords for rich-text cells running words from separate paragraphs, lines and list items together.
- Fixed `:empty:` and `:notempty:` queries giving wrong results for entries with an empty table. Run `resave/entries` to include tables that are already saved.
- Fixed Craft’s Find and Replace utility skipping table cells containing slashes, accents or other non-ASCII characters. Run `resave/entries` to include tables that are already saved.
- Fixed Craft’s `defineKeywords` field event not firing for Table Maker fields.
- Fixed custom column types converting stored cell values again each time a table was loaded or saved.
- Fixed a custom column type’s options being deleted when a table was saved while the type wasn’t registered.
- Fixed new rows ignoring a custom column type’s default value when the type has options.
- Fixed new rows showing a custom column type’s stored default instead of its editor value.
- Fixed custom column type editors still showing in cells covered by a merged cell.
- Fixed custom column editors appearing more than once in a cell when they set a value while rendering.
- Fixed new columns changing to rich text when a field only allowed rich text and CKEditor was unavailable.
- Fixed the **Rich Text Link Types** setting being reset when a field was saved while CKEditor was unavailable.
- Fixed rich-text link types and toolbar buttons going back to their defaults when every option was unchecked.
- Fixed width and alignment controls disappearing from fields that were last saved before Table Maker 4.0.15 or 5.0.4.
- Fixed most table cells, and the caption, having no accessible name.
- Fixed the field’s name, instructions and errors not being connected to the table for screen readers.
- Fixed the table editor not using translations for **Configure**, **Merge cells** and its other text.

## 5.3.0 - 2026-12-11

### Added
- Added merged cells, so a cell can span several columns. Turn on the new **Enable Merged Cells** field setting, then choose **Merge cells** in a row’s actions menu. The generated table outputs spans as `colspan` attributes, and templates and GraphQL can read them through `colspan()`, `colspans` and the GraphQL `colspans` field ([#63](https://github.com/verbb/tablemaker/issues/63)).
- Added the `registerColumnTypes` event, so modules and plugins can register their own column types with custom storage, validation, rendering and control panel cell editors ([#65](https://github.com/verbb/tablemaker/issues/65)).

### Fixed
- Fixed an error when saving a Table Maker field’s settings while CKEditor isn’t installed.

## 5.2.1 - 2026-12-05

### Fixed
- Fixed rich-text element links outputting their reference marker instead of the element’s current URL when templates or GraphQL queries build tables from `rows` ([#86](https://github.com/verbb/tablemaker/issues/86)).

## 5.2.0 - 2026-11-29

### Added
- Added the `registerRichTextLinkTypes` event, so modules and plugins can add their own element types to rich-text cell links ([#85](https://github.com/verbb/tablemaker/issues/85)).

## 5.1.8 - 2026-11-10

### Added
- Added a **Rich Text Toolbar** field setting to choose the formatting buttons in rich-text cells, with new underline, strikethrough, subscript, superscript and inline code options ([#84](https://github.com/verbb/tablemaker/issues/84)).

### Fixed
- Fixed rich-text element links retaining outdated URLs and reference fragments in rendered tables ([#84](https://github.com/verbb/tablemaker/issues/84)).

## 5.1.7 - 2026-11-05

### Removed
- Remove npm audit from the test workflow.

## 5.1.6 - 2026-11-01

### Changed
- Standardise PHP test runtimes and CI checks.

## 5.1.5 - 2026-10-22

### Changed
- Updated Markdown-it to 14.3.3 and the frontend build toolchain to Vite 8.3.4.

## 5.1.4 - 2026-10-15

### Added
- Add Craft CKEditor’s native “Open in new tab?” option to all Rich text cell links ([#74](https://github.com/verbb/tablemaker/issues/74)).

### Fixed
- Fix Rich text link popovers hiding the editor content and clipping link type menus in the cell modal.
- Fix dismissing a Rich text link popover also closing the cell modal.

## 5.1.3 - 2026-10-05

### Fixed
- Fixed a medium-severity cross-site scripting vulnerability.
- Fixed a low-severity content integrity vulnerability.

## 5.1.2 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

## 5.1.1 - 2026-09-30

### Added
- Add configurable Entry, Category, and Asset link selectors to Rich text cells, with Craft reference tags resolved in rendered table HTML ([#71](https://github.com/verbb/tablemaker/issues/71)).

### Fixed
- Fix the Rich text link toolbar action failing to show its link editor, including on long, deeply nested entry pages ([#71](https://github.com/verbb/tablemaker/issues/71)).
- Only offer the **Rich text** column type when CKEditor 5.0 or later is installed and enabled, preventing CKEditor 4.x installations from attempting to load unavailable editor modules ([#70](https://github.com/verbb/tablemaker/issues/70)).

## 5.1.0 - 2026-09-29

### Added
- Add an optional **Rich text** column type when Craft's CKEditor plugin is installed and enabled, with modal or single-cell inline editing, formatted previews, and a raw-HTML fallback when CKEditor is unavailable ([#69](https://github.com/verbb/tablemaker/issues/69)).
- Add **Row heading** column type (Craft Table parity): editable in the CP, rendered as `<th scope="row">` in `.table` HTML ([#6](https://github.com/verbb/tablemaker/issues/6)).
- Add optional per-value table **caption** field ([#60](https://github.com/verbb/tablemaker/issues/60)).
- Add GraphQL mutation input for Table Maker values (`columns` + `rows` + optional `caption`) and expose column options in queries ([#33](https://github.com/verbb/tablemaker/issues/33)).
- Paste spreadsheet TSV into the content grid from the focused cell; rows expand within max-row limits ([#7](https://github.com/verbb/tablemaker/issues/7)).
- Insert row above/below from the row actions menu ([#20](https://github.com/verbb/tablemaker/issues/20)).
- Confirm before deleting a column in the Edit columns dialog ([#58](https://github.com/verbb/tablemaker/issues/58)).
- Add field setting to restrict which column types editors can choose, with an “All” (`*`) default ([#53](https://github.com/verbb/tablemaker/issues/53)).
- Add field settings for min/max rows and min/max columns ([#38](https://github.com/verbb/tablemaker/issues/38)).
- Add a field setting for placing the Configure button in the field header or the table actions header, with automatic placement for fields without labels.
- Allow passing an attributes array to `.table` HTML output ([#4](https://github.com/verbb/tablemaker/issues/4)).

### Changed
- Now requires Craft CMS 5.6+.
- Rebuild the field input UI with [Plugin Kit](https://docs.verbb.io/plugin-kit/web/) web components and move column configuration into a modal.
- Change the PHP value and storage layer to use stable `colN`/`rowN` keys, retain legacy positional access, and generate `.table` HTML lazily instead of persisting it.
- Disable the optional width and alignment columns by default for new fields.
- Expand the documentation for table setup, column choices, template changes, GraphQL, and upgrading from Table Maker 5.0.

### Fixed
- Fixed a medium-severity denial-of-service vulnerability.
- Fix headings and cells not being HTML-encoded in `.table` output.
- Fix GraphQL column type registry lookup.
- Preserve column widths and alignment when their editing controls are hidden.
- Preserve multiline whitespace and exact dropdown values when editing and saving tables.
- Fix cloning / Neo block duplicate saves failing with undefined column keys when dropdown options were missing ([#61](https://github.com/verbb/tablemaker/issues/61)).
- Fix Date/Time cells wiping or showing invalid empty values when editing columns; store `Y-m-d` / `H:i` for CP round-trip ([#54](https://github.com/verbb/tablemaker/issues/54)).

### Removed
- Remove the Column Label, Column Instructions, Add Column Label, Row Label, and Row Instructions field settings; use the field label and instructions for row context instead.

## 5.0.10 - 2026-08-20

### Fixed
- Fix Date column values becoming invalid when changing column width or alignment. #68.

## 5.0.9 - 2026-04-29

### Fixed
- Fix an error in Craft 5.9+.

## 5.0.8 - 2026-03-15

### Fixed
- Fix alignment options not working correctly.

## 5.0.7 - 2026-02-13

### Fixed
- Fix an error when querying Table Maker fields via GraphQL, where `type` did not exist on a column definition.

## 5.0.6 - 2025-07-18

### Changed
- Update English translations.

### Fixed
- Fix Date and Time column values in GraphQL.

## 5.0.5 - 2025-03-04

### Fixed
- Fix an error when normalizing columns.

## 5.0.4 - 2025-02-02

### Added
- Add the ability to enable/disable the Width and Alignment columns for the Column table.
- Add placeholders in field settings for default values.

### Fixed
- Fix an error when querying Table Maker fields with Date or Time columns.
- Fix output of Multi-Line cell type values.
- Fix output of Date cell type values.
- Fix validation for some cell types.

## 5.0.3 - 2024-10-09

### Fixed
- Fix email validation for cell value.

## 5.0.2 - 2024-09-04

### Fixed
- Fix an error when trying to validate column values.
- Fix an issue where Tablemaker JS wasn’t re-initialized when toggling Matrix blocks collapsed state.

## 5.0.1 - 2024-08-11

### Changed
- Update English translations.

### Fixed
- Fix an error when initializing the field in some instances.

## 5.0.0 - 2024-05-12

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.

### Fixed
- Fix an error in Craft 4.6.0 where dropdown column options weren’t saving correctly.

## 4.0.18 - 2026-03-15

### Fixed
- Fix alignment options not working correctly.

## 4.0.17 - 2025-07-18

### Changed
- Update English translations.

## 4.0.16 - 2025-03-04

### Fixed
- Fix an error when normalizing columns.

## 4.0.15 - 2025-02-02

### Added
- Add the ability to enable/disable the Width and Alignment columns for the Column table.
- Add placeholders in field settings for default values.

### Fixed
- Fix an error when querying Table Maker fields with Date or Time columns.

## 4.0.14 - 2024-10-09

### Fixed
- Fix email validation for cell value.

## 4.0.13 - 2024-09-04

### Fixed
- Fix an error when trying to validate column values.

## 4.0.12 - 2024-08-12

### Changed
- Update English translations.

### Fixed
- Fix an error when initializing the field in some instances.

## 4.0.11 - 2024-04-29

### Changed
- Update English translations.

### Fixed
- Fix an error when initializing the field in some instances.

## 4.0.10 - 2024-03-26

### Fixed
- Fix an error in Craft 4.6.0 where dropdown column options weren’t saving correctly.

## 4.0.9 - 2024-03-04

### Fixed
- Fix an error when trying to access columns for the field on an empty element.

## 4.0.8 - 2024-01-30

### Added
- Add `type` to `columns` for GQL queries.

### Fixed
- Fix Dropdown columns not showing their options settings on-load.
- Fix an error when removing a Dropdown column.
- Fix an error when removing columns.

## 4.0.7 - 2023-10-25

### Fixed
- Fix an error with type settings for the field.

## 4.0.6 - 2023-04-21

### Fixed
- Fix an error with GraphQL when querying an empty field.

## 4.0.5 - 2023-04-21

### Fixed
- Fix an error with GraphQL when querying an empty field.

## 4.0.4 - 2023-02-22

### Fixed
- Improve typing sluggishness for large Table Maker fields.

## 4.0.3 - 2022-08-09

### Fixed
- Fix an incompatibility with Vizy.

## 4.0.2 - 2022-07-06

### Added
- Add GraphQL support (thanks @mattstein).

## 4.0.1 - 2022-06-21

### Changed
- Now requires Table Maker `3.0.0` in order to update from Craft 3.

### Removed
- Removed Craft 2 migration.

## 4.0.0 - 2022-06-20

### Changed
- Now requires PHP `8.0.2+`.
- Now requires Craft `4.0.0+`.

## 3.0.4 - 2022-08-09

### Fixed
- Fix an incompatibility with Vizy.

## 3.0.3 - 2022-07-31

### Added
- Add changelog notice when updating.

## 3.0.2 - 2022-07-06

### Added
- Add GraphQL support (thanks @mattstein).

### Fixed
- Fix an error when running the Craft 2 migration on an already Craft 3 updated install.

## 3.0.1 - 2022-06-20

### Added
- Add Craft 2 migration (thanks @jamesmacwhite).
- New icon.

## 3.0.0 - 2022-06-04

> {note} The plugin’s package name has changed to `verbb/tablemaker`. Table Maker will need be updated to 3.0 from a terminal, by running `composer require verbb/tablemaker && composer remove supercool/tablemaker`.

### Changed
- Migration to `verbb/tablemaker`.
- Now requires Craft 3.7+.

## 2.0.1 - 2018-07-06

### Fixed
- Fixed an error caused by deleting a column when there are mulitple columns and the deleted column is not the last one.

## 2.0.0 - 2018-04-12

### Added
- Initial Craft CMS 3 release
