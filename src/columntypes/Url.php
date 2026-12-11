<?php
namespace verbb\tablemaker\columntypes;

use Craft;
use craft\validators\UrlValidator;

class Url extends SingleLineText
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'url';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'URL');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'url';
    }

    public function validateValue(mixed $value, ?string &$error = null): bool
    {
        $validator = new UrlValidator();
        $validator->message = str_replace('{attribute}', '{value}', (string)$validator->message);

        return $validator->validate($value, $error);
    }
}
