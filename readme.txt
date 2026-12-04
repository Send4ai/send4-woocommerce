=== Send4 for WooCommerce ===
Contributors: send4
Tags: woocommerce, sms, delivery, order notifications, appointment booking
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Text each buyer when their order is ready, and let Send4's AI book the delivery or installation slot over SMS.

== Description ==

Send4 for WooCommerce is delivery and installation booking by SMS for WooCommerce orders. When an order reaches a status you choose, such as Processing or your own "Ready for delivery", this plugin hands the order to your Send4 account, and an AI assistant texts the buyer in about a minute. Following the flow you build in Send4, it tells them the order is ready, answers their questions, and books a delivery or installation slot that suits them.

It is a conversation, not one automatic notification. A store that sells sofas, fridges, heat pumps or kitchens has to agree a time with every buyer, and that usually means somebody phoning round. The AI assistant does the agreeing by text: it offers a time, answers what the buyer writes back, message after message, and offers another time when the first does not suit. It writes each reply from what the buyer just said and from what the order already told it, and where you want your exact words you write them into the flow. Anyone on your team can take over at any point, and a buyer who texts STOP is opted out.

👉 [Send4](https://send4.ai) | [Help centre](https://send4.ai/support/) | [Source code on GitHub](https://github.com/Send4ai/send4-woocommerce)

= 💬 What Send4 does with an order =

* **Order status SMS.** A flow in Send4 texts the buyer when the order reaches the status you chose, and keeps the conversation going. It is two-way SMS, not a one-way order notification.
* **Delivery and installation booking.** The AI assistant offers a slot, and the booking goes on your Send4 calendar.
* **Written for that buyer.** It writes its replies itself, from what the buyer just said and what the order says: the items, the address, the buyer's note. Where you want your exact words, you write them into the flow.
* **It decides what comes next.** It reads each reply and follows the path of your flow that fits: answer a question, offer a time, or hand over to a person.
* **A person can take over.** Anyone on your team can step into a conversation whenever they want to.
* **It stops when the order is off.** A cancelled, refunded, binned or deleted order ends its conversation, so nobody is texted about an order that is not coming.

= 🛒 Order statuses and categories you choose =

A flow starts on the order statuses you pick in Send4, and your store's own statuses are offered by name, including the ones another plugin adds: set the order to "Ready for delivery" when the goods arrive, and the buyer is texted then. A flow can also start only for orders in the product categories you choose, so the sofa gets a delivery slot and the cushion does not. A category includes the ones under it.

= 🧩 A no-code flow builder =

In Send4 you decide what happens to an order in a visual flow builder, with no code. A flow starts from a trigger, here **WooCommerce order**, and each step is a card you connect to the next: Send message, Collect fields, Schedule appointment, Transfer to human, Assign member, Alert. Start from a ready-made flow or an empty one, run it in the Test drawer as a pretend buyer before anyone is texted, and switch it on.

= 🔌 What the plugin does =

* **No code, no webhooks.** Connect with one button, and pick the statuses in Send4.
* **Never slows the checkout.** A status change only writes a row to a queue in your database; the order is sent outside the buyer's request, usually within a minute.
* **Outages covered.** If Send4 cannot be reached, the order waits in the queue and is retried for about a day and a half. Send4 keeps one event per order and status, so a buyer is not texted twice for one.
* **Only what a flow asks for.** Statuses no Send4 flow starts on are never sent, and a cancellation or a refund sends the order's number and status, nothing about the buyer.
* **A missing phone number, flagged.** The plugin warns you when your checkout lets a buyer leave the phone number empty, because such an order cannot be texted.
* **Nothing hidden.** **WooCommerce → Send4** lists the statuses this store sends, the order events that are waiting or failed with the reason for each, and recent activity, and can send the failed ones again.
* **Site Health and WP-CLI.** **Tools → Site Health** reports on the connection and on orders waiting with nothing sending them, and `wp send4wc status` prints the same from a shell.
* **HPOS and the block checkout.** Works with WooCommerce's own order tables and with the Cart and Checkout blocks.

= ⚙️ How it works =

1. An order reaches a status one of your Send4 flows starts on.
2. The plugin queues it and sends it to Send4 outside the checkout, usually within a minute. If Send4 is slow to answer, it is sent again later from the queue.
3. In Send4, the flow you built for that status takes over: the AI assistant texts the buyer, answers whatever they write back, books the delivery or installation slot on your Send4 calendar and hands over to your team when you want it to.

= 🤖 Send4 works with Claude and ChatGPT =

Send4 has an MCP server. People in your Send4 workspace can connect their own AI assistant, such as Claude, ChatGPT, Grok, Mistral Vibe or Perplexity, and ask it in their own words to build the flow for your orders, or how the conversations are going. An admin switches it on in Send4 and decides what it may change, and it is separate from the AI assistant that texts your buyers.

= ✅ What you need =

**WooCommerce, a Send4 account and a number to text from.** Send4 is a paid service; this plugin is the WooCommerce half of it. Send4 texts your buyers through your own Twilio or Vonage account, which you connect in Send4. Make the phone number required at checkout: an order without one cannot be texted.

Contact forms are handled by a separate plugin, **Send4**, which you can install next to this one. Each keeps its own connection to Send4.

= 🐞 Bugs and security =

* Found a bug? [Open an issue on GitHub](https://github.com/Send4ai/send4-woocommerce/issues).
* Found a security problem? Please report it privately, as the [security policy](https://github.com/Send4ai/send4-woocommerce/security/policy) describes.

= 📝 Trademarks =

WooCommerce, Twilio, Vonage, Claude, ChatGPT, Grok, Mistral Vibe and Perplexity are trademarks or product names of their respective owners. Send4 is not affiliated with or endorsed by them.

== External services ==

This plugin sends data to Send4 (https://send4.ai), the service it integrates with. Nothing is transmitted until you start connecting the store to Send4, and no order is sent until a Send4 flow starts on one of its statuses.

* **Connecting.** Pressing **Connect with Send4** sends your site's address, the address of this plugin's screen in wp-admin and the plugin's name, so that Send4 can create an API key bound to this store and send you back here to finish; the one-time code it returns is then exchanged for that key.
* **What is sent for an order:** when an order reaches a status a Send4 flow starts on — the order's number, status, total, currency, date, payment method name, shipping method, the buyer's order note and a link to the order in wp-admin; the billing first and last name, email address, phone number and country; the shipping address and phone; up to 20 items with their name, SKU, quantity and product category and tag slugs, and a one-line summary of all items; and the site's language. Order meta is sent only for keys the site names itself, with the `send4wc_order_meta_keys` filter.
* **What is sent when an order is cancelled or refunded:** the order's id, number and status, and nothing about the buyer, so that Send4 can stop texting about it. An order put in the bin or deleted is sent the same way, as a cancellation.
* **When:** usually within a minute of the order's status changing, from WordPress's own scheduled tasks rather than the checkout, and again on retry if an attempt failed. Statuses Send4 has not asked for are never sent.
* **What the store has.** So that Send4 can offer your statuses and categories by name when you build a flow, the plugin also sends your order statuses (their key and name), your product categories and tags (slug and name), whether your checkout requires a phone number, whether WooCommerce's own order tables are on, and the versions of this plugin, WordPress, PHP and WooCommerce, the site's language and whether the site is part of a multisite network. **No order and no customer is included.** It is sent when you connect, once an hour, shortly after a product category or tag changes, and when you press **Sync now**.
* **Checking the account.** Once an hour, and when you open the plugin's screen, the plugin asks Send4 which order statuses its flows start on. That request sends nothing but the connection's credentials and the User-Agent described below.
* **Where:** to `https://app.send4.ai` by default, over HTTPS.
* **With every request** the plugin identifies itself and its version, and includes your site's address, in the HTTP User-Agent header.
* Send4's terms of service: https://send4.ai/terms — privacy policy: https://send4.ai/privacy

While an order event waits to be sent, this store keeps only the order's id and status, never the buyer's details: the event is built from the order when it is sent.

Because the data you forward includes your buyers' personal information, tell them so. Say at checkout that you will text them about their delivery, and name Send4 as a processor in your privacy policy; the plugin suggests the wording under **Settings → Privacy**.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Go to **WooCommerce → Send4** and press **Connect with Send4**. Approve the connection in Send4; you are brought back and should see "Connected to *your account*".
3. In Send4, create a flow whose trigger is **WooCommerce order**, and pick the order statuses that start it — your statuses are listed by name, because the plugin reports them.
4. Back in **WooCommerce → Send4**, press **Sync now**, or wait up to an hour. The screen lists the statuses this store now sends.
5. Make the phone number required at checkout. An order without one cannot be texted.

== Frequently Asked Questions ==

= Which orders are sent? =

Only orders that reach a status a Send4 flow starts on, with their details. A cancellation or a refund is sent too, with the order's number and status only, so that Send4 can end that order's conversation if it has one. The plugin asks Send4 which statuses those are, and **WooCommerce → Send4** lists them.

= Can a flow start on my own order status, such as "Ready for delivery"? =

Yes. Any status your store has is offered, including ones another plugin adds. Set the order to that status when the goods arrive, and Send4 texts the buyer then.

= Does the buyer wait for Send4 at checkout? =

No. The status change only writes a row to a queue in your database; the order is sent outside the buyer's request, by WordPress's scheduled tasks, usually within a minute.

= What if Send4 is down? =

The order waits in a table in your database and is retried on a backoff — at once, then after a minute, five minutes, fifteen, an hour, and every six hours for about a day and a half. Send4 keeps one event per order and status, so a buyer cannot be texted twice for one.

= An order was not sent. Where do I look? =

**WooCommerce → Send4** lists the order events that are waiting or failed, each with the reason, and can send them again. **Tools → Site Health** says whether the store is connected and whether orders are waiting with nothing sending them, which usually means WP-Cron is not running on the site. Its Info tab has a Send4 for WooCommerce section to copy into a support request; the copy leaves your account name out.

= Which number are my buyers texted from? =

One you connect in Send4. Send4 sends through your own Twilio or Vonage account: add the account's keys under **Settings → Integrations → Provider credentials** in Send4, add the phone number under **Settings → Phones**, and put the reply addresses Send4 shows you into your Twilio or Vonage console so that answers come back. The account, the number and what they cost are yours, and so are the rules your country sets for business texting.

= Do I also need the Send4 plugin? =

Only if you want your contact forms followed up too. **Send4** handles forms; this plugin handles orders. They can run side by side, and each keeps its own connection.

= Does it work with the Checkout block and with HPOS? =

Yes. The plugin reads orders only through WooCommerce's own functions, so it works whether orders are stored in WooCommerce's own tables or as posts, and with the classic and the block checkout.

= Does the AI assistant text once, or keep the conversation going? =

It keeps going. The AI assistant answers what the buyer writes back, message after message, and writes each reply from what the buyer just said. As it goes it decides what comes next from the flow you built: answer a question about the order, offer a time and book it on your Send4 calendar, or hand the conversation to a person. Your flow sets what gets asked and when to book, and where you want your exact words you write them in; the AI assistant writes the rest. A person on your team can take over at any point, and a buyer who texts STOP is opted out.

= Is technical knowledge required? =

No code, and nothing to set up on your server. In WordPress you connect with one button. In Send4 you build the flow from a ready-made one or card by card, and pick the order statuses that start it. The one part that takes some care is connecting Twilio or Vonage: you copy keys from their dashboard into Send4, and paste the addresses Send4 shows you back into theirs. [How to connect Twilio or Vonage](https://send4.ai/support/own-twilio-or-vonage/).

= Can I use Send4 with ChatGPT or Claude? =

Yes. Send4 has an MCP server, so people in your workspace can connect their own AI assistant, such as Claude, ChatGPT, Grok, Mistral Vibe or Perplexity, and ask about your flows and conversations in their own words. An admin switches it on in Send4 under **Settings → Integrations → AI assistants** and decides what a connected assistant may read and change. By default it can only read. Allowed to build flows, it can be asked for one: "Build a flow for my store: when an order is Processing, text the buyer and book a delivery slot" gives you a draft, and switching it on still waits for your yes. This is part of Send4, not of this plugin, and it is separate from the AI assistant that texts your buyers. [How to allow AI assistants](https://send4.ai/support/allow-ai-assistants/).

= How can I reach the support team? =

Email [support@send4.ai](mailto:support@send4.ai), or look in the [help centre](https://send4.ai/support/). For a problem with the plugin itself you can also [open an issue on GitHub](https://github.com/Send4ai/send4-woocommerce/issues). A security problem is the exception: please report it privately, as the [security policy](https://github.com/Send4ai/send4-woocommerce/security/policy) describes, and not in an issue. It helps to include your site info: on **Tools → Site Health → Info**, select **Copy site info to clipboard**. Its Send4 for WooCommerce section has the plugin version, the connection and the queue, and the copy leaves your account name out.

== Screenshots ==

1. Delivery booking by SMS: an AI assistant texts the buyer when the order is ready, answers what they write back and books a delivery slot. The conversation is an illustration.
2. What happens to an order: the store marks it Processing, the plugin sends it outside the checkout, your Send4 flow takes it and the buyer gets the first text. The order and the replies are an illustration.
3. WooCommerce → Send4: the store is connected, and the order statuses that start a Send4 flow or end its conversation.
4. What has been sent: order events waiting or failed, the last answer from Send4, and recent activity.
5. Your own AI assistant, connected to Send4 over MCP: ask it for the flow behind your orders, and it saves one as a draft for you to switch on. The window is an illustration.

== Changelog ==

= 0.1.1 =
* The plugin's address in its header is now its own page, the source code on GitHub, rather than Send4's home page, which stays the author's address.

= 0.1.0 =
* First release: order events for the statuses Send4 asks for, cancellations and refunds that end a conversation, a retry queue, the store's statuses and categories for Send4's flow builder, the WooCommerce → Send4 screen, and two Site Health tests.
