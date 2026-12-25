# Sending & Scheduling

This page is for whoever sets up and looks after the site, usually a developer. Abandoned Cart does its work in a short background run. Each run ends recoveries whose time is up, finds carts that have gone quiet and starts their sequences, then sends the emails that are due. The background run needs to happen every few minutes, and System Status shows whether it does.

## Scheduling the Run

Run the command every five minutes from cron. Replace both paths with the PHP executable and Craft project for your server:

```shell
*/5 * * * * /path/to/php /path/to/project/craft abandoned-cart/recoveries/run
```

The command sends emails itself, so it doesn't depend on Craft's queue. Each run prints a one-line summary, such as `Enrolled 3, skipped 1, sent 5, failed 0, not sent 0, ended 2.`, which is useful in cron logs. "Enrolled" counts carts that started a sequence or were taken over by a newer cart, "not sent" counts emails cancelled during the run, such as for a cart that was emptied, and "ended" counts recoveries that ended because their recovery period ran out or their cart was deleted.

Each run sends at most 100 due emails, oldest first, and the rest go out on the following runs. That only matters when a backlog builds up, such as after sending has been paused for a while. A run also stops starting new emails three minutes after it began, so a slow or unresponsive mail server doesn't usually keep it going past the next run or Craft's default five-minute limit for a queue job. An email already being sent when the time is up still finishes first, which can take longer when the mail server is very slow. Emails the run didn't reach stay due and go out on the next run.

Recovery and unsubscribe links are built from each site's base URL. A run from the command line has no web address to work from, so a site whose base URL is `@web` gets links without a domain, such as `/abandoned-cart/recover/…`, in emails sent by cron. Give each site an absolute base URL, such as `$PRIMARY_SITE_URL`, or set Craft's `CRAFT_WEB_URL` environment variable.

If you can't add a cron job, Abandoned Cart falls back to Craft's queue. While at least one sequence is on, any site or control panel request queues a run (shown as **Sending abandoned cart emails** in the queue) when no run is working and none has started or finished in the last six minutes. That's longer than the five minutes between cron runs, so requests don't queue extra runs while cron is running on time. Craft's queue must be running for those jobs to be processed, which it is by default. On a quiet site, though, requests can be hours apart, and emails go out late. Cron keeps the timing regular.

Only one run happens at a time. If a run starts while another is still working, it waits a few seconds, then stops and reports that another run is already in progress. A run from the queue fallback stops straight away instead, as the other run is already doing its work.

Abandoned Cart can't load carts while Craft Commerce is disabled, so it doesn't run then. The command and **Run Now** say the run was skipped, and requests don't queue runs. Emails that are due wait, and go out from the first run after Commerce is enabled again, except those whose cart has reached the end of its recovery period in the meantime.

Runs are also skipped while an update to Craft or a plugin is waiting for `php craft up`. The command says so, and emails that are due go out from the first run afterwards.

## Which Carts Are Picked Up

A cart is picked up when it's an incomplete Commerce order with at least one item and an email address, and it has gone without changes for the **Abandoned After** time. Carts without an email address can't be emailed, so Abandoned Cart ignores them. Each run picks up at most 100 carts, and the next run continues where it left off. A run also stops picking up carts after a minute and a half, so it has time left to send emails, and the next run picks up the rest. A cart that has been quiet for longer than the **Abandoned After** and **Recovery Ends After** times together (seven days and an hour by default, or the longest of your sequences' overrides) is never picked up, so carts left during a long gap in the background run aren't emailed late. The [`maxEnrollmentsPerRun`](../get-started/configuration.md#maxenrollmentsperrun) setting changes that limit.

Before a cart starts a sequence, Abandoned Cart checks, in order, whether its customer is on Do Not Email or has unsubscribed, whether the address is at a blocked domain, whether the customer has given consent, and whether the store only emails returning customers. Then it finds the first sequence the cart matches and checks the Contact Limit. Finally, plugins and modules can exclude a cart with the [`beforeEnroll` event](../developers/events.md#the-beforeenroll-event). A cart that fails a check is recorded as skipped, with the reason, so you can see on the Carts screen why it wasn't emailed. [Skipped Carts](carts.md#skipped-carts) lists the reasons.

A customer has at most one cart in recovery at a time. When they abandon a newer cart while an older one is still in recovery, the newer cart takes over the older cart's recovery, as [Sequences](sequences.md#when-a-customer-leaves-a-newer-cart) explains. Links in emails already sent restore the newer cart too. When the newer cart is in a different Commerce store, the link first moves to a site of that store, because a cart only opens on its own store's sites. The Contact Limit doesn't apply to a takeover, because no extra email is sent.

## Recovery Period, Attribution and Contact Limit

Three settings control how long a cart stays in recovery, which orders count as recovered, and how often a customer can start a sequence. Each has a default under **Abandoned Carts → Settings → General Settings**, and each sequence can override them.

**Recovery Ends After** (seven days by default) sets the recovery period, which is how long a cart stays in recovery after it's abandoned. Once it's up, any emails that haven't been sent are cancelled, and the cart's recovery links show an expired page instead of restoring the cart.

**Attribution Window** (five days by default) is how long after the last email a completed order still counts as recovered, even if the customer didn't click. A customer who reads your email, then types your store's address into their browser and buys, counts, whether they complete the same cart or start a new one. An order more than five days after the last email doesn't.

**Contact Limit** (seven days by default) stops customers who abandon often from receiving a stream of reminders. A new cart doesn't start a sequence if the same customer was sent a recovery email for another cart within this time. Only emails that were actually sent count.

## System Status

**Abandoned Carts → Settings → System Status** shows whether recovery is working. It opens with a verdict: everything's working, recovery is off, or what needs attention.

![System Status with the verdict Everything's working, a Scheduler card labelled Started by the cron job with a Run Now button, figures from the last run for carts picked up, skipped, emails sent, failed and recoveries ended, a strip of runs over the last 24 hours, the Cron Job line ready to copy, and Health Checks for Sequences, Sending, Recent Failures, Email Templates and Consent](../../screenshots/system-status.png)

The **Scheduler** card shows when the background run last happened and, while it's running on time, a label saying how it's being started:

| Label | When It Appears |
| --- | --- |
| Started by the cron job | Recent runs came from the console command at a regular interval. It takes three runs, no more than 15 minutes apart, before this label appears, so a new cron job shows **Started from the command line** for its first 10 minutes or so. |
| Started by Craft's queue | The latest run came from the queue fallback. Add the cron job so emails go out on time on quiet sites. |
| Started from the command line | The command ran, but not at a regular interval, such as when someone ran it by hand. |

The background run needs attention when it hasn't happened yet, or hasn't run for more than 30 minutes, while a sequence is on. The card then shows **Overdue** instead of the label. **Run Now** doesn't count as the background run, so a cron job that has stopped keeps showing as **Overdue** until it runs again. The card also shows what the last run did, a strip of the last 24 hours in half-hour slots (how many emails went out, any failures, and gaps where nothing ran), and the **Cron Job** line to copy into your crontab. Once the command has run from the command line, that line uses the path to PHP it ran with, and until then it says `php`. Run history is kept for seven days.

**Run Now** does what the cron job does, straight away. It picks up carts that have gone quiet, sends emails that are due and ends finished recoveries. It's handy after changing a setting or while testing. It needs the **Manage sequences and send emails** permission.

**Health Checks** cover the other things that most often stop emails from going out. Anything that needs attention is listed first, with a link to where you'd fix it.

| Check | What It Tells You |
| --- | --- |
| Sequences | Which sequences are switched on. It needs attention when one of them has an email that's due when its recovery period ends or later, which is never sent, or has no emails at all. |
| Custom Rules | Listed only when a **Custom Rules** sequence that's on has a saved rule that can't be loaded, such as one for an order field that's been deleted, so the sequence matches no carts. |
| Sending | The name and address emails come from, including each site that has its own sender under **Site Overrides**, and whether sending is paused. It shows a problem when Craft's **Settings → Email** has no valid sender name or address, such as when one points at an environment variable that isn't set, because every email fails until that's fixed. A site override with no valid sender shows a problem too, naming the site whose carts can't be emailed. Only sites that a switched-on sequence can email are checked, or every site while no sequence is on. |
| Recent Failures | How many emails couldn't be sent in the last seven days, and the latest reason. |
| Email Templates | Whether every email template's files can be found. |
| Consent | Whether a consent field is in use, and whether it still exists and can be read. |

Apart from **Run Now**, System Status only displays information, so it works on production environments where `allowAdminChanges` is off. It's available to admins and to users with the **View System Status** permission. Where admin changes are off, **General Settings**, **Email Templates** and **Sequence Presets** are read-only, as in Craft's own settings.

## Pausing All Sending

**Pause All Sending** in **Abandoned Carts → Settings → General Settings** holds every recovery email from every sequence. It's meant for emergencies, such as discovering a mistake in an email that's already going out. It takes effect straight away, so a run that's already sending stops before its next email, and only an email being sent at that moment still goes out. Carts keep entering sequences while sending is paused, and their emails wait. When you switch it off, emails that are due go out from the next run, at most 100 per run, except those whose cart has reached the end of its recovery period in the meantime.

If the switch is greyed out on your live site, ask your developer to pause sending in the site's configuration file.

General Settings are stored in project config, so on a production environment where `allowAdminChanges` is off, the switch is read-only. To pause sending there, set `deliveryPaused` in your configuration file, or point it at an environment variable you can change without a deployment. [`deliveryPaused`](../get-started/configuration.md#deliverypaused) shows how. The same setting suits development and staging environments that hold a copy of your customers' addresses. Wherever the configuration file sets it, the switch is disabled, and saving General Settings leaves the setting in project config as it was, so a pause on one environment isn't deployed to the others. The same applies to any other setting the file sets.

Turning off a single sequence is different. It also stops new carts from entering that sequence, while other sequences carry on as normal.

## Failures and Retries

Emails go out through Craft's mailer, using the sender in Craft's **Settings → Email**, or the sender and Reply-To address under **Site Overrides** there for the cart's site when it has them. If the mailer reports a failure, Abandoned Cart tries again 15 minutes later, then 30 minutes after that. After three tries, the email is marked **Failed**, and the cart's history shows why. When the mail server or sending service refuses an email, Craft's mailer only reports that it couldn't send it, so the history says that, and Craft's logs have the mail server's own error. Staff with the **Manage sequences and send emails** permission can choose **Retry** beside a failed email on the cart's page to send it again straight away.

If a run is interrupted while sending, such as by a server restart, nobody can tell whether the email left the mail server. Abandoned Cart marks it failed rather than risk sending it twice, and the history says so.

The Overview's **Needs Attention** figure and System Status both count recent failures, so they're the first place to look when emails seem to be missing. Send failures are also written to Craft's logs, usually in `storage/logs`.

## History Retention

**Keep History For** (365 days by default) controls how long finished and skipped carts stay in the history. Older records are removed during Craft's garbage collection, and they leave the Overview's totals at the same time. Carts still in recovery are never removed. When a sequence's **Abandoned After** and **Recovery Ends After** add up to longer than Keep History For, records are kept until that time has passed too, so a cart that was stopped or skipped isn't picked up again while it's unchanged. A recovery that sent an email is also kept until the longest **Contact Limit**, in General Settings or on any sequence, has passed since its last email, so the customer isn't emailed about another cart too soon. Customers, with their unsubscribe or Do Not Email status, are kept until someone [deletes the customer](customers.md#deleting-a-customer). The minimum is 30 days.

## When Emails Aren't Going Out

Start with System Status, which checks most of these for you.

| What You See | What to Check |
| --- | --- |
| The **Scheduler** card shows **Overdue**, or nothing has run | The cron job isn't running, or on a site without cron, nobody has visited recently. [Scheduling the Run](#scheduling-the-run) has the command. |
| Carts are **In recovery**, but their emails stay scheduled | **Pause All Sending** is on, or `deliveryPaused` is set for this environment, or the cart's sequence is switched off. |
| No carts appear on the Carts screen at all | Every sequence is switched off, or no cart has gone the **Abandoned After** time without changes since one was switched on. [Carts](carts.md#why-a-cart-might-not-be-listed) lists the other causes. |
| Carts are listed under **Skipped** | Each one's page gives the reason. If most share one, such as **Didn't opt in**, review that setting. |
| Emails show **Failed** | The cart's history shows why. When it says the mailer couldn't send the email, Craft's logs have the mail server's error, and **Settings → Email** has a **Test** button. |
| Emails arrive, but their links have no domain | The site's base URL is `@web`. See [Scheduling the Run](#scheduling-the-run). |
