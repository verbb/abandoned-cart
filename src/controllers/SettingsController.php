<?php
namespace verbb\abandonedcart\controllers;

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\helpers\Duration;

use Craft;
use craft\fields\Lightswitch;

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
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $plugin = AbandonedCart::$plugin;
        $posted = $this->request->getBodyParam('settings', []);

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

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, array_replace($stored, $attributes))) {
            return $this->asModelFailure($settings, Craft::t('abandoned-cart', 'Couldn’t save settings.'), 'settings');
        }

        return $this->asSuccess(Craft::t('abandoned-cart', 'Settings saved.'));
    }
}
