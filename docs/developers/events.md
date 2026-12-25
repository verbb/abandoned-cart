# Events

Abandoned Cart provides events for extending its functionality. Modules and plugins can register event listeners, typically in their `init()` methods, to change Abandoned Cart’s behaviour.

## Sequence Events

### The `beforeSaveSequence` Event

The event that is triggered before a sequence is saved, including when one is created from a preset or switched on or off. It runs before the sequence is validated. Set `$event->isValid` to `false` to stop the save. Nothing is written, and the `afterSaveSequence` event isn't triggered. Abandoned Cart also saves the default sequence this way when it's installed or upgraded, and cancelling that save stops the install or upgrade with an error.

```php
use verbb\abandonedcart\events\SequenceEvent;
use verbb\abandonedcart\services\Sequences;
use yii\base\Event;

Event::on(Sequences::class, Sequences::EVENT_BEFORE_SAVE_SEQUENCE, function(SequenceEvent $event) {
    $sequence = $event->sequence;
    $isNew = $event->isNew;
    // ...
});
```

### The `afterSaveSequence` Event

The event that is triggered after a sequence is saved.

```php
use verbb\abandonedcart\events\SequenceEvent;
use verbb\abandonedcart\services\Sequences;
use yii\base\Event;

Event::on(Sequences::class, Sequences::EVENT_AFTER_SAVE_SEQUENCE, function(SequenceEvent $event) {
    $sequence = $event->sequence;
    $isNew = $event->isNew;
    // ...
});
```

### The `beforeDeleteSequence` Event

The event that is triggered before a sequence is deleted. Set `$event->isValid` to `false` to keep the sequence. The default sequence can never be deleted, so this event isn't triggered for it.

```php
use verbb\abandonedcart\events\SequenceEvent;
use verbb\abandonedcart\services\Sequences;
use yii\base\Event;

Event::on(Sequences::class, Sequences::EVENT_BEFORE_DELETE_SEQUENCE, function(SequenceEvent $event) {
    $sequence = $event->sequence;
    // ...
});
```

### The `afterDeleteSequence` Event

The event that is triggered after a sequence is deleted. The sequence's emails are removed with it, without triggering the email delete events.

```php
use verbb\abandonedcart\events\SequenceEvent;
use verbb\abandonedcart\services\Sequences;
use yii\base\Event;

Event::on(Sequences::class, Sequences::EVENT_AFTER_DELETE_SEQUENCE, function(SequenceEvent $event) {
    $sequence = $event->sequence;
    // ...
});
```

## Preset Events

### The `registerPresets` Event

The event that is triggered when Abandoned Cart collects the sequence presets offered by **New Sequence**. `$event->presets` holds the presets from Settings as `Preset` models, and a listener can add, reorder, change or remove them. See [Custom Presets](custom-presets.md).

```php
use verbb\abandonedcart\events\RegisterPresetsEvent;
use verbb\abandonedcart\models\Preset;
use verbb\abandonedcart\services\Presets;
use yii\base\Event;

Event::on(Presets::class, Presets::EVENT_REGISTER_PRESETS, function(RegisterPresetsEvent $event) {
    $event->presets[] = new Preset(['handle' => 'myPreset', 'name' => 'My Preset']);
});
```

## Email Events

### The `beforeSaveEmail` Event

The event that is triggered before an email in a sequence is saved. It runs before the email is validated. Set `$event->isValid` to `false` to stop the save. When the email is part of a sequence being created from a preset, the whole sequence is rolled back.

```php
use verbb\abandonedcart\events\EmailEvent;
use verbb\abandonedcart\services\Emails;
use yii\base\Event;

Event::on(Emails::class, Emails::EVENT_BEFORE_SAVE_EMAIL, function(EmailEvent $event) {
    $email = $event->email;
    $isNew = $event->isNew;
    // ...
});
```

### The `afterSaveEmail` Event

The event that is triggered after an email in a sequence is saved.

```php
use verbb\abandonedcart\events\EmailEvent;
use verbb\abandonedcart\services\Emails;
use yii\base\Event;

Event::on(Emails::class, Emails::EVENT_AFTER_SAVE_EMAIL, function(EmailEvent $event) {
    $email = $event->email;
    $isNew = $event->isNew;
    // ...
});
```

### The `beforeDeleteEmail` Event

The event that is triggered before an email is deleted from a sequence. Set `$event->isValid` to `false` to keep the email.

```php
use verbb\abandonedcart\events\EmailEvent;
use verbb\abandonedcart\services\Emails;
use yii\base\Event;

Event::on(Emails::class, Emails::EVENT_BEFORE_DELETE_EMAIL, function(EmailEvent $event) {
    $email = $event->email;
    // ...
});
```

### The `afterDeleteEmail` Event

The event that is triggered after an email is deleted from a sequence. Carts that were due to receive it won't.

```php
use verbb\abandonedcart\events\EmailEvent;
use verbb\abandonedcart\services\Emails;
use yii\base\Event;

Event::on(Emails::class, Emails::EVENT_AFTER_DELETE_EMAIL, function(EmailEvent $event) {
    $email = $event->email;
    // ...
});
```

## Email Template Events

Email templates are stored in project config. The before events are triggered where the change is made. The after events are triggered when the change is applied, which includes applying project config on another environment.

### The `beforeSaveEmailTemplate` Event

The event that is triggered before an email template is saved. Set `$event->isValid` to `false` to stop the save, so nothing is written to project config.

```php
use verbb\abandonedcart\events\EmailTemplateEvent;
use verbb\abandonedcart\services\EmailTemplates;
use yii\base\Event;

Event::on(EmailTemplates::class, EmailTemplates::EVENT_BEFORE_SAVE_EMAIL_TEMPLATE, function(EmailTemplateEvent $event) {
    $template = $event->template;
    $isNew = $event->isNew;
    // ...
});
```

### The `afterSaveEmailTemplate` Event

The event that is triggered after an email template's project config change is applied.

```php
use verbb\abandonedcart\events\EmailTemplateEvent;
use verbb\abandonedcart\services\EmailTemplates;
use yii\base\Event;

Event::on(EmailTemplates::class, EmailTemplates::EVENT_AFTER_SAVE_EMAIL_TEMPLATE, function(EmailTemplateEvent $event) {
    $template = $event->template;
    $isNew = $event->isNew;
    // ...
});
```

### The `beforeDeleteEmailTemplate` Event

The event that is triggered before an email template is deleted. Set `$event->isValid` to `false` to keep it. The default template can't be deleted, so this event isn't triggered for it.

```php
use verbb\abandonedcart\events\EmailTemplateEvent;
use verbb\abandonedcart\services\EmailTemplates;
use yii\base\Event;

Event::on(EmailTemplates::class, EmailTemplates::EVENT_BEFORE_DELETE_EMAIL_TEMPLATE, function(EmailTemplateEvent $event) {
    $template = $event->template;
    // ...
});
```

### The `afterDeleteEmailTemplate` Event

The event that is triggered after an email template's deletion is applied. Emails that used it fall back to the default template.

```php
use verbb\abandonedcart\events\EmailTemplateEvent;
use verbb\abandonedcart\services\EmailTemplates;
use yii\base\Event;

Event::on(EmailTemplates::class, EmailTemplates::EVENT_AFTER_DELETE_EMAIL_TEMPLATE, function(EmailTemplateEvent $event) {
    $template = $event->template;
    // ...
});
```

## Audience Events

### The `registerAudiences` Event

The event that is triggered when Abandoned Cart collects the audiences shown under **Who Gets This Sequence**. `$event->audiences` is keyed by audience type, and each entry has a `label` and `description`. Change an entry to suit your store's wording, or add your own audience type, which matches no carts until a [`matchAudience`](#the-matchaudience-event) listener decides. See [Custom Audiences](custom-audiences.md).

```php
use verbb\abandonedcart\events\RegisterAudiencesEvent;
use verbb\abandonedcart\models\Sequence;
use verbb\abandonedcart\services\Audiences;
use yii\base\Event;

Event::on(Audiences::class, Audiences::EVENT_REGISTER_AUDIENCES, function(RegisterAudiencesEvent $event) {
    $event->audiences[Sequence::AUDIENCE_RETURNING]['label'] = 'Loyal Customers';
});
```

### The `matchAudience` Event

The event that is triggered after Abandoned Cart decides whether a cart matches a sequence's audience. `$event->matches` holds the result, or `null` for an audience type Abandoned Cart doesn't recognise. Set it to `true` or `false` to decide. A `null` result counts as no match. Carts from a site the sequence doesn't include never reach this event. The event is also triggered when someone tests a cart against a sequence in the sequence editor, so keep listeners free of side effects such as writing data or sending messages.

Use it to match a registered audience, or to refine a built-in one with information Abandoned Cart can't see. This listener matches a `wholesale` audience, registered as [Custom Audiences](custom-audiences.md) describes, to customers in the `wholesale` user group:

```php
use verbb\abandonedcart\events\MatchAudienceEvent;
use verbb\abandonedcart\services\Audiences;
use yii\base\Event;

Event::on(Audiences::class, Audiences::EVENT_MATCH_AUDIENCE, function(MatchAudienceEvent $event) {
    if ($event->sequence->audienceType !== 'wholesale') {
        return;
    }

    $customer = $event->order->getCustomer();
    $event->matches = $customer && $customer->isInGroup('wholesale');
});
```

To narrow a built-in audience instead, check the sequence's handle and combine your rule with `$event->matches`. You'll find the handle under **Handle** in the sidebar of the sequence's page. It's usually made from the name the sequence has when it's created, and it stays the same when you rename the sequence. One started from **Blank Sequence** is named "New Sequence" (or your translation of it), so its handle is usually `newSequence`, whatever you call it later. The default sequence's handle is always `everyoneElse`.

Sequences aren't stored in project config, so each environment has its own, and a sequence set up the same way can have a different handle on each. A number is added when another sequence already has the handle, such as `newSequence2`, and once a sequence is deleted, its handle can be given to a new one. Where a handle can differ, read it from an environment variable rather than writing it into the listener, and set the variable on each environment, such as in its `.env` file.

This listener limits a sequence, such as a **Custom Rules** sequence, to customers in the `vip` user group. It reads the sequence's handle from `VIP_SEQUENCE_HANDLE`, so for a sequence with the handle `vipCarts`, set the variable to `vipCarts`, such as by adding `VIP_SEQUENCE_HANDLE=vipCarts` to `.env`:

```php
use craft\helpers\App;
use verbb\abandonedcart\events\MatchAudienceEvent;
use verbb\abandonedcart\services\Audiences;
use yii\base\Event;

Event::on(Audiences::class, Audiences::EVENT_MATCH_AUDIENCE, function(MatchAudienceEvent $event) {
    if ($event->sequence->handle !== App::env('VIP_SEQUENCE_HANDLE')) {
        return;
    }

    $customer = $event->order->getCustomer();
    $event->matches = $event->matches && $customer && $customer->isInGroup('vip');
});
```

Where `VIP_SEQUENCE_HANDLE` isn't set, the listener doesn't limit the sequence. Where it holds a different handle, the listener limits whichever sequence has that handle instead. Either way, the sequence takes every cart its own rules match, including carts from customers outside the `vip` group, so keep it switched off on each environment until you've set the variable there and checked the listener.

To check the listener, open the sequence before you set the variable and use **Try It With a Real Cart** with an incomplete cart from a customer outside the group. Pick a cart it reports as a match, where it says "Matches" or "Matches, but…". Then set the variable, restart any long-running queue worker so it picks up the variable, and try the same cart again. It should now report that the cart doesn't match. The first result proves the cart qualifies for the sequence, including its site and the sequence's own rules, so the change can only come from the listener, and you can switch the sequence on.

When you delete the sequence, remove the variable and the listener too, so a later sequence that's given the same handle isn't limited to `vip` customers.

## Cart Recovery Events

### The `beforeEnroll` Event

The event that is triggered when an abandoned cart has passed every check and matched a sequence, before it enters that sequence. It's also triggered before a customer's newer cart takes over the recovery of their older cart, with `$event->sequence` set to the older cart's sequence. Set `$event->isValid` to `false` to keep the cart out of recovery. The cart is recorded as skipped with the reason **Excluded by a plugin**, and in a takeover the older cart carries on. Set `$event->skipReason` to explain why on the cart's page.

```php
use verbb\abandonedcart\events\EnrollmentEvent;
use verbb\abandonedcart\services\Recoveries;
use yii\base\Event;

Event::on(Recoveries::class, Recoveries::EVENT_BEFORE_ENROLL, function(EnrollmentEvent $event) {
    $order = $event->order;
    $customer = $event->customer;
    $sequence = $event->sequence;

    if (str_ends_with((string)$order->getEmail(), '@wholesale.example.com')) {
        $event->isValid = false;
        $event->skipReason = 'Wholesale accounts are followed up by phone';
    }
});
```

### The `afterEnroll` Event

The event that is triggered after a cart enters a sequence and its emails are scheduled. It isn't triggered when a newer cart takes over a recovery already under way. The `afterEnd` event is triggered for the older cart instead, and the recovery keeps its ID with the newer cart's `orderId`.

```php
use verbb\abandonedcart\events\RecoveryEvent;
use verbb\abandonedcart\services\Recoveries;
use yii\base\Event;

Event::on(Recoveries::class, Recoveries::EVENT_AFTER_ENROLL, function(RecoveryEvent $event) {
    $recovery = $event->recovery;
    $order = $recovery->getOrder();
    // ...
});
```

### The `afterSkip` Event

The event that is triggered after an abandoned cart is recorded as skipped. `$event->skippedCart->reason` holds the reason, such as `doNotEmail`, `noConsent` or `contactLimit`.

```php
use verbb\abandonedcart\events\SkippedCartEvent;
use verbb\abandonedcart\services\Recoveries;
use yii\base\Event;

Event::on(Recoveries::class, Recoveries::EVENT_AFTER_SKIP, function(SkippedCartEvent $event) {
    $skippedCart = $event->skippedCart;
    $reason = $skippedCart->reason;
    // ...
});
```

### The `resolveConsent` Event

The event that is triggered when Abandoned Cart checks whether a customer agreed to be emailed. `$event->hasConsent` holds the result from the consent field, or `true` when no consent field is set. Change it to decide consent yourself. A customer without consent is skipped with the reason **Didn't opt in**. The event isn't triggered for a customer who has unsubscribed or is on Do Not Email, or whose domain is blocked, as their carts are skipped before consent is checked. Completing an order doesn't trigger it either, so a listener can't opt an unsubscribed customer back in. [Unsubscribing](../feature-tour/recovery-links.md#unsubscribing) explains how customers undo an unsubscribe themselves.

```php
use verbb\abandonedcart\events\ConsentEvent;
use verbb\abandonedcart\services\Recoveries;
use yii\base\Event;

Event::on(Recoveries::class, Recoveries::EVENT_RESOLVE_CONSENT, function(ConsentEvent $event) {
    $order = $event->order;
    $customer = $event->customer;

    // `MyModule` and its `newsletter` service stand in for your own module's code.
    $event->hasConsent = MyModule::getInstance()->newsletter->isSubscribed($customer->email);
});
```

### The `afterRecover` Event

The event that is triggered after a completed order is credited to a cart's recovery. `$event->recovery->creditedAttemptId` identifies the email it was credited to, and `$event->recovery->recoveredOrderId` is the order that recovered it. That's usually the recovery's own cart, `orderId`, but it can be a different order when the customer bought from another cart. `getRecoveredOrder()` returns the order itself, and `orderTotal` is its total.

```php
use verbb\abandonedcart\events\RecoveryEvent;
use verbb\abandonedcart\services\Recoveries;
use yii\base\Event;

Event::on(Recoveries::class, Recoveries::EVENT_AFTER_RECOVER, function(RecoveryEvent $event) {
    $recovery = $event->recovery;
    $order = $recovery->getRecoveredOrder();
    $orderTotal = $recovery->orderTotal;
    // ...
});
```

### The `afterEnd` Event

The event that is triggered after a cart's recovery ends without being recovered, such as when its recovery period ends, the customer unsubscribes or staff stop it. `$event->recovery->endReason` holds the reason, such as `finished`, `expired` or `newerCart`. A recovery whose emails have all been sent ends with `finished` once its recovery period is over, which can be days after the last email. A cart the customer left at or before their latest change to the cart in recovery, while that cart still has items and hasn't been deleted, also triggers it with `newerCart`, although that cart never entered recovery and was never emailed.

```php
use verbb\abandonedcart\events\RecoveryEvent;
use verbb\abandonedcart\services\Recoveries;
use yii\base\Event;

Event::on(Recoveries::class, Recoveries::EVENT_AFTER_END, function(RecoveryEvent $event) {
    $recovery = $event->recovery;
    $reason = $recovery->endReason;
    // ...
});
```

### The `defineUrls` Event

The event that is triggered when Abandoned Cart creates the recovery and unsubscribe links for an email. Change `$event->recoverUrl` or `$event->unsubscribeUrl` to alter them, for example to add campaign tracking parameters. Keep the original path and token, because they're what identify the cart and customer. Any query parameters you add to the recovery link are passed on to the Return Page, so analytics there can read them. The unsubscribe link is also used in the email's `List-Unsubscribe` header.

```php
use craft\helpers\UrlHelper;
use verbb\abandonedcart\events\DefineUrlsEvent;
use verbb\abandonedcart\services\Recoveries;
use yii\base\Event;

Event::on(Recoveries::class, Recoveries::EVENT_DEFINE_URLS, function(DefineUrlsEvent $event) {
    $position = $event->attempt?->position;

    $event->recoverUrl = UrlHelper::urlWithParams($event->recoverUrl, [
        'utm_source' => 'abandoned-cart',
        'utm_medium' => 'email',
        'utm_campaign' => 'email-' . $position,
    ]);
});
```

## Sending Events

### The `beforeSend` Event

The event that is triggered before each recovery email is sent, after it has been rendered. `$event->message` is the Craft mail message. Change it, such as adding a header or a BCC address, or replace it with a message of your own, which is sent instead. Set `$event->isValid` to `false` to skip this email. It's marked **Not sent** with the reason "a plugin or module cancelled it", and the cart's later emails are still sent. Test emails sent from the control panel don't trigger this event.

```php
use verbb\abandonedcart\events\SendEvent;
use verbb\abandonedcart\services\Attempts;
use yii\base\Event;

Event::on(Attempts::class, Attempts::EVENT_BEFORE_SEND, function(SendEvent $event) {
    $recovery = $event->recovery;
    $email = $event->email;
    $rendered = $event->rendered;

    $event->message->setHeader('X-Campaign', 'abandoned-cart-' . $event->attempt->position);
});
```

### The `afterSend` Event

The event that is triggered after Abandoned Cart tries to send a recovery email. `$event->success` says whether the mailer accepted it, and `$event->attempt` holds the updated status. `$event->message` is the message that was sent, or tried. A failed email is retried automatically until it has had three tries, and this event is triggered for each try. `$event->rendered` and `$event->message` are `null` when rendering itself failed.

```php
use Craft;
use verbb\abandonedcart\events\SendEvent;
use verbb\abandonedcart\services\Attempts;
use yii\base\Event;

Event::on(Attempts::class, Attempts::EVENT_AFTER_SEND, function(SendEvent $event) {
    $attempt = $event->attempt;
    $success = $event->success;

    if (!$success) {
        Craft::warning("Recovery email {$attempt->position} failed: {$attempt->failureReason}", 'my-module');
    }
});
```

## Email Rendering Events

### The `defineVariables` Event

The event that is triggered when Abandoned Cart prepares the variables for an email template, including for previews and tests. Add to or change `$event->variables` to make more data available to bundled and custom templates. `$event->order` is `null` when the email is rendered with the sample cart.

```php
use verbb\abandonedcart\events\DefineEmailVariablesEvent;
use verbb\abandonedcart\services\EmailRenderer;
use yii\base\Event;

Event::on(EmailRenderer::class, EmailRenderer::EVENT_DEFINE_VARIABLES, function(DefineEmailVariablesEvent $event) {
    $event->variables['supportPhone'] = '1300 000 000';
});
```

Tokens such as `{firstName}` in the email's wording aren't affected, because this event only changes the Twig variables passed to templates.

### The `resolveLanguage` Event

The event that is triggered when Abandoned Cart chooses the language to render an email in, for real emails, previews and tests. `$event->language` holds the order's language, or the language of the cart's site when the order doesn't have one. Change it to render the email in another language. The language applies to the bundled design's text, to anything your template passes through the `t` filter, to Twig in the email's subject and preview text, and to how prices, numbers and dates are formatted.

`$event->cart` is the cart summary the email is rendered with, and `$event->order` is the Commerce order, or `null` for the sample cart. This example uses a language chosen by the customer, stored in a Dropdown field with the handle `preferredLanguage` on their user account:

```php
use verbb\abandonedcart\events\ResolveLanguageEvent;
use verbb\abandonedcart\services\EmailRenderer;
use yii\base\Event;

Event::on(EmailRenderer::class, EmailRenderer::EVENT_RESOLVE_LANGUAGE, function(ResolveLanguageEvent $event) {
    $preferred = (string)($event->order?->getCustomer()?->preferredLanguage ?? '');

    if ($preferred !== '') {
        $event->language = $preferred;
    }
});
```

The email's wording is still the wording written on the sequence. To send different wording per language, give each site its own sequence, or translate the subject with Twig as described in [Emails & Email Templates](../feature-tour/emails-email-templates.md#twig-in-subjects-and-preview-text).

## Customer Events

### The `beforeSaveCustomer` Event

The event that is triggered before a customer record is saved. Set `$event->isValid` to `false` to stop the save. Abandoned Cart creates customers while it processes carts. If you cancel a new customer (`$event->isNew`), that cart is skipped with the reason **Excluded by a plugin** and the run carries on with the others.

Customer records are also saved when their email status changes, so cancelling the save of an existing customer stops that change too, except for a customer's own unsubscribe, which is always saved, as described for the [`beforeChangeStatus`](#the-beforechangestatus-event) event. A signed-in customer who saves their [reminder preference](../template-guides/reminder-preferences.md) without an existing record gets a new one. Cancelling that save shows them the preference form's failure message.

```php
use verbb\abandonedcart\events\CustomerEvent;
use verbb\abandonedcart\services\Customers;
use yii\base\Event;

Event::on(Customers::class, Customers::EVENT_BEFORE_SAVE_CUSTOMER, function(CustomerEvent $event) {
    $customer = $event->customer;
    $isNew = $event->isNew;
    // ...
});
```

### The `afterSaveCustomer` Event

The event that is triggered after a customer record is saved.

```php
use verbb\abandonedcart\events\CustomerEvent;
use verbb\abandonedcart\services\Customers;
use yii\base\Event;

Event::on(Customers::class, Customers::EVENT_AFTER_SAVE_CUSTOMER, function(CustomerEvent $event) {
    $customer = $event->customer;
    $isNew = $event->isNew;
    // ...
});
```

### The `beforeChangeStatus` Event

The event that is triggered before a customer's email status changes, such as when they unsubscribe, change their preference from their account, or staff add them to Do Not Email. `$event->status` is the new status (`active`, `unsubscribed` or `doNotEmail`), and `$event->source` says what caused it (`unsubscribe`, `account`, `staff`, `checkout` or `upgrade`). Set `$event->isValid` to `false` to keep the current status. Recoveries that are under way carry on, and the `afterChangeStatus` event isn't triggered.

A customer's own unsubscribe can't be cancelled, whether it comes from an email's unsubscribe link, a one-click unsubscribe in their mail app or turning reminders off from their account. Unsubscribe laws and the one-click unsubscribe standard require it to take effect, so `isValid` is ignored for those changes. Your listener is still called and can record or react to the change. The event is also triggered for a change that Abandoned Cart then refuses, such as staff trying to undo an unsubscribe, which only the customer can do. When staff remove Do Not Email from a customer who had unsubscribed, the event is triggered with `unsubscribed` as the status and the original unsubscribe's source, because that's the status they return to. Cancelling it keeps them on Do Not Email.

A customer on Do Not Email stays on it when they unsubscribe or opt in at checkout. Their choice is kept underneath Do Not Email and becomes their status when staff remove them from it. The event is triggered for both, with `unsubscribe` or `checkout` as the source. Cancelling the opt-in keeps the choice they made before, and the unsubscribe can't be cancelled. When staff then remove Do Not Email from a customer who opted in, the event is triggered with `staff` as the source.

```php
use verbb\abandonedcart\events\CustomerStatusEvent;
use verbb\abandonedcart\services\Customers;
use yii\base\Event;

Event::on(Customers::class, Customers::EVENT_BEFORE_CHANGE_STATUS, function(CustomerStatusEvent $event) {
    $customer = $event->customer;
    $status = $event->status;
    $source = $event->source;
    $note = $event->note;
    // ...
});
```

### The `afterChangeStatus` Event

The event that is triggered after a customer's email status changes, and after any recoveries under way have ended. Use it to keep another system in step, such as unsubscribing the customer from a newsletter list too.

A customer who unsubscribes or opts in while they're on Do Not Email keeps the Do Not Email status, so the event isn't triggered then. It's triggered once staff remove them from Do Not Email, with the status they return to.

```php
use verbb\abandonedcart\events\CustomerStatusEvent;
use verbb\abandonedcart\models\Customer;
use verbb\abandonedcart\services\Customers;
use yii\base\Event;

Event::on(Customers::class, Customers::EVENT_AFTER_CHANGE_STATUS, function(CustomerStatusEvent $event) {
    if ($event->status === Customer::STATUS_UNSUBSCRIBED) {
        // `MyModule` and its `newsletter` service stand in for your own module's code.
        MyModule::getInstance()->newsletter->unsubscribe($event->customer->email);
    }
});
```

### The `beforeDeleteCustomer` Event

The event that is triggered before a customer is deleted from their customer page. Set `$event->isValid` to `false` to keep the customer, such as while another system still needs the record. Staff then see "Couldn't delete customer."

Deleting a customer also deletes their recoveries, emails, clicks, history and skipped carts. Commerce orders and the customer's user account aren't changed.

```php
use verbb\abandonedcart\events\CustomerEvent;
use verbb\abandonedcart\services\Customers;
use yii\base\Event;

Event::on(Customers::class, Customers::EVENT_BEFORE_DELETE_CUSTOMER, function(CustomerEvent $event) {
    $customer = $event->customer;
    // ...
});
```

### The `afterDeleteCustomer` Event

The event that is triggered after a customer and their history have been deleted. Use it to pass an erasure request on to another system, such as a newsletter service. `$event->customer` still holds the deleted customer's email address and user ID.

```php
use verbb\abandonedcart\events\CustomerEvent;
use verbb\abandonedcart\services\Customers;
use yii\base\Event;

Event::on(Customers::class, Customers::EVENT_AFTER_DELETE_CUSTOMER, function(CustomerEvent $event) {
    // `MyModule` and its `newsletter` service stand in for your own module's code.
    MyModule::getInstance()->newsletter->forget($event->customer->email);
});
```
