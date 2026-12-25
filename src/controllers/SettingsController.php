<?php
namespace verbb\abandonedcart\controllers;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\helpers\Duration;

use Craft;
use craft\fields\Lightswitch;
use craft\services\ProjectConfig;

use yii\web\Response;

class SettingsController extends BaseAdminController
{
    // Public Methods
    // =========================================================================

    public function actionIndex(): Response
    {
        $settings = Craft::$app->getUrlManager()->getRouteParams()['settings'] ?? AbandonedCart::$plugin->getSettings();

        $consentFields = array_values(array_filter(Craft::$app->getFields()->getAllFields(), static fn($field): bool => $field instanceof Lightswitch));
        $consentFieldOptions = [
            ['label' => Craft::t('app', 'None'), 'value' => ''],
            ...array_map(static fn(Lightswitch $field): array => ['label' => $field->name, 'value' => $field->handle], $consentFields),
        ];

        // A consent field that was deleted or renamed still needs an option. Without one the browser selects None,
        // and saving the page for any other reason would turn consent off and email customers who never opted in.
        $consentFieldHandle = $settings->consentFieldHandle;

        if ($consentFieldHandle && !in_array($consentFieldHandle, array_column($consentFieldOptions, 'value'), true)) {
            // It may be the handle an order or user field layout gives a field, which the engine reads too.
            $consentField = AbandonedCart::$plugin->getRecoveries()->getConsentField($consentFieldHandle);

            $consentFieldOptions[] = [
                'label' => $consentField
                    ? Craft::t('abandoned-cart', '{name} ({handle})', ['name' => $consentField->name, 'handle' => $consentFieldHandle])
                    : Craft::t('abandoned-cart', '{handle} (not found)', ['handle' => $consentFieldHandle]),
                'value' => $consentFieldHandle,
            ];
        }

        return $this->renderTemplate('abandoned-cart/settings/index', [
            'settings' => $settings,
            'consentFieldOptions' => $consentFieldOptions,
            'configFileSettings' => $this->_getConfigFileSettings(),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $plugin = AbandonedCart::$plugin;
        $posted = $this->request->getBodyParam('settings', []);

        // A setting in `config/abandoned-cart.php` belongs to this environment. Its field is disabled, and it's ignored
        // here too, so saving the page never copies it into project config, which every environment shares.
        $posted = array_diff_key($posted, array_flip($this->_getConfigFileSettings()));

        foreach (['abandonedAfterMinutes', 'recoveryWindowMinutes', 'attributionWindowMinutes', 'contactLimitMinutes'] as $key) {
            if (isset($posted[$key])) {
                $posted[$key] = Duration::toMinutes($posted[$key]) ?? 0;
            }
        }

        foreach (['returningCustomersOnly', 'deliveryPaused'] as $key) {
            if (isset($posted[$key])) {
                $posted[$key] = (bool)$posted[$key];
            }
        }

        $settings = $plugin->getSettings();
        $settings->setAttributes($posted, false);

        if (!$settings->validate()) {
            return $this->asModelFailure($settings, Craft::t('abandoned-cart', 'Couldn’t save settings.'), 'settings');
        }

        $stored = Craft::$app->getPlugins()->getStoredPluginInfo('abandoned-cart')['settings'] ?? [];
        $attributes = array_intersect_key($settings->toArray(), array_flip(array_keys($posted)));
        $newSettings = array_replace($stored, $attributes);

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $newSettings)) {
            return $this->asModelFailure($settings, Craft::t('abandoned-cart', 'Couldn’t save settings.'), 'settings');
        }

        // Craft before 5.8.22 stores every setting on the model, not only the ones it's given, and later versions do when
        // they're given none. Take the others out again, as they can have the config file's values.
        $path = ProjectConfig::PATH_PLUGINS . '.abandoned-cart.settings';
        $projectConfig = Craft::$app->getProjectConfig();
        $projectConfig->set($path, array_intersect_key($projectConfig->get($path) ?? [], $newSettings));

        return $this->asSuccess(Craft::t('abandoned-cart', 'Settings saved.'));
    }


    // Private Methods
    // =========================================================================

    /**
     * The settings `config/abandoned-cart.php` sets for this environment, which Craft applies over the stored ones.
     * Null values are left out, as the fields' override warning leaves them out.
     */
    private function _getConfigFileSettings(): array
    {
        $config = Craft::$app->getConfig()->getConfigFromFile('abandoned-cart');

        return is_array($config) ? array_keys(array_filter($config, static fn($value): bool => $value !== null)) : [];
    }
}
