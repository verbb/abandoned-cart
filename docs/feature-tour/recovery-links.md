# Recovery Links

Every recovery email carries two links for the customer: a recovery link, behind the email's button, that brings their cart back, and an unsubscribe link that stops cart reminders. Knowing what each one does helps you set up the return page, explain the result to customers, and read the clicks in a cart's history.

## Restoring a Cart

When a customer follows a recovery link, Abandoned Cart puts their cart back into their browser session, so they can carry on where they left off. The restored cart replaces any other cart the browser had at the time. That other cart isn't deleted, and stays in Commerce, but the visitor is no longer shopping with it. If the email has a discount code and the cart doesn't have a working coupon code, the email's code is applied to the cart at the same time. A Commerce cart holds one coupon code, and a code the customer entered themselves stays on the cart. A code Commerce no longer accepts, such as one from a sale that has ended or a discount you've turned off, is replaced by the email's code. Commerce removes a code like that when the customer next updates their cart, so they'd have no discount. The customer then lands on the **Return Page**, usually your cart or checkout page, with a notice that reads "Welcome back. Your cart is just as you left it." [Restored Cart Notice](../template-guides/restored-cart-notice.md) explains how to display the notice in your cart template.

Opening the link can change the cart. The link saves the cart when something on it needs updating, such as when it applies a discount code or when the customer opens it on another network than last time. Commerce checks a cart each time it's saved. It removes items that can no longer be bought, lowers quantities to what's in stock and updates prices. When it changes an item, the notice reads "Welcome back. Some items or prices in your cart have changed since you left." instead. Only items, quantities and item prices count, so the notice stays the same when just a discount, shipping or tax has changed. A Commerce discount ignores promotional prices unless you turn that off, so an email's code can put a sale item back to its full price, and that does count. If the link has no reason to save the cart, its items and prices stay as they were until the customer next updates it, as with any Commerce cart.

The click is recorded against the email the customer followed, and you'll see it in the cart's history. Following a link doesn't stop the sequence, so the cart's later emails still go out unless the customer completes an order or unsubscribes. It doesn't count as a change to the cart either, even when it applies a discount code or the customer follows it on another device or network, so the later emails keep their times. If the customer does order, the recovery is credited to the last email whose link restored their cart, as [How Recoveries Are Credited](recovery-results.md#how-recoveries-are-credited) explains.

The Return Page comes from **Abandoned Carts → Settings → General Settings**, unless the cart's sequence overrides it. A relative path such as `shop/cart` is resolved against the site the cart belongs to. The recovery and unsubscribe links in the cart's emails open on that site too. When a customer switches to another site of the same store while their cart is in recovery, such as the French version of your shop, the links in the cart's later emails follow it there.

Query parameters added to a recovery link, such as campaign tracking from the [`defineUrls` event](../developers/events.md#the-defineurls-event) or your email service, are passed on to the Return Page. When the Return Page's own address has a parameter of the same name, its value is kept.

### Carts That Belong to an Account

Emails are sometimes forwarded, and recovery links shouldn't reveal one customer's cart to someone else. When a cart belongs to a customer who can sign in to their account, the link only restores it for that customer. That includes an account that hasn't been activated yet, such as one created when the customer registered at checkout, so that customer needs to activate their account and sign in before the link restores their cart. A visitor who isn't signed in, including the customer, is sent to your site's login page first, and back to the link once signed in if your sign-in form allows it, as explained below. The login page is the one set by Craft's `loginPath` setting, or `login` when it's turned off, so your site needs a front-end login page at that path. Without one, account holders following a link see Craft's control panel sign-in page or a page not found error. Someone already signed in to a different account, such as a customer with separate personal and work accounts, sees a page saying the cart belongs to another account instead. They can sign out and follow the link again to sign in as the cart's owner. Carts from guest checkouts restore for whoever follows the link.

Craft takes the customer back to the link after they sign in, unless your sign-in form sends them somewhere else with `redirectInput()`. If it does, they miss the notice and the email's discount code, and the click isn't recorded. The sign-in page in Commerce's example templates works this way. If your site uses it, change `redirectUrl` in `shop/customer/sign-in.twig`, where `shop` is the folder you generated the templates into:

```twig
{% include 'shop/customer/_includes/sign-in' with {
    redirectUrl: craft.app.user.getReturnUrl(siteUrl('shop/customer'))
} %}
```

Customers then go back to the page that asked them to sign in, such as a recovery link, or to `shop/customer` if none did. In a form of your own, pass the same `getReturnUrl()` call to `redirectInput()`, with the page you normally send customers to.

### When a Link Can't Restore the Cart

A recovery link works until the cart's recovery period ends, seven days after it was abandoned by default. In a few situations, the link shows a short page instead of restoring the cart:

| Page | When It Appears |
| --- | --- |
| This link has expired | The cart's recovery period has ended. |
| This order is already complete | The customer has already completed this cart. |
| This cart is empty | The items have been removed from the cart since the email was sent, or none of them can still be bought. Commerce removes items that are disabled, no longer available for purchase or out of stock when the link applies a discount code or brings the cart up to date, and the link isn't counted as a click. |
| This cart belongs to another account | The cart belongs to a customer account, and the visitor is signed in to a different one. |
| This link isn't valid | The link is incomplete or altered, the cart no longer exists or its Commerce store has no site to open it on, or the site's security key has changed since the email was sent. |

![The This link has expired page, a centred card explaining that cart links only last a little while, with a Continue shopping button, shown inside a site layout with the store name in the header](../../screenshots/link-expired.png)

Links are signed with Craft's security key, the `CRAFT_SECURITY_KEY` value in your environment, so they can't be guessed or altered. If that key changes, such as when the site moves to a new server with a new key, every recovery and unsubscribe link in emails already sent shows **This link isn't valid**. Keep the same key in production when you move or rebuild the server.

These pages return an HTTP error status, 404 for an invalid link, 410 for an expired one and 403 for a cart that belongs to another account, which you may see in reports from link checkers or analytics. Each page has a button to continue shopping. Abandoned Cart shows these pages on their own by default. To show them inside your site's layout instead, choose a **Page Template** under **Customer Pages** in **Abandoned Carts → Settings → General Settings**. [Styling Customer Pages](../template-guides/styling-customer-pages.md) explains how.

## Unsubscribing

Every email includes an unsubscribe link. The bundled design puts it in the footer, and your own templates should include it too. Following it shows a page asking the customer to confirm that they want to stop cart reminders. Only confirming unsubscribes them, so spam filters and link scanners that open every link in an email can't unsubscribe anyone by accident.

![The Stop cart reminders? page, naming the customer's email address and the store, with an Unsubscribe button and a Keep getting reminders link](../../screenshots/unsubscribe.png)

Abandoned Cart also adds `List-Unsubscribe` and `List-Unsubscribe-Post` headers to each email. Mail apps such as Gmail and Yahoo use them to show an unsubscribe option next to the sender, which unsubscribes the customer in one click without opening a page. Large mailbox providers expect these headers from senders of marketing email.

Unsubscribing stops every cart reminder to that email address, across all sequences, and ends any recovery that's under way. It doesn't affect Commerce's order confirmations or other emails your store sends. The customer's status changes to **Unsubscribed** on their [customer record](customers.md#email-statuses). If the customer is on [Do Not Email](customers.md#do-not-email), that stays in force and the unsubscribe is kept underneath it.

Staff can't undo an unsubscribe. Removing a customer from Do Not Email leaves them unsubscribed, whether they unsubscribed before being added or while they were on it. The customer can undo it themselves, in two ways. When a consent field is in use, completing an order with the field switched on for that order returns their status to **Can be emailed**. A value already saved on their user account doesn't count, because the unsubscribe is the more recent choice, and neither does completing a cart that was in recovery for them before they unsubscribed. [Consent](customers.md#consent) explains how the field is read, and how it works for a customer on Do Not Email. Customers with an account can also turn cart reminders off and on again from an account page on your site, if you add the form described in [Reminder Preferences](../template-guides/reminder-preferences.md).

On a store with neither a consent field nor the preferences form, an unsubscribed customer has no way to opt back in. If customers ask to get cart reminders again, add one of the two.

## Excluding the Links from Caching

Recovery and unsubscribe links are served from these paths on each site:

- `abandoned-cart/recover/<token>`, which restores the cart
- `abandoned-cart/unsubscribe/<token>`, which shows the unsubscribe page and records the unsubscribe

Each one changes the visitor's session or the customer's record, so it must reach Craft on every visit. If your site uses full-page or static caching, or a CDN that caches HTML, exclude these paths from it.
