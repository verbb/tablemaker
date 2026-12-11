<?php
namespace verbb\tablemaker\columntypes;

use Craft;

use yii\validators\EmailValidator;

class Email extends SingleLineText
{
    // Static Methods
    // =========================================================================

    public static function handle(): string
    {
        return 'email';
    }

    public static function displayName(): string
    {
        return Craft::t('app', 'Email');
    }


    // Public Methods
    // =========================================================================

    public function getInputType(): string
    {
        return 'email';
    }

    public function validateValue(mixed $value, ?string &$error = null): bool
    {
        $validator = new EmailValidator();
        $validator->message = str_replace('{attribute}', '{value}', (string)$validator->message);

        return $validator->validate($value, $error);
    }
}
