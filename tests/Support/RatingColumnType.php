<?php

declare(strict_types=1);

namespace Tests\Support;

use craft\helpers\Html;
use craft\helpers\Json;
use verbb\tablemaker\base\ColumnType;

/**
 * A column type registered the way a third-party plugin would, holding a
 * structured value edited by a JavaScript cell editor.
 */
final class RatingColumnType extends ColumnType
{
    public static int $inputAssetRegistrations = 0;

    public static function handle(): string
    {
        return 'tablemaker-test-rating';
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
        // GraphQL mutations send every cell as a string.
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
        self::$inputAssetRegistrations++;
    }
}
