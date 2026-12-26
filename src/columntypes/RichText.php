<?php
namespace verbb\tablemaker\columntypes;

use verbb\tablemaker\base\ColumnType;
use verbb\tablemaker\fields\TableMakerField;
use verbb\tablemaker\helpers\TableValue;

use Craft;
use craft\helpers\Html;

/**
 * HTML cells edited with CKEditor. The type stays registered while CKEditor is
 * unavailable, so existing columns keep their label and sanitised content, and
 * editors fall back to a raw HTML textarea.
 */
class RichText extends ColumnType
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'richtext';
    }

    public static function displayName(): string
    {
        return Craft::t('tablemaker', 'Rich text');
    }

    public static function isSelectable(): bool
    {
        return TableMakerField::isCkeditorAvailable();
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        // The field input swaps in its CKEditor cell while CKEditor is available.
        return 'textarea';
    }

    public function normalizeValue(mixed $value, bool $fromRequest = false): mixed
    {
        if (is_array($value)) {
            return '';
        }

        if ($value === null) {
            return null;
        }

        return TableValue::sanitizeRichText((string)$value);
    }

    public function getOutputValue(mixed $value, ?int $siteId = null): mixed
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        return TableValue::resolveRichTextLinks($value, $siteId);
    }

    public function getCellHtml(mixed $value, ?int $siteId = null): string
    {
        $text = $this->cellText($value);

        if ($text === '' || is_bool($value)) {
            return $text;
        }

        $html = TableValue::resolveRichTextLinks(TableValue::sanitizeRichText($text), $siteId);
        $html = TableValue::resolveRichTextRefTags($html, $siteId);
        $html = Craft::$app->getElements()->parseRefs($html, $siteId);

        // Reference attributes are dynamic content, so enforce the same
        // rich-text policy after Craft has inserted their current values.
        return TableValue::sanitizeRichText($html);
    }

    public function getSearchKeywords(mixed $value): string
    {
        $text = parent::getSearchKeywords($value);

        if ($text === '') {
            return '';
        }

        // Keep words from separate paragraphs, list items and lines apart once their tags are removed.
        $text = preg_replace('/<br\b[^>]*>|<\/?(?:p|li|ul|ol)\b[^>]*>/i', '$0 ', $text) ?? $text;

        return trim(Html::decode(strip_tags($text)));
    }
}
