# Changelog

## Unreleased

### Changed
- Updated Craft API usage to avoid deprecated calls.

### Fixed
- Fixed code that’s deprecated in PHP 8.5 on the Email Templates page.

## 5.3.0 - 2026-12-28

### Added
- Added a warning on a sequence’s page and in System Status when a sequence is on with no emails, because it still takes the carts it matches and their customers are sent nothing.

### Changed
- Query parameters added to a recovery link, such as campaign tracking from the `defineUrls` event, are now passed on to the Return Page.
- **Recent Recoveries** on the Overview now shows customers with an account in a colour of their own, or with their photo, and guests with an outline, as in Verbb’s other plugins.
- Updated the required version of `verbb/base` to 3.2.0.
- The second email in new installs’ standard sequences no longer says the items in the cart are still available, because that isn’t checked before it’s sent. Emails and presets you already have aren’t changed, so check the second email if you use the standard wording.
- The High-Value Carts preset no longer says its emails have a more personal tone, because they use the standard wording. This only applies to new installs.
- Improved how quickly recovery and unsubscribe links in emails open on stores with a long cart history or many customers.
- Improved how quickly the Overview loads for a short date range on stores with a long history of recovered carts.
- Improved how quickly the Overview loads for the last 90 days on MySQL, on stores with tens of thousands of abandoned carts.
- Improved how quickly the Carts screen shows a sequence that hasn’t taken any carts for a while, on MySQL stores with a long cart history.
- Improved how quickly **Try It With a Real Cart** and the email editor’s **Previewing with** menu find carts on stores with a long order history.
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.

### Fixed
- Fixed every run stopping with an error, so no recovery emails were sent, when `config/abandoned-cart.php` set `maxEnrollmentsPerRun` to a reference to an environment variable, such as `'$MAX_ENROLLMENTS'`, as 4.x allowed, or to `null`, such as from `App::env()` when the variable isn’t set. The variable’s value is now used, or the default of 100 if it isn’t a whole number of at least 1.
- Fixed General Settings not saving, without saying why, when `config/abandoned-cart.php` set `maxEnrollmentsPerRun` above 1000. A higher number now counts as 1000, as it did in 4.x, so each run picks up at most 1000 carts.
- Fixed an error on Craft versions before 5.8.21 with PHP 8.4 or later that stopped every recovery email and the General Settings page once Blocked Domains had a domain in it, and that could stop Add Address and the upgrade from 4.x on a blank or unfinished email address. With PHP 8.2 or 8.3 on those Craft versions, a blocked domain entered in its `xn--` form now blocks its customers.
- Fixed upgrading from Abandoned Cart 4 storing a one-hour recovery period, a one-hour contact limit, 30 days of history or a limit of one cart per run, when those settings used an environment variable that wasn’t set where the upgrade first ran. This could stop production emailing new carts. The upgrade now uses the default values instead. If you’ve already upgraded and used environment variables for these settings, check **Recovery Ends After**, **Contact Limit** and **Keep History For** in **Abandoned Carts → Settings → General Settings**, and set `maxEnrollmentsPerRun` in `config/abandoned-cart.php` if it isn’t already there.
- Fixed the remaining recovery emails failing for carts left on a site that was deleted while they were in recovery.
- Fixed a scheduled run marking a due recovery email as Failed, as an interrupted send, when it started between new files arriving and `php craft up` finishing, such as when updating from 5.0 or updating Craft Commerce. Runs are now skipped until then, and due emails go out afterwards.
- Fixed Craft’s garbage collection failing, and scheduled runs stopping before they sent any emails, when a setting such as Keep History For or Contact Limit was set to a very large number of days.
- Fixed carts whose emails had finished or been stopped entering recovery again, and being sent every overdue email at once, when Recovery Ends After or Abandoned After was made longer after Keep History For had removed their records.
- Fixed a cart in recovery entering recovery a second time, and its customer getting the sequence’s emails twice, when more than 500 carts in recovery had changed since the last run, such as after the scheduler had stopped for a while.
- Fixed carts left before a sequence was switched on being emailed, with all their overdue emails at once, after Abandoned After was made longer.
- Fixed a Custom Rules sequence matching carts it shouldn’t after its page was saved, once everything one of its rules looks for had been deleted or changed, such as a customer or a shipping method. The rule is now kept until you choose something else or remove it, and the sequence page says why.
- Fixed the Returning Customers menu saving the position of the chosen number rather than the number itself, so a sequence set to at least 2, 3, 5 or 10 completed orders took customers with 1, 2, 3 or 4, and a number above 4 set by a preset became 1 when the page was saved. The page now shows the number each sequence really uses, so check each Returning Customers sequence’s **Who Gets This Sequence** setting.
- Fixed carts entering recovery and being emailed again when the customer changed them just before staff stopped their emails, or just before they ordered from another cart.
- Fixed a cart deleted from Commerce’s Orders screen and restored before the next run having its remaining recovery emails moved later, with “Cart changed” in its history. A restored cart whose recovery had ended for another reason, such as being stopped by staff, or that was skipped, is now picked up again only once the customer changes it.
- Fixed some skipped carts being skipped again on every run for up to a week, so one cart showed as many skipped carts on the Carts screen and in the Overview, and a cart in recovery logging “Cart changed” when it hadn’t. It could happen to any cart with an address.
- Fixed a cart’s remaining emails moving later, or a stopped cart’s emails being sent again, when a customer had to sign in after following a recovery link, or when Commerce filled in their address, shipping method or payment source.
- Fixed a cart’s remaining emails moving an hour too early or too late, when the cart changed or an email was sent with Send Now and the move crossed a daylight saving change.
- Fixed saving a sequence’s page clearing the settings of a custom audience, such as those a preset gave it. A sequence that has already lost its settings needs them set again, for example by creating a new sequence from the preset.
- Fixed Recovery Ends After, Attribution Window and Contact Limit showing a value that isn’t a whole number of hours, such as 90 minutes, as 90 hours, so saving General Settings or a sequence again stored it 60 times longer.
- Fixed sequence presets dropping the decimal part of an email’s delay, so 0.5 days was saved as “Straight away” and 1.5 hours as 1 hour.
- Fixed the email editor’s **Discount Code** field still showing the old code after typing one that isn’t listed, or after using **Start From**, so an email could be saved with the old code, or with none.
- Fixed a discount code typed into an email’s **Discount Code** field not being saved, and a deleted one being kept, when **Save** or **Add Email** was clicked straight after typing.
- Fixed the default sequence ignoring a store’s own Three Reminders preset, and the email templates it uses, when deploying project config installs the plugin.
- Fixed installing the plugin with `craft plugin/install` or from the control panel removing a store’s email templates from project config, and replacing its sequence presets with the built-in ones, when the project config files already had them.
- Fixed saving General Settings on Craft versions before 5.8.22 still copying settings from `config/abandoned-cart.php` into project config when they weren’t stored there yet, so pausing sending on a development site could also pause it on the live site. Values that were already copied stay, so check `plugins.abandoned-cart.settings` in project config for any that were only meant for one environment.
- Fixed saving General Settings clearing a setting in project config when `config/abandoned-cart.php` sets it to `null` for that environment, so turning off consent on a development site could also turn it off on the live site. A setting that was already cleared stays cleared, so check General Settings on your live site, starting with Consent Field.
- Fixed an error when deploying project config changes where one email template takes over a handle that another one gives up.
- Fixed a customer being unsubscribed without confirming, when another form in the Page Template’s layout, such as a login form, failed on the unsubscribe page.
- Fixed a recovery link showing “Welcome back. Your cart is just as you left it.” when opening it had removed an item, lowered a quantity or changed a price. The notice now says that some items or prices have changed. If you’ve translated or reworded the notice, add the new text to your translation file.
- Fixed recovery links in emails sent by 4.x showing a “This link isn’t valid” page once the customer had signed in, on Craft Commerce 5.7.10 and later.
- Fixed customer pages not using the Page Template on sites that leave `twig` out of Craft’s `defaultTemplateExtensions` config setting.
- Fixed the `{fullName}` token, and `cart.fullName` in custom email templates, leaving out middle names and other parts of a customer’s name, or combining the names on their address and account.
- Fixed the docs saying that customers always return to their recovery link after signing in. A sign-in form with its own redirect, such as the one in Commerce’s example templates, sends them elsewhere without the notice or discount code, and the docs now show what to change.
- Fixed the high-value carts guide setting up its discount with a condition on the order’s total, which made Commerce remove the code at checkout from carts just over the minimum. The guide now uses an Item Subtotal condition, so change yours if you followed it.
- Fixed addresses added to Do Not Email with Add Address, or from the 4.x blocklist when upgrading, not being linked to the customer’s user account, so their record said Guest and couldn’t be found by name.
- Fixed Add Address on the Customers screen saying an address won’t be emailed when a plugin or module had stopped the change, or failing with an error when one stopped a new address being saved.
- Fixed **Add to Do Not Email** on the Customers screen keeping customers selected after the view stopped listing them, so using it again counted customers that weren’t shown.
- Fixed a customer’s Can be emailed switch staying where it was moved when the change couldn’t be saved, so a customer who could still be emailed could look as if they were on Do Not Email.
- Fixed a cart’s Journey showing the time an email was sent as though it was when the customer clicked it.
- Fixed clicks imported from 4.x not showing in a cart’s Journey.
- Fixed the Overview’s Next 24 Hours count, and the Journey on a cart’s page, showing emails that had been deleted from their sequence as still scheduled.
- Fixed a cart’s page, the Carts list and the Overview’s Next 24 Hours count showing an email as still to be sent when the cart’s recovery period ends before it can be.
- Fixed the page for a cart in recovery saying “All emails sent” when its sequence had no emails to send.
- Fixed a recovered cart’s page dropping the number of the order that recovered it, and the line saying the customer completed a different cart, once that order was deleted from Commerce’s Orders screen.
- Fixed a cart’s page saying Commerce no longer has the cart when its items had all been removed.
- Fixed a skipped cart’s page saying the consent field wasn’t switched on for the order, when the field is on the customer’s account.
- Fixed the customer page showing the date of a customer’s first guest cart as the date their account began. It now only says whether they have an account.
- Fixed the Sequences list showing “No carts yet” for a sequence that has had carts, but none in the last 30 days.
- Fixed a sequence’s Emails Sent and Click Rate on the Overview leaving out emails that have since been deleted from the sequence.
- Fixed the Table view of the Overview’s Recovered Revenue chart showing the current period’s dates beside the previous period’s revenue. The chart’s tooltip now shows the previous day’s date too.
- Fixed searches on the Carts screen getting slower as cart history built up.
- Fixed customers without carts being listed first on PostgreSQL when sorting Customers by Last Abandoned, newest first, and carts without an email address when sorting Carts by Customer, Z to A.
- Fixed Custom Rules not offering the order’s custom fields on Commerce versions before 5.1.1. On those versions, multi-site stores are no longer offered Craft’s Site, Site Group and Language rules, which matched either every cart or none. A sequence that has one saved now matches no carts until you choose another audience for it. Use Commerce’s Order Site rule or the sequence’s Sites setting instead.
- Fixed a sequence’s page not saying why it couldn’t be saved, or switched off, once the plugin or module that added its audience was gone.
- Fixed a sequence’s switch in the Sequences list staying where it was moved when the change couldn’t be saved, so a sequence that was still on could look off.
- Fixed the Sequences list saying “Off” beside a sequence that had just been switched on, until the page was reloaded.
- Fixed changing the order of sequences setting a new **Last Changed** date on every sequence in the list, including those that hadn’t moved.
- Fixed double-clicking a preset or **Blank Sequence** in the New Sequence dialog creating the sequence twice.
- Fixed the notice after creating a sequence from a preset naming only the last email that falls back to the default template, when several of its emails use a template the site doesn’t have.
- Fixed an email template not becoming the default when Default Template was switched on and the first save failed, such as for a handle that was already in use.
- Fixed an error when an email template or sequence preset was saved with a blank name while Dev Mode was on.
- Fixed the Sequences list and cart pages not saying which sites a sequence is limited to.
- Fixed JavaScript errors when opening the default sequence.
- Fixed clicking a field’s label in an email just added to a sequence preset putting the cursor in another added email, when more than one had been added since the preset was last saved.
- Fixed the setup messages on the Overview and Sequences screens saying the default sequence has three reminders and uses the bundled design after its emails or their template had been changed.
- Fixed the Overview’s setup checklist leaving out the first email’s own delay when it says how long a cart goes without changes before that email.
- Fixed System Status often not saying “Started by the cron job” on busy sites whose cron job was running normally. On sites without a cron job, Craft’s queue now starts a run every six minutes at most, instead of every five.
- Fixed the 4.x console command and scheduler URL not being listed in Craft’s Deprecation Warnings utility when they’re used.
- Fixed the end of an email, including its button and discount code, being cut off in the email editor’s preview on laptops and smaller screens.
- Fixed **View Order** covering the end of the credited email’s subject on a recovered cart’s page, on phones or when the subject is long.
- Fixed email addresses covering the next column of the Carts and Customers screens, on phones and in narrow windows or when the address is long.
- Fixed the Overview’s Sequence Performance table, and the Sequence Presets and Email Templates tables, running past the edge of their cards on phones and in narrow windows.
- Fixed the email address in the sidebar of a cart’s or customer’s page being split into two columns in Firefox.
- Fixed longer entries in an email’s **Discount Code** list being cut off on phones and in narrow windows.
- Fixed the Carts and Customers sidebars not highlighting the selected source, or styling the “Sequences” heading, on Craft 5.6 and 5.7.
- Fixed the drag handles on the Sequences page, and the “Recovery is off” icon on System Status, not showing on Craft 5.6 and 5.7.

## 5.2.0 - 2026-12-19

### Changed
- Email previews, test emails and **Try It With a Real Cart** now only accept the incomplete carts their menus offer. Custom code that sends any other order gets a “not found” response.
- Improved how quickly the Overview loads on stores with many sequences, or a long history of recovered carts.

### Fixed
- Fixed a moderate-severity denial of service vulnerability.
- Fixed a moderate-severity information disclosure vulnerability.
- Fixed a low-severity content injection vulnerability.
- Fixed a low-severity information disclosure vulnerability.
- Fixed the upgrade from 4.x stopping, and leaving the site unavailable, when a reminder’s subject was longer than 255 characters. An upgrade that has already stopped for this reason finishes when it’s run again. Email subjects can now be any length.
- Fixed an order not recovering a cart left under an earlier email address of the same account, when the customer had changed their account’s email address more than once.
- Fixed a recovered cart’s page showing the order’s amount in the wrong currency, when the order was in another currency and had since been deleted from Commerce’s Orders screen.
- Fixed the Abandoned Carts tab on a user’s account showing the status and carts for their old email address after they changed it.
- Fixed the plain text version of a recovery email leaving out the link of an image button, which could leave it with no link back to the cart.
- Fixed a customer being emailed about another cart before their Contact Limit had passed, when Keep History For was shorter than the Contact Limit and had removed the record of their last email. A recovery that sent an email is now kept until the longest Contact Limit has passed.
- Fixed sequence presets saving with preview text, a heading, a button label or a discount code too long for an email, which stopped a sequence being created from the preset.
- Fixed deleting an email, and Make Default for an email template, reporting success when a plugin or module had stopped the change.
- Fixed a JavaScript error when opening a sequence preset where admin changes are off.
- Fixed the Customers sidebar’s counts not changing after adding customers to Do Not Email, until the page was reloaded.

## 5.1.0 - 2026-12-11

### Fixed
- Fixed a Custom Rules sequence taking every abandoned cart, or more carts than its rules allow, ahead of the sequences below it, once one of its rules could no longer be loaded, such as after its order field was deleted or taken off the order field layout, or the plugin it came from was turned off. The sequence now matches no carts until the rule loads again, its page, Try It and System Status say why, and saving its page keeps the rule.
- Fixed Pause All Sending, and switching a sequence off, not stopping a run that was already sending, so the rest of its emails (up to 100) still went out.
- Fixed each scheduled run marking a due recovery email as Failed, as an interrupted send, while Craft Commerce was disabled. Runs are now skipped until Commerce is enabled again, and due emails go out then.
- Fixed a recovery link showing “Welcome back. Your cart is just as you left it.” on an empty cart, and counting as a click, when none of the cart’s items could still be bought and Commerce removed them as the link restored the cart. The link now shows the “This cart is empty” page.
- Fixed a cart’s value staying at what it was when it entered recovery after the customer changed the cart, so Value in Recovery, the funnel, the Carts screen and the cart’s page showed an out-of-date total.
- Fixed recovery emails and test emails not using the sender and Reply-To address set for the cart’s site under Site Overrides in Craft’s email settings.
- Fixed the sequence page and System Status not warning about an email that’s due when its sequence’s recovery period ends, or later, which is never sent. The sequence page now names each one and how long the recovery period needs to be, and System Status’s Sequences check needs attention while a sequence that’s on has one.
- Fixed a cart with a Commerce custom line item stopping every scheduled run while a Products sequence was switched on, failing each of its recovery emails, and erroring on its Abandoned Carts page.
- Fixed carts waiting for a slower sequence filling each run’s enrolment limit, which delayed carts ready for a faster sequence.
- Fixed an unsubscribe made while a customer was on Do Not Email being lost, so removing them from Do Not Email made them emailable again.
- Fixed a cart’s remaining recovery emails going to a new email address it was given while in recovery, such as one corrected at checkout or an account signed in to, without checking that address against Do Not Email, unsubscribes, Blocked Domains, consent or the Contact Limit, and with an unsubscribe link that unsubscribed the cart’s previous address. The recovery now ends as “Email address changed”, and the cart is picked up again for the new address.
- Fixed carts with an internationalised email address, such as `jörg@example.de` or one at an IDN domain, being skipped as “Excluded by a plugin” instead of emailed, and the reminder preferences form failing for those customers. Do Not Email and Blocked Domains match these addresses in Unicode or punycode (`xn--`) form, including Do Not Email addresses already saved in punycode form.
- Fixed the account reminder preference changing the record for a customer’s old email address after they changed their account’s email address, so their carts were still emailed. `craft.abandonedCart.getCurrentCustomer()` now returns the record for the account’s current email address.
- Fixed custom email templates on multi-site installs using another site’s `siteUrl`, `siteName` and global sets, which could send a 4.x-style `{{ siteUrl ~ checkoutLink }}` recovery link to the wrong site.
- Fixed the 4.x `abandoned-cart/reminders/schedule-emails` console command failing with “Unknown option: --silent”, which stopped 4.x cron jobs that passed `--silent` from running after the upgrade.
- Fixed the upgrade from 4.x copying environment variables in the discount code, reminder subjects and reminder template paths as literal text. Emails showed or applied a code like `$DISCOUNT_CODE`, or couldn't find their template.
- Fixed the default sequence’s emails not using the 4.x Reminder email templates after upgrading from 4.x on environments that receive the upgrade through project config, so they sent with the bundled design.
- Fixed a blank or zero Recovery Ends After in General Settings, or a zero one on a sequence, being saved, which stopped any cart from being picked up or emailed.
- Fixed carts that were stopped, skipped or replaced by a newer cart being picked up again, with their overdue emails sent together, once Keep History For removed their records while a sequence’s Abandoned After and Recovery Ends After still reached them.
- Fixed saving General Settings turning off consent checking when the chosen consent field had been deleted or its handle changed, as the Consent Field showed None instead of the missing field.
- Fixed a recovery link from an email sent before a newer cart in another Commerce store took over the recovery showing an empty cart, and breaking add to cart in the first store for that browser.
- Fixed the upgrade from Abandoned Cart 4 failing with a foreign key error, and leaving the site unavailable, when a 4.x cart belonged to an order from a site that has since been deleted.
- Fixed 4.x carts showing twice on the Carts screen and counting twice in the Overview when the upgrade from Abandoned Cart 4 was run again on MySQL after stopping part-way. The converted email templates now also reach project config in that case.
- Fixed the site failing to load when `deliveryPaused` is set in the config file with `App::env()` and the environment variable isn't set.
- Fixed the upgrade guide saying to update `config/abandoned-cart.php` once the upgrade had run, which left environments that upgraded after the updated file was deployed with the 4.x default email subjects and delays, no discount code, and none of the 4.x blocklist's email addresses on Do Not Email. The guide now says to keep the 4.x settings until every environment has upgraded.
- Fixed the upgrade from Abandoned Cart 4 failing when `config/abandoned-cart.php` set `maxEnrollmentsPerRun` above 1000. The value now converts to 1000, the most 4.x used.
- Fixed a 4.x upgrade that failed in the control panel’s updater losing the 4.x settings, email subjects, timing, discount code, templates and blocklist when it was run again, and leaving two default email templates in project config.
- Fixed every cart being skipped as Didn’t opt in when the consent field has its own handle in the order or user field layout, while System Status said consent was working.
- Fixed following a recovery link from a different device or network moving the cart’s remaining emails later, as if the customer had changed the cart.
- Fixed site and control panel requests queuing an extra run while the cron job’s run was still working, which could hold a queue worker, repeat the run and make System Status say runs were started by Craft’s queue.
- Fixed carts not being picked up by a sequence with a longer Abandoned After when it was switched on together with a sequence with a shorter one.
- Fixed prices in recovery emails, previews and test sends not always being formatted for the email’s language. On multi-language stores they could follow whichever cart was sent first in a run, or the signed-in user’s formatting locale.
- Fixed recovery links for a customer account’s cart looping between the link and the login page when followed by someone signed in to a different account. They now see a page saying the cart belongs to another account.
- Fixed recovery links in emails already sent applying the email’s current discount code, so changing or clearing the code, or deleting the email or its sequence, took away the code the customer was sent.
- Fixed the Carts and Customers screens’ search matching letter case exactly on PostgreSQL, so an email address or name typed in a different case found nothing.
- Fixed switching sources on the Carts and Customers screens keeping the previous source’s page and selection, which could show an empty list, hide a source’s newest rows, or apply Add to Do Not Email to customers no longer shown.
- Fixed Commerce’s cart purge, the history purge and Delete Customer getting slower as cart history grew on PostgreSQL.
- Fixed the Carts and Customers screens getting slower as cart history built up. The Carts list now reads only the carts up to the page it shows, and the Customers list reads the history once per page instead of twice.
- Fixed customers disappearing from the Customers screen, its counts and search once Keep History For removed their last cart, which left their status and Delete Customer out of reach.
- Fixed the plain text version of recovery emails showing HTML entities such as `&#039;` and `&amp;` for apostrophes, ampersands and quotes in the email’s message, and doubling single line breaks. Plain text templates can now output the new `messageText` variable, so if you’ve copied the bundled templates, replace the `message | replace(…) | striptags` line in `text.twig` with `{{ messageText }}`.
- Fixed recovery emails for carts on different sites showing an item’s product title, variant title and URL from another site’s cart handled earlier in the same run, rather than the cart’s own site.
- Fixed abandoned cart emails ignoring the order's language and the `resolveLanguage` event, and rendering in the site's language instead, when Craft's queue ran from a front-end page request.
- Fixed a slow or unresponsive mail server keeping a background run going past Craft’s queue job time limit, which left the email being sent marked as interrupted with no retry, recorded no run in System Status, and held up later runs. A run now stops starting new emails after three minutes and stops picking up new carts after a minute and a half, and the rest are handled on the next run.
- Fixed a cart restored from Commerce’s trash after its recovery ended as Cart deleted being sent its recovery emails again, several at once. A restored cart now enters recovery again only once the customer changes it.
- Fixed deleting a cart in recovery from Commerce’s Orders screen moving its remaining emails later and logging it as a cart change, instead of ending its recovery as Cart deleted on the next run.
- Fixed a cart the customer had left before changing the cart in recovery, such as one a recovery link replaced in their browser, taking over or replacing that recovery, so the remaining emails showed and restored the cart they’d stopped using.
- Fixed an order counting twice in the Overview when it fell within the attribution window of two of the customer’s carts, such as when buying an earlier cart after a newer one had started its emails. This applies to orders placed after updating, so earlier figures aren’t recalculated.
- Fixed recovery links saying the order was already complete, and not restoring the cart, after the customer completed a different cart, such as on another device.
- Fixed an order from a different cart not counting as recovered when it came within the attribution window but after the recovery period had ended.
- Fixed image transforms in custom email templates using Craft’s temporary transform URL, so images in sent emails broke or showed a different image once the asset transform index was cleared.
- Fixed a queued “Sending abandoned cart emails” job getting stuck and erroring on every queue run after Abandoned Cart was disabled or uninstalled.
- Fixed Send Now, Retry, Run Now, sending test emails, creating a sequence, and deleting a customer, sequence or email template showing an error page instead of their message when the action couldn’t be completed, such as while sending is paused.
- Fixed the upgrade from 4.x importing reminders that a `beforeMailSend` listener cancelled or that failed to send as sent emails, which counted them on the Overview, counted later orders from those carts as recovered and held back the customer’s next cart under the Contact Limit.
- Fixed upgrading from Abandoned Cart 3 or 4 putting a customer into recovery once for each of their carts that was waiting for its second reminder, which sent them email 2 for every cart.
- Fixed pressing Escape in the email editor’s Send a Test dialog also closing the email panel and losing its unsaved changes.
- Fixed choosing a period from the Overview’s date range menu leaving the control panel on sites that don’t omit `index.php` from URLs.
- Fixed System Status reporting Sending as ready, with an “Everything’s working” verdict, when Craft’s sender address was missing or invalid, such as an unset environment variable. It now flags the problem as the Overview’s setup checklist does.
- Fixed an email message containing a “<”, such as “We <3 our customers” or “Orders <$50 ship free”, losing its paragraphs and being cut off at the “<” in the plain text version.
- Fixed the Contact Limit not counting emails about a cart that was later permanently deleted, such as by Commerce’s cart purge, so the customer’s next cart could start a new sequence while their customer page still showed a later Next Sequence date.
- Fixed creating a sequence from the Reminders, Then a Discount preset, or from any preset whose name has punctuation such as a comma, apostrophe or bracket, showing an error page instead of opening the new sequence.
- Fixed sequence handles not being shown anywhere in the control panel, so the `matchAudience` example that narrows a sequence by its handle couldn’t be followed. The sequence page’s sidebar now shows the handle.
- Fixed a sequence limited to a site that was later deleted being opened up to every site the next time it was saved, and its sequence page not showing the deleted site.
- Fixed the Overview and sequence pages reading every email sent in the kept history to count the emails sent in the last 7 or 30 days.
- Fixed a Products sequence dropping chosen products that aren't in the primary site, or are in the trash, the next time the sequence was saved. The sequence page now shows them, and warns when a chosen product has been deleted or no longer exists.
- Fixed Send Now sending the email after the one a cart’s page offered when it was clicked twice, used from a second tab, or used while a run was already sending that email. Staff are now told that email has already been sent or is being sent.
- Fixed the attribution window running from the wrong email when staff retried a failed email after a later one had been sent, so an order within the window of the retried email wasn’t counted as recovered, and the cart’s page showed an earlier cutoff.
- Fixed carts already in recovery still being emailed after their customer’s domain was added to Blocked Domains. These carts now end with the reason “Blocked domain” when their next email falls due, and count under “Stopped by staff” on the Overview.
- Fixed saving an email template with the same handle as another template apart from letter case causing an error on MySQL, and taking the default flag off the current default template when Default Template was switched on.
- Fixed the recovery and unsubscribe links in a cart's later emails opening on the site the cart was on when it entered recovery, after the customer switched to another site of the same store (such as another language).
- Fixed Copy Templates adding a `.twig` copy of the bundled design beside an email template already written with another extension, such as a 4.x `.html` template, so emails used the bundled design instead. Copies now also use the site’s `defaultTemplateExtensions`, so they’re found when it leaves out `twig`, and a path entered with its extension, such as `first.html`, no longer gets a stray `first.html.twig`.
- Fixed double-clicking **Add Email** in the email panel adding the email to the sequence twice. The button now shows a spinner until the save finishes.
- Fixed a cart left on a site that has since been deleted stopping every scheduler run with a foreign key error, so no recovery emails went out until that cart aged out.
- Fixed the setup checklist and System Status showing sending as ready when Craft’s sender name pointed at an environment variable that wasn’t set, which stops every email going out.
- Fixed a customer’s Carts table showing another cart’s email progress on a skipped cart.
- Fixed email previews and test sends with the sample cart showing the site’s name in place of the Commerce store’s name for `{storeName}` and in the bundled design.
- Fixed the **+ Add email here** buttons staying available on a sequence that already had five emails, and the email panel saying only “Couldn’t save email.” without the reason.
- Fixed the Carts table on a customer’s record and on a user account’s Abandoned Carts tab showing each cart’s abandoned time in UTC rather than the site’s time zone.
- Fixed carts skipped as “Excluded by a plugin” showing no customer in the Carts list, so they couldn’t be opened or found by searching their email address, and showing no email address on their page.
- Fixed a cart’s page showing an attribution window cutoff an hour off from the one used to credit orders when the window spans a daylight saving change.
- Fixed a sequence’s emails showing “Not sent yet” when they had been sent, but not in the last 30 days.
- Fixed the Overview funnel’s See why link listing every skipped cart ever recorded, rather than the skipped carts from the selected period that its count refers to.
- Fixed a cart restored from a link in an email sent by Abandoned Cart 4 not counting as a click on that email, for links followed from now on, so its recovery showed **Bought without clicking** and its history read “Cart restored from email ’s link”.
- Fixed customer pages shown inside a Page Template missing the CSS, JavaScript and head tags the layout registers, such as with `{% css %}`, `{% js %}` or an asset bundle.
- Fixed the Email Templates and Sequence Presets editors showing a Save button where admin changes aren’t allowed, which made the template or preset look blanked out when used. They’re now read-only with Craft’s notice, as General Settings is.
- Fixed a cart's page counting orders placed after the cart was abandoned, including the order that recovered it, as the customer's earlier orders.
- Fixed a customer’s record and their user account’s Abandoned Carts tab showing no lifetime orders in Commerce after the customer changed their account’s email address.
- Fixed an email whose sending was interrupted, such as by a server restart, showing as Failed on the cart’s page without a matching line in its Full History.
- Fixed recovery emails showing “US” as the store’s address in the footer when the store’s location in Commerce hadn’t been filled in.
- Fixed background runs getting slower as a store's order history grew, because finding abandoned carts read every order the store had taken.
- Fixed Try It With a Real Cart giving the audience as the reason a cart doesn’t match when the cart is from a site the sequence isn’t limited to. It now says which site the cart is from and which sites the sequence is for.
- Fixed Try It With a Real Cart warning that a sequence lower in the list, such as the default sequence, would take the cart first when the sequence being tried was switched off.
- Fixed a cart’s page and the Carts screen saying its next email sends on the next run while sending is paused or its sequence is switched off, and misreporting emails that were deleted from its sequence.
- Fixed the `afterEnroll` event and `Recoveries::enroll()` giving a recovery whose `abandonedAt` was moved later by the sequence’s Abandoned After time.
- Fixed Add Address replacing an address's Do Not Email note, and who added it and when, when the address was already on Do Not Email.
- Fixed a recovered cart's page and the Overview's Recent Recoveries showing the order's amount in the cart's currency when the customer completed the order in a store with a different currency.
- Fixed a customer’s record and the Abandoned Carts tab on their user account being slow, running out of memory or failing on PostgreSQL for an address with tens of thousands of carts, such as a checkout monitor. The Carts table now lists the 50 newest carts and links to the rest on the Carts screen.
- Fixed a customer’s Patterns card saying they click but rarely buy when they had clicked more than one email for a cart they went on to buy, or while a clicked cart was still in recovery, and its counts mixing emails with carts.
- Fixed each email’s Recovered and Revenue in the Overview’s Sequence Performance counting orders placed in the period rather than carts abandoned in it, so a sequence’s emails didn’t add up to its own figures.
- Fixed Try It With a Real Cart and the email editor’s Previewing with only offering the 25 most recently changed carts. Both now search the store’s incomplete carts by email or order number as you type.
- Fixed removing an unsubscribed customer from Do Not Email failing with a database error once the user account that recorded their unsubscribe had been permanently deleted.
- Fixed a cart whose email failed to send showing “All emails sent” on its page and in the Carts list, and ending as “Emails finished” instead of “Recovery period ended”, which disagreed with the Overview’s “Email failed to send”.
- Fixed saving or adding an email failing with a server error when its email template had been deleted after the sequence page was loaded. The email now uses the default template, as emails using a deleted template already do.
- Fixed the email editor’s Discount Code menu labelling an email’s Commerce coupon code as “Not found in Commerce (disabled)” when the code wasn’t among the first 500 listed or differed from the coupon only in letter case.
- Fixed switching on Override Recovery Defaults for a sequence saving the current Abandoned After, Recovery Ends After, Attribution Window and Contact Limit as its own, so later changes in General Settings no longer reached it. These fields now start blank with the Recovery Default as a placeholder, and any left blank keep following General Settings.
- Fixed the View in Commerce, Customer page, View Order and Commerce Order links on customer and cart pages showing for staff without the Commerce and user permissions to open them, which led to a 403 page.
- Fixed the history of a cart imported from 4.x as recovered before any reminder was sent reading “credited to email” with no email number. It now says the order was completed with no email sent.
- Fixed saving General Settings copying settings from `config/abandoned-cart.php` into project config, so a value meant for one environment, such as pausing sending on a development site, was deployed to the others. Those fields are now disabled.
- Fixed an email template with a Plain Text Template but no HTML Template sending the bundled plain text version instead of its own, and Copy Templates not copying the bundled plain text template to its path. These templates now send the bundled design’s HTML with your plain text version, or the bundled plain text version while that file can’t be found.
- Fixed recovery links with a discount code replacing a working coupon code the customer had already applied to their cart.
- Fixed a sequence’s Last Changed not moving when its emails were edited, added or deleted.
- Fixed a customer who unsubscribed being made emailable again by completing a cart that was in recovery before they unsubscribed, because that cart’s consent field was already switched on.
- Fixed the upgrade from Abandoned Cart 4 sending email 2 at the same time as email 1 when the 4.x second reminder delay was the same as the first or shorter. Email 2 now waits the second delay after email 1, as the 4.x second reminder did.
- Fixed Run Now clearing System Status’s Overdue warning and changing when the next scheduled run was expected, so a stopped cron job showed as working.

## 5.0.2 - 2026-11-29

### Fixed
- Fixed a moderate-severity information disclosure vulnerability.
- Fixed a fresh `craft install` failing when project config lists Abandoned Cart before Commerce, as it does by default. The Commerce order foreign keys are now added once Commerce is installed. ([#104](https://github.com/verbb/abandoned-cart/issues/104))
- Fixed a fresh `craft install` failing with a duplicate `default` email template when project config already holds Abandoned Cart’s email templates. ([#105](https://github.com/verbb/abandoned-cart/issues/105))

## 5.0.1 - 2026-11-24

### Changed
- The Overview’s setup checklist now shows only on new installs, and stays until the first cart enters recovery, in place of the separate Recovery Is On page. Sites that already had Abandoned Cart go straight to the Overview’s results.
- The setup checklist now uses Plugin Kit’s shared checklist, without the progress bar or the Last 30 Days card.
- The setup checklist’s Review your emails step now ticks once the default sequence has been opened, not only once it’s been changed.
- Sequence Presets now shows an empty state when there are no presets, including straight after the last one is deleted.
- The Overview’s Recent Recoveries and Why Carts Didn’t Recover cards now show empty states when there’s nothing to list.
- The Carts and Customers screens’ empty-state headings no longer end in a full stop.

### Fixed
- Fixed the setup checklist marking Check your sending details as done when Craft’s sender address was missing, sending was paused or the consent field no longer existed.

## 5.0.0 - 2026-11-18

> {warning} Before upgrading to Abandoned Cart 5, review the [Upgrading from v4](https://verbb.io/craft-plugins/abandoned-cart/docs/v5/get-started/upgrading-from-v4) guide for breaking changes and required migration steps.

### Added
- Added sequences of up to five recovery emails, each with its own audience (cart value, returning customers, first-time customers, products or custom order rules), sites, timing and optional discount code. A default sequence, All Other Carts, catches every cart that no other sequence matches.
- Added sequence presets, managed under Settings → Sequence Presets and kept in project config, and the `Presets::EVENT_REGISTER_PRESETS` event for adding, changing, reordering or removing them in code.
- Added an email editor with tokens, a live preview using a sample cart in the store’s currency or a real cart, and test sends.
- Added email templates, stored in project config, with a responsive bundled design that needs no template files and an option to copy it to your own templates.
- Added the Overview, with recovered revenue, recovery rate, a recovery funnel, sequence and email performance, and a setup checklist for new installs. Carts from blocked domains are left out of its figures.
- Added the Carts screen and cart pages, with each cart’s journey and history, skipped carts with their reasons, Send Now, Stop Emails and Retry actions, and a Can be emailed switch.
- Added the Customers screen and customer pages, with Can be emailed, Unsubscribed and Do Not Email statuses, and an Abandoned Cart tab on Craft user accounts. Removing a customer from Do Not Email restores the status they had before, so an unsubscribed customer stays unsubscribed.
- Added a Delete Customer action, which removes a customer and their cart history for erasure requests.
- Added unsubscribe links and one-click `List-Unsubscribe` headers to every recovery email, with a confirmation page for customers.
- Added `craft.abandonedCart.getCurrentCustomer()` and the `abandoned-cart/preferences/save` action, so signed-in customers can turn cart reminders off or on from their account.
- Added the Consent Field, Blocked Domains, Only Returning Customers, Contact Limit, Attribution Window, Recovery Ends After and Pause All Sending settings, with per-sequence overrides for recovery timing and the return page.
- Added a Page Template setting so expired-link and unsubscribe pages can render inside the site's layout.
- Added System Status, which shows how the scheduler is being started, its last run and the last 24 hours of runs, the cron job to add, health checks for sending, recent failures, email templates and consent, and a Run Now action. It works where admin changes aren't allowed.
- Added the Manage sequences and send emails, Manage Do Not Email, Delete customers and View System Status permissions.
- Added events for sequences, emails, email templates, audiences, enrolment, consent, recovery links, sending, rendering and customers.
- Added the `compatibilityMode` setting, on by default, which keeps the 4.x email template variables, the `beforeMailSend` event, the 4.x console command and the 4.x scheduler URL working while sites update. The event, command and URL log deprecation warnings.

### Changed
- Upgrading from 4.x runs a one-time migration that converts 4.x settings, reminders, templates and the blocklist into the default sequence, email templates, Do Not Email statuses and the new settings, and imports 4.x reminder history.
- The scheduler command is now `abandoned-cart/recoveries/run`, and sends due emails itself rather than queueing a job for each email. When cron isn't available, web requests queue a run while a sequence is on.
- Recovery links now restore carts that belong to an account only for that customer, after signing in, and show a page explaining expired or invalid links.
- Recovery links now apply the email’s discount code to the restored cart, and the bundled email says so. Applying the code doesn’t count as a cart change, so the remaining emails keep their times.
- When a customer abandons a newer cart, it now takes over the recovery of their older one, keeping its sequence and the times of its remaining emails.
- Any order a customer completes now ends their recovery, even when it’s from a different cart, and counts as recovered when it comes within the attribution window after an email, with or without a click.
- Failed emails are now retried automatically, up to three tries.
- Abandoned Cart now requires Craft CMS 5.6 or later.

### Deprecated
- Deprecated the `checkoutLink`, `discount` and `currentSite` email template variables. Use `recoverUrl`, `discountCode` and `site` instead.
- Deprecated `Carts::EVENT_BEFORE_MAIL_SEND`. Use `Attempts::EVENT_BEFORE_SEND` instead.
- Deprecated the `abandoned-cart/reminders/schedule-emails` console command. Use `abandoned-cart/recoveries/run` instead.
- Deprecated the `abandoned-cart/carts/find-carts` scheduler URL and the `passKey` setting. Use `abandoned-cart/recoveries/run` from cron instead.

### Removed
- Removed or replaced the `firstReminderDelay`, `secondReminderDelay`, `firstReminderSubject`, `secondReminderSubject`, `firstReminderTemplate`, `secondReminderTemplate`, `discountCode`, `disableSecondReminder`, `restoreExpiryHours`, `recipientCooldownHours`, `staleRecordRetentionDays`, `recoveryUrl`, `previousOrderRequired`, `blacklist` and `includeBlacklisted` settings. The upgrade guide maps each one to its replacement.
- Removed the `Carts::EVENT_BEFORE_SAVE_CART` and `Carts::EVENT_AFTER_SAVE_CART` events, the `CartEvent` class and the 4.x cart model and record.
- Removed the 4.x `getCarts()` and `getService()` plugin services and their methods.
- Removed the bundled `abandoned-cart/emails/first` and `abandoned-cart/emails/second` email templates.

## 4.0.20 - 2026-11-01

### Fixed
- Fixed changes to the message in the `beforeMailSend` event not being used when sending abandoned cart emails.
- Fixed the app language and template mode not being restored after an abandoned cart email was sent or cancelled by the `beforeMailSend` event, which could affect later queue jobs.
- Fixed the log message for an abandoned cart email that couldn’t be sent not including the recipient’s email.
- Fixed the dashboard showing “undefined” links for guest customers and for carts whose order no longer exists.

## 4.0.19 - 2026-10-15

### Changed
- Updated Craft API usage to avoid deprecated calls.

### Fixed
- Fixed an error when loading the cart list and dashboard after an abandoned cart has been recorded. ([#103](https://github.com/verbb/abandoned-cart/issues/103))

## 4.0.18 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 4.0.17 - 2026-10-05

### Fixed
- Fixed a moderate-severity improper control of interaction frequency vulnerability.
- Fixed a moderate-severity race condition vulnerability.
- Fixed a moderate-severity credential exposure vulnerability.
- Fixed a low-severity capability expiration vulnerability.
- Fixed a low-severity race condition vulnerability.
- Fixed an error when finding abandoned carts on MySQL databases with mixed collations.

## 4.0.16 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

### Fixed
- Fixed a low-severity improper authentication vulnerability.

## 4.0.15 - 2026-09-30

### Changed
- Route plugin settings through the plugin’s authorized settings controller.

### Fixed
- Fixed a high-severity database query vulnerability. ([GHSA-64c9-6vf2-3894](https://github.com/verbb/abandoned-cart/security/advisories/GHSA-64c9-6vf2-3894))
- Fixed a moderate-severity authorization bypass vulnerability.

## 4.0.14 - 2026-09-23

### Changed
- Render reminder email subjects and template-path expressions in Twig sandbox.

## 4.0.13 - 2026-09-20

### Fixed
- Fix discount codes in the bundled reminder email templates for Craft Commerce 5.

## 4.0.12 - 2026-09-14

### Changed
- Updated documentation for clearer, more consistent guidance.
- Clarified optional PHP configuration with focused examples and linkable setting details.

## 4.0.11 - 2026-09-13

### Changed
- Normalize plugin settings.

## 4.0.10 - 2026-01-15

### Added
- Add `silent` option to `reminders/schedule-emails` console command.

## 4.0.9 - 2025-11-29

### Changed
- The “Expired” status now shows even if a recovery email has been sent.

## 4.0.8 - 2025-08-13

### Fixed
- Fix lack of translation support in emails.

## 4.0.7 - 2025-07-18

### Changed
- Update English translations.

### Fixed
- Fix an error when searching carts.

## 4.0.6 - 2025-02-20

### Added
- Add `isSent` to carts for a more deterministic way of knowing it has been sent.
- Add `includeBlacklisted` plugin setting.
- Add the ability to use domains as blacklisted items.

### Fixed
- Fix new abandoned carts not being updated when viewing the dashboard.
- Fix an error when trying to recover an expired cart.
- Fixed an error for Postgres. (thanks @boboldehampsink).
- Update deprecated `log()` function.

## 4.0.5 - 2025-02-03

### Fixed
- Fix some validation constraints for reminder delays.
- Fix an error with `AbandonedCart::info`.

## 4.0.4 - 2025-01-14

### Added
- Add “Previous Order Required” plugin setting.
- Allow reminder delays to be 0 (mainly for testing).

### Changed
- Abandoned carts order-matching now uses Commerce’s `activeCartDuration`.
- Abandoned Carts are now classified between 1-24 hours ago.

### Fixed
- Fix order-matching and timezone issues.

## 4.0.3 - 2024-11-21

### Fixed
- Fix an error when restoring carts.

## 4.0.2 - 2024-11-20

### Fixed
- Fix an error when restoring carts.

## 4.0.1 - 2024-11-15

### Added
- Carts are now sortable.
- Carts can be searched.
- Carts are now lazy-loaded for performance.

### Changed
- Carts are now paginated.
- Carts are now listed newest first by default.

### Fixed
- Fix PHP type issues for plugin settings, not working well with `.env` variables.

## 4.0.0 - 2024-10-25

### Changed
- Now requires Craft 5.0+.
- Now requires Craft Commerce 5.0+.

## 3.0.10 - 2026-01-15

### Added
- Add `silent` option to `reminders/schedule-emails` console command.

## 3.0.9 - 2025-11-29

### Changed
- The “Expired” status now shows even if a recovery email has been sent.

## 3.0.8 - 2025-08-12

### Fixed
- Fix lack of translation support in emails.

## 3.0.7 - 2025-07-18

### Changed
- Update English translations.

### Fixed
- Fix an error when searching carts.

## 3.0.6 - 2025-02-20

### Added
- Add `isSent` to carts for a more deterministic way of knowing it has been sent.
- Add `includeBlacklisted` plugin setting.
- Add the ability to use domains as blacklisted items.

### Fixed
- Fix new abandoned carts not being updated when viewing the dashboard.
- Fix an error when trying to recover an expired cart.
- Fixed an error for Postgres. (thanks @boboldehampsink).

## 3.0.5 - 2025-02-03

### Fixed
- Fix some validation constraints for reminder delays.
- Fix an error with `AbandonedCart::info`.

## 3.0.4 - 2025-01-14

### Added
- Add “Previous Order Required” plugin setting.
- Allow reminder delays to be 0 (mainly for testing).

### Changed
- Abandoned carts order-matching now uses Commerce’s `activeCartDuration`.
- Abandoned Carts are now classified between 1-24 hours ago.

### Fixed
- Fix order-matching and timezone issues.

## 3.0.3 - 2024-11-21

### Fixed
- Fix an error when restoring carts.

## 3.0.2 - 2024-11-20

### Fixed
- Fix an error when restoring carts.

## 3.0.1 - 2024-11-15

### Added
- Carts are now sortable.
- Carts can be searched.
- Carts are now lazy-loaded for performance.

### Changed
- Carts are now paginated.
- Carts are now listed newest first by default.

### Fixed
- Fix PHP type issues for plugin settings, not working well with `.env` variables.

## 3.0.0 - 2024-10-25

> {note} The plugin’s package name has changed to `verbb/abandoned-cart`. Abandoned Cart will need be updated to 3.0 from a terminal, by running `composer require verbb/abandoned-cart && composer remove mediabeastnz/craft-commerce-abandoned-cart`.

### Changed
- Migration to `verbb/abandoned-cart`.
- Now requires Craft 4.0+.
- Now requires Craft Commerce 4.0+.
- Changed `abandoned-cart/base/find-carts` action to `abandoned-cart/carts/find-carts`.
- Changed `abandoned-cart/base/restore-cart` action to `abandoned-cart/carts/restore-cart`.

### Removed
- Removed "Abandoned Carts Total" widget.
- Removed stats from Abandoned Carts Dashboard.

## 2.0.6 - 2024-07-18

### Fixed
- SQL issue when aggregating total from orders recovered

## 2.0.5 - 2024-01-05

### Added
- Added an event to allow for customisation or cancellation of emails

### Fixed
- Installation issues + PostgreSQL support

## 2.0.4 - 2023-08-31

### Fixed
- Merged PR that resolves empty carts sending emails

## 2.0.3 - 2023-02-22

### Fixed
- Ading missing translation on cart error
- Fixed export for missing purchasables

## 2.0.2 - 2023-01-11

### Fixed
- CP Widget error on Commerce 4.2 (thanks @jerome2710)

## 2.0.1 - 2022-07-11

### Fixed
- Find carts button is now only visible when in Test mode
- replaced `new Message()` with `mailer->compose()` to support custom mailers
- blacklist is now utilized better

## 2.0.0 - 2022-07-11

### Added
- Support for Craft & Commerce 4

## 1.6.5 - 2022-07-11

### Fixed
- Cart restore message can now be translated / supports multi-sites

## 1.6.4 - 2021-10-19

### Added
- Added multi-site to email templates (Thanks @billmn for the PR).
- `find-carts` route can be triggered without being logged in (still requires passKey)

## 1.6.3 - 2020-12-02

### Added
- Added user permissions for settings area. Ensure any "non admins" have the appropiate access after updating.

## 1.6.2 - 2020-10-02

### Fixed
- Merged pull request that fixes a dashboard widget error

## 1.6.1 - 2020-08-07

### Fixed
- Merged pull request to resolve spelling mistakes

## 1.6.0 - 2020-08-06

### Added
- Added support for environmental settings.

## 1.5.4 - 2020-08-06

### Fixed
- Fixed an issue relating to blacklisting emails
- Fixed an issues relating to timezones
- Merged a few simple pull requests

## 1.5.3 - 2020-04-08

### Added
- Emails can now be blacklisted. Simply a comma seperated list of emails to be ingored.
- Minor fix for empty dashboard state

## 1.5.2 - 2020-03-10

### Changed
- Tweaks to composer requirements

## 1.5.1 - 2020-03-09

### Added
- Minor tweaks to dashboard stats and layout.

## 1.5.0 - 2020-03-07

### Changed
- New widget using Commerce 3 stats. Allows you to view recovered total based on date range.
- Plugin now required Commerce 3.0+ which also means Craft CMS 3.4+ is required.

## 1.4.1 - 2020-03-07

### Fixed
- Fixed an issue relating to disabling 2nd reminder from `1.4.0`

## 1.4.0 - 2020-02-15

### Added
- The 2nd reminder can now be disabled so that only one reminder is sent.
- Added the simple ability to view all abandoned carts as json. This includes basic order and product details.
- Now tested with Craft 3.4+ and Commerce 3.0+

## 1.3.6 - 2019-04-10

### Fixed
- Minor fix from @billythekid for reocvery url not being set for incomplete orders.

## 1.3.5 - 2019-08-08

### Changed
- The from email and name that get pulled from systems settings are now parsed through Crafts environment function for people that were using environment variables in settings.

## 1.3.4 - 2019-08-05

### Fixed
- Removed cart variable from default example templates. Users using the default templates were experiencing issues with sessions

## 1.3.3 - 2019-08-05

### Changed
- Updated dashboard to show last updated date from the order and not the abandoned cart record
- Added order reference to dashboard table

## 1.3.2 - 2019-07-10

### Fixed
- Fixed an issue where test mode was not set on the dashboard when no orders have yet been abandoned

## 1.3.1 - 2019-07-04

### Fixed
- Fixed an issue on the dashboard where the order wasn't being found and displayed

### Changed
- Dashboard now displays if Test Mode is enabled or not
- If cart recovery fails (expired) and a custom recovery url is set, that will be used

## 1.3.0 - 2019-06-08

### Added
- Jobs can be triggered via a URL now using a secret key. This means people without access to cron jobs can use this plugin
- Added setting for a configurable secret key which is used to verify job requests

## 1.2.0 - 2019-06-08

### Added
- Test Mode 🎉 Test mode allows the queue to be bypassed and emails to instantly be sent allowing for quicker and easier testing
- Default email templates now include `{% set cart = craft.commerce.carts.cart %}` so that commerce helper functions like `|currency` can be used

## 1.1.6 - 2019-06-04

### Added
- Added support for `allowAdminChanges`, settings will be disabled by default

## 1.1.5 - 2019-05-30

### Changed
- New plugin icon 🎉

### Fixed
- Fixed the issue [#14] which involved abandoned carts with no email addresses. I've submitted a pull request to Craft Commerce to change how emails are stored when an order is first created

[#14]: https://github.com/mediabeastnz/craft-commerce-abandoned-cart/issues/14

## 1.1.4 - 2019-05-19

### Fixed
- Resolved a date deprecation warning

## 1.1.3 - 2019-05-10

### Fixed
- Abandoned carts still display if original Order is missing

## 1.1.2.1 - 2019-04-10

### Fixed
- Patch for last version, fixes missing folder

## 1.1.2 - 2019-04-10

### Fixed issue [#4]
- Fixed a bug that was introduced in version 1.1.1

[#4]: https://github.com/mediabeastnz/craft-commerce-abandoned-cart/issues/4

### Added
- Added the ability to change recovery url to soemthing other than shop/cart

## 1.1.1 - 2019-03-23

### Added
- Added pagination to the dashboard to handle sites with large amounts of orders

## 1.1.0 - 2019-03-19

### Added
- You can now manually trigger the job that searches for abandoned carts! Useful if you don't have access to cron jobs
- Added additional documention/instructions to help with setup

## 1.0.1 - 2019-02-20

### Fixed
- Breadcrumb link

## 1.0.0 - 2019-02-16

### Added
- Initial release
