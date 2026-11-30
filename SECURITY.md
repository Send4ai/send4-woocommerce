# Security policy

## Supported versions

Security fixes go into the latest release only. A fix always ships as a new patch version, so the
way to get it is to update.

## Reporting a vulnerability

Please do not open a public issue for a security problem.

Report it privately through GitHub:
**[Report a vulnerability](https://github.com/Send4ai/send4-woocommerce/security/advisories/new)**
(the repository's **Security** tab → **Report a vulnerability**). Only the maintainers can read
the report.

It helps to include:

- the plugin version, and the WordPress, WooCommerce and PHP versions;
- what an attacker can do, and what they need to do it: a logged-out visitor, a customer, a shop
  manager, an administrator;
- the steps to reproduce it, or a proof of concept.

Never put real order or buyer data (names, phone numbers, email addresses, addresses) or live API
credentials in a report. If a Send4 credential has been exposed, revoke it in Send4 first, under
**Settings → API keys**.

We will confirm that we have the report, tell you what we find, and credit you in the advisory if
you would like that. Please give us the chance to release a fix before you publish the details.

## Scope

This policy covers the code in this repository, which is what the plugin's zip contains. Reports
we particularly want to hear about are those that let someone:

- make the plugin send an order, or a buyer's details, somewhere other than Send4;
- read the stored Send4 credentials;
- send Send4 an order event for an order that did not reach that status, or read or alter the
  events waiting in the queue;
- act on the plugin's wp-admin screen without the capability or the nonce it checks;
- inject markup or script through an order field, a product or status name, or anything Send4
  returns.

A problem in the Send4 service itself, rather than in this plugin, can be reported the same way;
say so in the report.
