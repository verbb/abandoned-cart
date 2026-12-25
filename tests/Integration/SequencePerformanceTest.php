<?php

use verbb\abandonedcart\AbandonedCart;
use verbb\abandonedcart\controllers\OverviewController;
use verbb\abandonedcart\db\Table;
use verbb\abandonedcart\models\Email;
use verbb\abandonedcart\models\Sequence;

use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;

uses(verbb\abandonedcart\tests\Integration\TestCase::class);

/**
 * Each sequence's own row in the Overview's Sequence Performance table for the last 30 days, keyed by name, rendered
 * from the real page as an admin. Craft's `_layouts/cp` chrome needs a web session, so it's swapped for a bare shell.
 */
function sequencePerformanceRows(): array
{
    $app = Craft::$app;
    $admin = new User(['username' => 'performance-' . StringHelper::randomString(8), 'email' => StringHelper::randomString(8) . '@example.test', 'admin' => true]);

    expect($app->getElements()->saveElement($admin, false))->toBeTrue();

    $originalRequest = $app->get('request');
    $originalResponse = $app->get('response');
    $originalIdentity = $app->getUser()->getIdentity();
    $app->set('request', new Request(['cookieValidationKey' => 'abandoned-cart-tests', 'isConsoleRequest' => false]));
    $app->set('response', new Response());
    $app->getUser()->setIdentity($admin);

    try {
        $response = (new OverviewController('overview', AbandonedCart::$plugin))->actionIndex();
        $view = $app->getView();
        $variables = $response->variables + ['currentUser' => $admin];
        $variables['parentLayout'] = $view->getTwig()->createTemplate('{% block main %}{% endblock %}');
        $html = $view->renderTemplate($response->template, $variables, View::TEMPLATE_MODE_CP);
    } finally {
        $app->getUser()->setIdentity($originalIdentity);
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }

    preg_match_all('#<tr class="ac-performance__sequence">(.*?)</tr>#s', $html, $matches);
    $rows = [];

    foreach ($matches[1] as $row) {
        preg_match('#data-ac-toggle-rows.*?<span>(.*?)</span></button>#s', $row, $name);
        preg_match_all('#<td class="ac-num">(.*?)</td>#s', $row, $cells);
        [$carts, $sent, $clickRate] = array_map(fn(string $cell): string => trim(strip_tags($cell)), $cells[1]);
        $rows[html_entity_decode($name[1])] = ['carts' => $carts, 'sent' => $sent, 'clickRate' => $clickRate];
    }

    return $rows;
}

it('counts each email\'s recoveries in the period its cart was abandoned, as the sequence row does', function() {
    $sequence = $this->turnOn(AbandonedCart::$plugin->getSequences()->getFallbackSequence(), '-30 days');
    $before = $this->createCart('abandoned.before@example.test', $this->createVariant(40), idleMinutes: 90);
    $inside = $this->createCart('abandoned.inside@example.test', $this->createVariant(25), idleMinutes: 90);
    AbandonedCart::$plugin->getRecoveries()->run();
    $this->completeOrder($before);
    $this->completeOrder($inside);

    // The first cart was left two days ago and emailed an hour later, so its order today is still inside the
    // attribution window, but it was abandoned before a one-day period starts.
    $recoveryId = (new Query())->select(['id'])->from([Table::RECOVERIES])->where(['orderId' => $before->id])->scalar();
    Db::update(Table::RECOVERIES, ['abandonedAt' => Db::prepareDateForDb(new DateTime('-2 days'))], ['id' => $recoveryId], [], false);
    Db::update(Table::ATTEMPTS, ['sentAt' => Db::prepareDateForDb(new DateTime('-47 hours'))], ['recoveryId' => $recoveryId, 'status' => 'sent'], [], false);

    $reports = AbandonedCart::$plugin->getReports();
    $since = new DateTime('-1 day');
    $sequenceStats = $reports->getSequenceStats($since)[$sequence->id];
    $emailStats = $reports->getEmailStats($sequence->getEmails(), $since);

    expect($sequenceStats['recovered'])->toBe(1)
        ->and($sequenceStats['revenue'])->toEqual(25.0)
        ->and(array_sum(array_column($emailStats, 'recovered')))->toBe($sequenceStats['recovered'])
        ->and(array_sum(array_column($emailStats, 'revenue')))->toEqual($sequenceStats['revenue']);
});

it('still counts a deleted email\'s sends and clicks in its sequence\'s row', function() {
    $sequences = AbandonedCart::$plugin->getSequences();
    $emails = AbandonedCart::$plugin->getEmails();
    $recoveries = AbandonedCart::$plugin->getRecoveries();
    $sequence = $this->turnOn($sequences->getFallbackSequence());
    $other = new Sequence(['name' => 'Other Sequence', 'handle' => 'otherSequence']);

    expect($sequences->saveSequence($other))->toBeTrue()
        ->and($emails->saveEmail(new Email(['sequenceId' => $other->id, 'position' => 1, 'delayMinutes' => 0, 'subject' => 'Other email'])))->toBeTrue();

    $attempts = [];

    foreach (['one', 'two', 'three'] as $name) {
        $this->createCart("deleted.{$name}@example.test", idleMinutes: 90);
    }

    $recoveries->run();

    foreach (['one', 'two', 'three'] as $name) {
        $customer = AbandonedCart::$plugin->getCustomers()->getCustomerByEmail("deleted.{$name}@example.test");
        $attempts[$name] = $recoveries->getRecoveriesByCustomerId($customer->id)[0]->getAttempts();
    }

    // The run sent everyone the first email. The first two customers have had the third as well, and the last one's is
    // from before the period.
    $markSent = fn(int $id, string $when) => Db::update(Table::ATTEMPTS, ['status' => 'sent', 'sentAt' => Db::prepareDateForDb(new DateTime($when))], ['id' => $id], [], false);
    $markSent($attempts['one'][2]->id, '-1 hour');
    $markSent($attempts['two'][2]->id, '-1 hour');
    $markSent($attempts['three'][2]->id, '-40 days');

    // The last customer's cart went through the other sequence instead, so its first email counts there.
    $otherEmail = $other->getEmails()[0];
    Db::update(Table::RECOVERIES, ['sequenceId' => $other->id], ['id' => $attempts['three'][0]->recoveryId], [], false);
    Db::update(Table::ATTEMPTS, ['emailId' => $otherEmail->id], ['id' => $attempts['three'][0]->id], [], false);

    // One customer followed the third email's link twice, which is still one click.
    $recovery = $recoveries->getRecoveryById($attempts['one'][2]->recoveryId);
    $recoveries->recordVisit($recovery, $attempts['one'][2], 'restored');
    $recoveries->recordVisit($recovery, $attempts['one'][2], 'restored');

    $expected = [
        $sequence->name => ['carts' => '2', 'sent' => '4', 'clickRate' => '25%'],
        'Other Sequence' => ['carts' => '1', 'sent' => '1', 'clickRate' => '0%'],
    ];

    expect(sequencePerformanceRows())->toEqual($expected)
        ->and($emails->deleteEmailById($sequence->getEmails()[2]->id))->toBeTrue()
        ->and($emails->deleteEmailById($otherEmail->id))->toBeTrue()
        ->and(sequencePerformanceRows())->toEqual($expected);
});
