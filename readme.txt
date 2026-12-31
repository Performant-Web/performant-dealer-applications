=== Performant Dealer Applications ===
Contributors: performantweb
Tags: wholesale, b2b, dealer, application form, user approval
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A become-a-dealer form for WooCommerce. You approve or decline each application, and approval gives the customer a trade role.

== Description ==

Visitors apply for a trade account with a short form on any page. You review each application in one list, then approve it or decline it. An approved customer gets the trade role you chose in Settings, and an email tells them the answer. Spam checks run on your own site, and nothing is sent to an outside service.

You can add up to five extra questions to the form, edit the emails the site sends, and download the applications list as a CSV file from the list's "Export CSV" button. The download covers the status you are viewing, and nothing is sent off the site.

== Privacy ==

Applications are stored in your site's own database: the applicant's name, company, email address, phone number and message, and their answers to any extra questions you add, with the date and your decision. Nothing is sent to an outside service. Declined applications are deleted after the retention days (or kept until you delete them, if you set 0 days); approved and pending ones stay until you or the eraser delete them.

The plugin adds to WordPress's own privacy tools: Tools → Export Personal Data includes an email's applications, Tools → Erase Personal Data deletes them and says how many (the WordPress user is left to WordPress's own eraser), and the Privacy Policy guide suggests text naming what is stored, why, the retention days and that nothing leaves your site.

== Frequently Asked Questions ==

= What do I send to support? =

Open WooCommerce → Dealer Applications → Settings and paste the "Copy diagnostics" text into your support request. It lists versions, settings and recent log lines, and no names, emails, phone numbers or messages. The same facts are in Tools → Site Health → Info.

== Changelog ==

= 0.1.0 =
* The form: put `[perfda_form]` on a page, or insert the "Dealer application" block (one per page). Five fields (name, company, email, phone, message); typed values and errors show again after a failed submit; the style loads only on that page.
* Submitting the form stores one pending application and shows one answer; a repeat, or an email that already has a trade account, gets the same thanks and stores nothing. Developers can react to a new application with the action `perfda_application_created` (the application id).
* Approval: each pending row has a trade-role menu with Approve and Decline; the list's bulk actions add Decline (no bulk approve). Approving creates a customer with the trade role and sends WordPress's set-password email, or adds the role to an existing user and keeps their other roles. Developers can react with the actions `perfda_after_approval` (user id, application id) and `perfda_after_decline` (application id, and the owner's note or an empty string), and refuse an approval with the filter `perfda_application_is_approvable` (return false or a `WP_Error`).
* Activation creates the applications table and the default settings; uninstall removes them, unless "keep data" is set (on each site of a network).
* Roles: the one rule for which roles a dealer may be given. Administrator-level roles are always refused. Developers can change which roles are offered with the filter `perfda_trade_role_choices`; a filter cannot offer a refused role.
* Emails: the owner address gets each new application (name, company, email, phone, message and a link to the list); the applicant gets a plain-text email on approval or decline. Decline has an optional "Message to the applicant" box; the note goes in that email and is not stored. Emails go through your site's own mail (`wp_mail`), so your mail setup and the `wp_mail` filter apply; nothing is sent through an outside service. Whether the email went out is recorded on the application.
* Settings: the owner address (defaults to the administrator email), the trade roles (none ticked by default), the retention days (0, or 7 to 3650; default 90) and "keep data". Developers can change the capability that guards the admin screens with the filter `perfda_capability` (default `manage_woocommerce`).
* Emails: when an email cannot be sent the application shows "Email not sent" with a "Send again" action; the decision stands. Sent and failed emails are logged by application id only (no names or addresses), 200 lines for 30 days.
* Retention: once a day, declined applications decided more than the retention days ago are deleted, 100 at a time for at most 20 seconds, carrying on a minute later when there are more; the count is logged. Pending and approved applications are never deleted by retention; 0 days keeps declined ones until you delete them.
* Spam protection: a hidden honeypot field, a signed time token (no nonce, so the form works on a cached page until the page is a day old) and rate limits of 5 submissions an hour per address and 3 a day per email. Nothing leaves your site. Developers can change the limits with the filter `perfda_form_limits` (keys `per_address`, `address_window`, `per_email`, `email_window`). The address used is `REMOTE_ADDR` only; behind a proxy that does not restore the visitor address, raise `per_address` with that filter.
* Privacy: WordPress's personal-data exporter includes an email's dealer applications (every field, the answers to your extra questions under the label they were saved with, status and dates), the eraser deletes them, 50 a call, and reports how many (the user account is untouched), and the Privacy Policy guide suggests text that names the fields (and the extra answers, once you have added extra questions), the retention days and that nothing is sent to another service.
* Extra form fields: on the Settings tab, "Extra form fields": up to 5 questions of your own, each one line or several lines, optionally required; they show after the message field; answers up to 1,000 characters; shown on the Applications list and in the email to you.
* Emails: on the Settings tab, "Emails": edit the subject and body of the email to you, the approval email and the decline email, with the placeholders `{name}`, `{company}` and `{site}`, and "Reset to default".
* CSV export: "Export CSV" on the Applications list downloads the applications in the current status view (all if none), with cells that start like a formula written safely for spreadsheets; nothing is sent off the site.
* Diagnostics: a "Copy diagnostics" box on the Settings tab and a section in Site Health → Info; two Site Health tests: one flags that no trade role is chosen, the other that the list holds 10,000 applications and the form is closed. Nothing is sent anywhere.
