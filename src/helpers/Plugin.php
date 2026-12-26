<?php
namespace verbb\tablemaker\helpers;

use verbb\tablemaker\TableMaker;
use verbb\tablemaker\web\assets\field\TableMakerAsset;

use Craft;

class Plugin
{
    // Static Methods
    // =========================================================================

    public static function registerAsset(string $path): void
    {
        $viteService = TableMaker::$plugin->getVite();

        $scriptOptions = [
            'depends' => [
                TableMakerAsset::class,
            ],
            'onload' => null,
        ];

        $styleOptions = [
            'depends' => [
                TableMakerAsset::class,
            ],
        ];

        $viteService->register($path, false, $scriptOptions, $styleOptions);

        // Provide nice build errors - only in dev
        if ($viteService->devServerRunning()) {
            $viteService->register('@vite/client', false);
        }
    }

    public static function registerFieldAssets(): void
    {
        // `Craft.t()` only knows the messages registered here, so send everything the field input uses.
        $view = Craft::$app->getView();
        $view->registerTranslations('tablemaker', array_keys(require dirname(__DIR__) . '/translations/en/tablemaker.php'));
        $view->registerTranslations('app', [
            'Add an option',
            'Default',
            'Default?',
            'Define the available options.',
            'Dropdown Options',
            'Open in new tab?',
            'Option Label',
            'Value',
        ]);

        // Register the Plugin Kit web components before the field app mounts, so custom
        // element upgrades are page-level asset work rather than per-field init work.
        self::registerAsset('field/src/js/plugin-kit-register.ts');
        self::registerAsset('field/src/js/tablemaker.ts');
    }
}
