<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\PresetsController;
use verbb\abandonedcart\models\Preset;

use craft\elements\User;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * The preset editor's HTML as an admin sees it after choosing Add an Email twice. Craft's control panel layout needs a
 * web session, so a bare layout stands in for it, and the added emails are made from the page's `<template>` the way
 * `presets.ts` makes them.
 */
function presetEditorWithTwoAddedEmails(Preset $preset): string
{
    $app = Craft::$app;
    $general = $app->getConfig()->getGeneral();
    $user = new User(['username' => 'preset-editor-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($user, false))->toBeTrue();

    $originalAllowAdminChanges = $general->allowAdminChanges;
    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $originalController = $app->controller;

    $general->allowAdminChanges = true;
    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($user);

    try {
        // The template's `{% requireAdmin %}` tag checks the current controller.
        $app->controller = new PresetsController('presets', AbandonedCart::$plugin);
        $page = $app->controller->actionEdit(null, $preset)->getBehavior(TemplateResponseBehavior::NAME);
        $view = $app->getView();
        $layout = $view->getTwig()->createTemplate('{% block content %}{% endblock %}');
        $html = $view->renderTemplate($page->template, ['parentLayout' => $layout, 'currentUser' => $user] + $page->variables, View::TEMPLATE_MODE_CP);
    } finally {
        $app->controller = $originalController;
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
        $general->allowAdminChanges = $originalAllowAdminChanges;
    }

    return preg_replace_callback(
        '#<template data-ac-preset-email-template>(.*?)</template>#s',
        fn(array $template): string => str_replace('__KEY__', 'new1', $template[1]) . str_replace('__KEY__', 'new2', $template[1]),
        $html,
    );
}

it('gives every email in the preset editor its own field IDs, so its labels reach its own fields', function() {
    $html = presetEditorWithTwoAddedEmails(new Preset(['name' => 'Field IDs', 'handle' => 'fieldIds', 'emails' => [['delayMinutes' => 60, 'subject' => 'One'], ['delayMinutes' => 1440, 'subject' => 'Two']]]));
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $values = fn(string $query, ?DOMNode $in = null): array => array_map(fn(DOMNode $node): string => $node->nodeValue, iterator_to_array($xpath->query($query, $in), false));
    $blocks = $xpath->query('//div[@data-ac-preset-email]');
    $ids = $values('//div[@data-ac-preset-email]//@id');

    expect($blocks->length)->toBe(4)
        ->and(array_keys(array_filter(array_count_values($ids), fn(int $count): bool => $count > 1)))->toBe([]);

    foreach (['0', '1', 'new1', 'new2'] as $index => $key) {
        $block = $blocks->item($index);
        $reached = [];

        // A label reaches the first element on the page with its ID, as in a browser.
        foreach ($xpath->query('.//label[@for]', $block) as $label) {
            $field = $xpath->query("//*[@id='{$label->getAttribute('for')}']")->item(0);
            $name = $field ? ($field->getAttribute('name') ?: $xpath->evaluate('string(.//input/@name)', $field)) : null;

            if ($name) {
                $reached[] = $name;
            }
        }

        expect($reached)->toBe(array_map(fn(string $field): string => "emails[{$key}][{$field}]", ['subject', 'previewText', 'heading', 'message', 'buttonLabel', 'offersDiscount', 'emailTemplate']));

        // The names and descriptions a screen reader reads out come from the same email too.
        $referenced = array_merge(...array_map(fn(string $value): array => explode(' ', $value), $values('.//@aria-labelledby | .//@aria-describedby', $block)));
        expect($referenced)->not->toBeEmpty()
            ->and(array_diff($referenced, $values('.//@id', $block)))->toBe([]);
    }
});
