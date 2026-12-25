# Carts

A cart, in Abandoned Cart, is an incomplete Commerce order that a customer left behind and that Abandoned Cart picked up to email. It keeps a record of every cart it has dealt with, whether the cart is still in a sequence, was recovered, ended without an order or was skipped. Each record holds the customer, the cart's value in its own currency, the sequence it entered and that sequence's audience, the status of each email, the customer's clicks, the order that recovered it, and a full history of what happened. Use these records to see what happened to a particular customer's cart and to step in when you need to. They're under **Abandoned Carts → Carts**.

## Where Carts Come From

A Commerce cart becomes one of these records once it has at least one item and an email address, and has gone the **Abandoned After** time without changes, an hour by default. The next background run picks it up, checks that the customer can be emailed, and gives it the first sequence whose audience it matches. A cart that fails a check, or matches no sequence that's on, is recorded as skipped instead. [How Abandoned Cart Works](../get-started/how-abandoned-cart-works.md) follows one cart through these steps, and [Which Carts Are Picked Up](sending-scheduling.md#which-carts-are-picked-up) has the details.

A cart's abandoned date is when the customer last changed it, which is where the **Abandoned After** wait began.

## Statuses

Every cart has one of four statuses:

- **In recovery** carts are in a sequence whose recovery period hasn't ended. A cart stays in recovery after its last email has gone out, until the recovery period ends.
- **Recovered** carts were followed by a completed order from the same customer, within the attribution window after an email. [How Recoveries Are Credited](recovery-results.md#how-recoveries-are-credited) explains which orders count.
- **Not recovered** carts left recovery without a recovered order, for one of the reasons in [Why Recovery Ends](#why-recovery-ends).
- **Skipped** carts were never emailed, for one of the reasons in [Skipped Carts](#skipped-carts).

## Finding a Cart

![The Carts screen with a sidebar of statuses and sequences, each with its number of carts, a Search by email box, and a table of carts showing the customer, cart value, sequence, email progress, status, a detail such as Email 2 in 15 hours or All emails sent, and when each cart was abandoned](../../screenshots/carts.png)

The Carts screen lists carts newest first. Each row shows the customer, the cart's value, the sequence it entered, its progress through that sequence's emails, its status and when it was abandoned. The **Detail** column adds what you'd most likely want to know next, such as when the next email is due or that it's held, **All emails sent**, which email failed to send, or why the cart wasn't recovered or was skipped. You can sort by customer, cart value or abandoned date.

Use the sidebar to show carts with one status, or only the carts that entered one of your sequences. Each shows how many carts it holds.

The **See why** link on the [Overview](recovery-results.md#where-carts-drop-out) opens this screen for the Overview's period. A note above the list says which period it shows, and the list and sidebar then hold only the carts the Overview counts: those abandoned in that period, apart from carts from blocked domains. Choose **Show all carts** in the note to see every cart again.

When a customer gets in touch, search by their email address to find their carts. The search only matches email addresses, so when a customer gives you their name, look them up in [Customers](customers.md#finding-a-customer) instead, where each customer's page lists their most recent carts.

## Why a Cart Might Not Be Listed

When a customer asks why they didn't get a reminder and you can't find their cart, one of these is usually the reason:

- The cart has no email address, or no items. Abandoned Cart only picks up carts it could email.
- It hasn't gone the **Abandoned After** time without changes yet, an hour by default, or the next background run hasn't happened since.
- Every sequence was switched off when it was left. Nothing is picked up, or recorded as skipped, while all sequences are off.
- It was left before recovery was switched on. Sequences only take carts that become abandoned after they're switched on.
- The background run isn't happening. An admin can check under **Abandoned Carts → Settings → System Status**.
- The customer completed the order, so it was never an abandoned cart.
- It's older than **Keep History For**, 365 days by default, and its record has been removed.
- The customer was deleted, which removes their carts' history, as [Deleting a Customer](customers.md#deleting-a-customer) explains.

If the cart is listed under **Skipped**, its page gives the reason it wasn't emailed.

## Following a Cart Through Recovery

Select a cart to open its page. The heading shows where the cart is up to: when the next email goes out, how much was recovered and from which order, or why recovery ended. For a cart that has sent all its emails, it says how long an order still counts as recovered. While sending is paused or the cart's sequence is switched off, the heading says the next email is held instead, and the Carts screen's **Detail** column says the same. A cart whose remaining emails were deleted, including when its whole sequence was, shows **No more emails to send** in both places. An email due when the recovery period ends, or later, is never sent, and neither is one still waiting once that period is over. The heading, the **Detail** column and **Journey** then say **Email 3 won't be sent**, even while sending is paused or the sequence is off. Staff can still choose **Send Now** until the period ends. When nothing more is scheduled but an email failed to send, the heading and the Carts screen's **Detail** column say which email failed instead, such as **Email 3 failed to send**, so staff can choose **Retry** before the recovery period ends.

![The page for a cart in recovery, headed Email 1 sends on the next run with a Send Now button, a Journey showing when the cart was abandoned and the due dates of its three scheduled emails, the Cart Contents with each item's quantity and price, a Full History section, a Stop Emails button, and a sidebar with the Can be emailed switch and the cart's status, customer, sequence, audience, value and dates](../../screenshots/cart-in-recovery.png)

The sidebar holds the cart's details: its status, the customer with a link to their [customer record](customers.md#seeing-how-a-customer-shops), whether they have an account and how many orders they'd completed before the cart was abandoned, the sequence and its audience, the cart's value, when it was abandoned and last changed, and the order's number, which links to the order in Commerce for staff who can manage orders there, as [Permissions](permissions.md) explains. It also has the customer's **Can be emailed** switch, described in [Sending, Stopping and Retrying Emails](#sending-stopping-and-retrying-emails).

### Each Email's Status

**Journey** shows each step: when the cart was abandoned, each email with its status, any clicks, and the order. Each email shows one of these:

| Status | What It Means |
| --- | --- |
| Scheduled | The email is waiting, and the date it's due is shown. It goes out on the first background run after that time. |
| Sending | The email is being sent right now. |
| Sent | The email went out, at the time shown. |
| Clicked email N | The email went out, and the customer followed its link and had their cart restored. The time shown is when the email was sent. **Full History** shows when the customer followed the link, except for [clicks imported in an upgrade](../get-started/upgrading-from-v4.md#history). |
| Failed | The email couldn't be sent after three tries, or sending was interrupted, and the reason is shown. Staff can choose **Retry**. |
| Not sent | The email was cancelled before it went out, and the reason is shown. |

An email is **Not sent** for one of these reasons:

| Reason | What Happened |
| --- | --- |
| the cart had already left recovery | The recovery had already ended when this email came to be sent. |
| the recovery period ended | The **Recovery Ends After** time had passed when this email came to be sent. |
| the cart was deleted | The Commerce order was deleted. |
| the cart is empty | The customer removed every item. |
| the customer can't be emailed | The customer unsubscribed or was added to Do Not Email. |
| the email was deleted from its sequence | Someone deleted this email from the sequence after the cart entered it. |
| a plugin or module cancelled it | Custom code on your site stopped this email. |
| the order was completed | The cart was recovered, so the emails still to come were cancelled. |

When a recovery ends for one of the reasons in [Why Recovery Ends](#why-recovery-ends), its remaining emails show that reason in lower case, such as "stopped by staff" or "started a newer cart".

### Reading the Full History

**Full History** lists everything Abandoned Cart did with the cart, newest first. Most lines explain themselves, such as "Entered All Other Carts", "Email 1 sent" with its subject, or "Cart restored from email 2's link". A few need a word of explanation:

- "Cart changed, so the next email moved later" means the customer changed the cart while it was in recovery, so the remaining emails waited. The cart's **Abandoned** date moves to when it changed, and its value to the cart's new total, which the Carts screen and the Overview then use.
- "Next email sent manually" and "Email 2 retried by staff" record someone choosing **Send Now** or **Retry**.
- "Order … completed with no email sent" appears on an [imported cart](../get-started/upgrading-from-v4.md#history) that was recorded as recovered before any reminder went out. It counts as recovered, but no email is credited.
- "Moved to the customer's newer cart, order …" means the customer left a newer cart, which took over this recovery. You'll see it on the newer cart's page, which also shows the emails sent while the recovery was on the older cart.

### What's in the Cart

**Cart Contents** shows the cart as it is now, labelled **As it is now**, or as it was ordered once it's complete. It isn't a copy from when the cart was abandoned, so if the customer has since changed it, the items can differ from what the emails showed. If Commerce has since deleted the cart, the card says so and shows what the cart was worth when it was abandoned.

Each item shows its product image, the same one Commerce shows in its product index, or its first letter when there's no image.

## Recovered Carts

When a cart is recovered, its page shows the order and its amount in the order's own currency, which email the order was credited to, whether the customer clicked before ordering or bought without clicking, whether it was their first order, and the discount code they used, if any. [How Recoveries Are Credited](recovery-results.md#how-recoveries-are-credited) explains how credit is decided.

![The page for a recovered cart, headed Recovered $337.00 with the order number, labels reading Credited to "Still thinking it over?", Clicked before ordering, First order and No discount used, and a Journey showing Email 1 sent, Clicked email 2, Email 3 not sent because the order was completed, and Ordered](../../screenshots/cart-recovered.png)

When the customer completed a different cart, such as one on another device, the page says so, and **View Order** opens the order that was completed. The cart on this page stays incomplete in Commerce, and the recovery links in its emails still restore it until its recovery period ends. A link followed after the order appears in **Full History** but not in **Journey**, and it doesn't change which email the order was credited to or whether the customer clicked before ordering.

## When a Newer Cart Takes Over

When a customer leaves a newer cart while this one is in recovery, the newer cart takes over the recovery, as [Sequences](sequences.md#when-a-customer-leaves-a-newer-cart) explains. The emails, including any already sent, move with it. This cart's page then shows **Not recovered: started a newer cart**, explains that its emails carry on with the newer cart, and has a **View Newer Cart** button. Its Journey shows "Emails moved to a newer cart".

While the cart in recovery still has items and hasn't been deleted, a cart the customer left at or before their latest change to it isn't newer, such as a phone's cart that a recovery link replaced before they added to the restored cart. When it's abandoned, it ends with the same reason without entering recovery or receiving any emails, and its page links to the cart in recovery in the same way.

## Sending, Stopping and Retrying Emails

Staff with the **Manage sequences and send emails** permission can act on a cart that's in recovery:

- **Send Now** sends the next scheduled email straight away. The emails after it move earlier by the same amount, so they keep their gaps instead of arriving in a burst. It sends the email the page names, so if that email is already on its way, perhaps from a second click, a colleague or the scheduled run, nothing more is sent and the page says so. It works while the cart's sequence is off, but not while all sending is paused.
- **Stop Emails** ends the cart's recovery and cancels its remaining emails, with the reason **Stopped by staff**. If the customer later changes the same cart and leaves it again, that counts as a new abandonment, and the cart can enter a sequence again.
- **Retry** appears beside an email that failed to send, in the cart's **Journey**. It sends that email again straight away, with a fresh set of automatic retries if it fails again. It isn't available once the cart has left recovery, or while all sending is paused.

To stop every email to a customer, rather than for one cart, switch off **Can be emailed** in the cart's sidebar. That adds the customer to [Do Not Email](customers.md#do-not-email), and needs the **Manage Do Not Email** permission. Switching it back on removes them. It can't be switched on for a customer who unsubscribed, and removing Do Not Email from a customer who had unsubscribed leaves them unsubscribed.

## Why Recovery Ends

When a cart leaves recovery without being recovered, its page and the **Not recovered** view show one of these reasons:

| Reason | What Happened |
| --- | --- |
| Emails finished | Every email in the sequence was sent, and the recovery period ended without an order. |
| Recovery period ended | The recovery period ended before every email could be sent, including when an email failed to send. The Overview counts a cart whose email failed under **Email failed to send**. |
| Started a newer cart | The customer abandoned another cart, which took over this cart's recovery and its remaining emails. A cart the customer left at or before their latest change to the cart in recovery, while that cart still has items and hasn't been deleted, also ends with this reason, without any emails. |
| Email address changed | The cart's email address changed while it was in recovery, such as when the customer corrected it at checkout or signed in to an account with another address. Its remaining emails aren't sent to either address. Once the cart has been left for the **Abandoned After** time since the change, it's picked up again for the new address as a new abandonment, so Do Not Email, unsubscribes, Blocked Domains, consent and the Contact Limit apply to that address. If it enters a sequence, it starts again from email 1. If the cart later changes back to an address whose recovery ended this way, the emails that recovery sent count towards that address's Contact Limit. A signed-in customer who changes their account's email address doesn't change the cart, so the recovery ends when its next email falls due, and the cart is only picked up again once they change it. |
| Unsubscribed | The customer unsubscribed from cart reminders. |
| Added to Do Not Email | Staff added the customer to Do Not Email. |
| Ordered before any email | The customer completed an order, from this cart or another, before the first email was sent. |
| Ordered after the attribution window | The customer completed an order, from this cart or another, but too long after the last email to count. |
| Order credited to another cart | The customer completed an order within this cart's attribution window, but another of their carts was credited with it, usually the one they bought. An order only counts once. |
| Cart emptied | All the items were removed from the cart, which is noticed when its next email falls due. |
| Cart deleted | The Commerce order was deleted. |
| Stopped by staff | Someone chose **Stop Emails**. |
| Blocked domain | The customer's email domain was added to [Blocked Domains](../get-started/configuration.md#blockeddomains) while the cart was in recovery, which is noticed when its next email falls due. |

## Skipped Carts

A skipped cart was abandoned but never entered a sequence. Its page explains the reason in full:

| Reason | What It Means |
| --- | --- |
| Didn't opt in | A consent field is in use, and it wasn't switched on for this customer. |
| On Do Not Email | The customer is on Do Not Email. |
| Unsubscribed | The customer has unsubscribed from cart reminders. |
| Blocked domain | The email address is at one of the Blocked Domains. |
| Not a returning customer | **Only Returning Customers** is switched on, and the customer hasn't ordered before. |
| Contacted recently | The customer's last recovery had ended, and they were sent an email about another cart, or about this cart before its email address changed, within the Contact Limit. |
| No sequence was on | No switched-on sequence matched the cart, usually because the default sequence is off. |
| Excluded by a plugin | A plugin or module excluded the cart, sometimes with its own explanation. |

Skipped carts count towards the [recovery funnel](recovery-results.md#where-carts-drop-out) too, so you can see how many carts your rules hold back. If a large share are skipped for one reason, review the matching setting under **Abandoned Carts → Settings → General Settings**.
