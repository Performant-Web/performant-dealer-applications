# SPEC: Performant Dealer Applications

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-dealer-applications` (free on WordPress.org: yes, checked 2026-12-25; recheck before submission) |
| Status | draft |
| Category | store-operations |
| Last updated | 2026-12-30 |
| Minimum versions | WordPress 6.8, PHP 8.0, WooCommerce 11.2 or later (the plugin header's floor; `research/PRODUCTION_PROFILE.md` gives the WordPress and PHP floors; the WooCommerce floor is settled in §15 1) |
| Research | factory `research/performant-dealer-applications.md` (figures of 2026-12-25) |
| Prefix | `perfda_` (options, hooks, meta, table, shortcode, block namespace); namespace `Performant\DealerApplications`. Searched `specs/` on 2026-12-25: unused by any other spec |

## 1. One-liner

A become-a-dealer form for WooCommerce. You approve or decline each application, and approval gives the customer a trade role.

(126 characters.)

## 2. The problem and who has it

A store that sells to dealers, contractors or distributors wants to vet them before they see trade terms. The free approval tools are either general WordPress sign-up approval or part of large wholesale suites, and the useful parts of those suites (spam checks, approval from an email) are held back for paid plans.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Store owner or manager | See who applied, approve or decline in one list | New applications arrive by email; one click approves; the customer gets the trade role |
| Applicant | Ask to become a dealer and hear back | A short form; an email with the answer; a way to set a password |
| Site developer | Gate trade prices, pay on account or quantity rules by role | A role and two documented filters; no spam in the list; works on a cached page |

## 3. Evidence: the pains we fix

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | "Emails not working" | [New User Approve 1-star reviews](https://wordpress.org/support/plugin/new-user-approve/reviews/?filter=1) | Emails go through the site's own mail; a failed send is shown on the application (F4) |
| P2 | "Not enough information to verify new applications" | [New User Approve reviews](https://wordpress.org/support/plugin/new-user-approve/reviews/) | The form asks for name, company, email, phone and a message; all are shown in the list (F1, F3) |
| P3 | "Buggy with No Support"; "No longer supported" | same reviews | Small scope; the Copy diagnostics block (CORE C8) for support |
| P4 | Scripts on every page of the site | [WooCommerce Wholesale Prices 1-star reviews](https://wordpress.org/support/plugin/woocommerce-wholesale-prices/reviews/?filter=1) | Nothing loads off the page that holds the form (§10) |
| P5 | Spam and bots on a public form (a magnet for fake sign-ups); a captcha or spam check held back for a paid plan | [Whols plugin page](https://wordpress.org/plugins/whols/) lists reCAPTCHA as Premium | Honeypot, time check and rate limit in the free plugin, no outside service, working on cached pages (F2) |

## 4. Competitors and our angle

Figures from the factory research of 2026-12-25 (WordPress.org API). Feature rows were checked on 2026-12-29 against each plugin's WordPress.org page and readme (sources in §16). Only free features count: what a page marks as Pro, Premium or paid is not a row.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [New User Approve](https://wordpress.org/plugins/new-user-approve/) | 20,000+ | 2026-12-10 | 86% (131) | Approves any WordPress sign-up | Not store-aware; 14 one-star reviews cite email and support |
| [B2BKing](https://wordpress.org/plugins/b2bking-wholesale-for-woocommerce/) | 10,000+ | 2026-12-24 | 98% (113) | Approvals and a B2B suite in the free version | A whole suite: pricing, tax exemption, groups; custom registration fields are in its premium version |
| [Whols](https://wordpress.org/plugins/whols/) | 3,000+ | 2026-12-20 | 100% (14) | Customers can request to become wholesalers | File upload, reCAPTCHA, approval from an email and auto-approve are in its premium version |
| [WholesaleX](https://wordpress.org/plugins/wholesalex/) | 2,000+ | 2026-12-14 | 100% (70) | Approval settings per role | Bundled with pricing; sub-accounts and some emails are in its premium version |

**Our angle in one sentence:** the smallest plugin that only does "apply, review, approve" for a store, with spam protection and privacy tools built in and free.

| Their free version | Ours (v0.1 / v0.3 / not doing) | Where |
| --- | --- | --- |
| Registration or request form for wholesale customers (Whols, WholesaleX; B2BKing's registration is Premium) | v0.1 (shortcode and block) | F1 |
| Manual approval or rejection by the owner (all four) | v0.1 | F3 |
| Role assigned on approval (Whols, for existing customers) | v0.1, from the owner's list of trade roles | F3, F5 |
| Emails to the owner and the customer (New User Approve, B2BKing, Whols, WholesaleX) | v0.1 | F4 |
| Spam protection (none of the four free versions has one but WholesaleX's reCAPTCHA, listed below) | v0.1: honeypot, time check, rate limit (reCAPTCHA is not used: it is an outside service) | F2 |
| Google reCAPTCHA (WholesaleX) | not doing | §6 1 |
| Extra form fields beyond the basics (Whols, WholesaleX: standard fields only) | v0.3, free: up to 5 owner-defined text fields | F9 |
| File upload (business licence): none of the four free versions (Whols and B2BKing sell it as Pro or Premium) | not doing: a public unauthenticated upload is a security and personal-data risk; the message can ask the applicant to email a licence | §7 |
| Approve by a link in the email: none of the four free versions (Whols sells it as Pro) | not doing: the owner email already links to the application on the screen, behind the login and nonce | §7 |
| Auto-approve (WholesaleX, per role) | not doing: only an owner's approval creates or changes a user (§6 8) | §6 8 |
| Email confirmation before approval (WholesaleX) | not doing: F2 stops bots and the owner reviews every application; it would send an extra email | §7 |
| Customizable approval and rejection emails (WholesaleX) | v0.3, free: subject and body editable, with placeholders | F10 |
| Customers or applications as CSV import and export (WholesaleX) | v0.3, free: export only of the applications list; import is not doing | F11, §7 |
| Zapier triggers on approve and deny (New User Approve, basic; its extended triggers are Pro) | not doing | §6 1 |
| Mobile app to approve or deny from a phone, with push notifications (New User Approve) | not doing: it needs an outside service (§6 1) | §6 1 |
| Pricing, tax exemption, groups | not doing: other plugins | §7 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | dealer application ("for WooCommerce" suffix per NAMING.md) |
| Tags (up to 5) | wholesale, b2b, dealer, application form, user approval |
| Other phrases for the readme | become a dealer, wholesale registration, trade account application, approve customers |

Chosen from the competitors' names and the research's seed phrases (volumes not measured).

## 6. Must never

1. Send applicant data, or anything else, to an outside service or captcha provider.
2. Grant an administrator-level role, or any role that is not on the owner's list of trade roles (F5).
3. Change checkout, prices, tax or payment methods.
4. Show one applicant's data to another applicant or to a visitor, including in an error message, the form's response or an email.
5. Keep a declined application longer than the retention setting (F6).
6. Rely on a WordPress nonce as the only protection of the public form (a cached page serves a stale one).
7. Load scripts or styles on a page that has no form.
8. Create or change a user from the public form: only an owner's approval does.
9. Show the form's "already applied" or "account exists" outcome to a visitor (F1 gives the same response either way, so the form can't be used to find which emails are customers).

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Public form: name, company, email, phone, message (shortcode `[perfda_form]` and block "Dealer application") | yes |
| Spam checks: honeypot, minimum time, rate limit per address; none needs a nonce | yes |
| Applications stored in one table; a list screen to review, approve or decline | yes |
| Email to the owner on a new application; to the applicant on approval or decline | yes |
| Approval: creates a WooCommerce customer, or adds the role to an existing user and keeps the other roles | yes |
| Setting: which roles the owner offers on approval (the trade roles) | yes |
| Retention setting for declined applications | yes |
| Personal-data exporter, eraser and privacy-policy text | yes |
| Documented action `perfda_after_approval` for "approved to pay on account" | yes |
| Tickbox "Also approve for pay on account" | later, once Performant Purchase Orders ships and documents the function to call (F5) |
| Filter to decide whether an application may be approved | yes |
| Extra form fields: up to 5 owner-defined text fields (F9) | v0.3 |
| Customizable owner, approval and decline emails (F10) | v0.3 |
| CSV export of the applications list (F11) | v0.3 |

**Not doing (v1), and why:** file uploads (a public unauthenticated upload; applicants can be asked in the message to email a licence), several forms, approval from an email link (the owner email already links to the screen, behind the login), notes, auto-approve (§6 8), email confirmation before approval, CSV import, a mobile app with push notifications (an outside service), reCAPTCHA or any captcha service, tax-exempt flags, prices by role, groups, a login or registration page replacement. Free-text custom fields are not in v0.1 but are planned for v0.3 (F9: at most 5 text fields, no types, no uploads). Each adds weight the small first version does not need, or belongs to another plugin. The plugin does not change how WooCommerce registers customers.

## 8. User flows and acceptance criteria

Words used below: an *application* is one stored row, with status `pending`, `approved` or `declined`. *Trade roles* are the roles the owner has ticked in the settings (F5). *The owner address* is the setting `perfda_owner_email`, defaulting to the WordPress administrator email.

1. **F1 Apply:** a visitor opens a page with the form, fills it in and sends it.
   - [x] Given a page with the shortcode or block, when it loads, then it shows five fields (name, company, email, phone, message) and a submit button, and the page's HTML holds no per-visitor value (so a page cache can store it).
   - [x] Given a valid submission, when sent, then one row is stored with status `pending`, the visitor sees "Thanks. We'll email you when we have decided.", and the owner address is emailed (F4).
   - [x] Given a missing name, a bad email, or a message over 2,000 characters, when sent, then nothing is stored and the field's error is shown with the typed values kept.
   - [x] Given an email that already has a pending application, or already belongs to a user holding a trade role, when sent, then the visitor sees the same thanks message, and no second row or email is created.
   - [x] Given a visitor with JavaScript off, when they send the form, then it works (a normal POST), and an error shows on the reloaded page.
   - [x] Given a plain POST to the form's address with the fields and no cookie, from a script, when it passes the F2 checks, then it is stored: nothing in the flow requires a nonce or a login.
2. **F2 Spam checks:** every submission passes three server-side checks, with no outside service.
   - [x] Given a hidden "website" field that is filled, when sent, then nothing is stored, no email is sent, and the visitor sees the same thanks message.
   - [x] Given a signed time token issued when the form was rendered (a timestamp signed with a key kept in the options table, in a hidden field), when the submission arrives less than 3 seconds after it, or more than 24 hours after it, or the signature is wrong, then it is refused with "Please wait a moment and try again." and nothing is stored.
   - [x] Given the page is served from a cache, when the token is 23 hours old, then the form still works: the token is checked against the key, not a session. At 25 hours old (past the one-day limit) it is refused as above.
   - [x] Given more than 5 submissions from one address in an hour, or more than 3 for one email in a day, when another arrives, then it is refused with "Please wait a moment and try again." (the same message as a bad token, so the visitor can't tell the checks apart) and nothing is stored. The address is counted as a hash held in a transient, not stored (§13).
   - [x] Given the owner's filter `perfda_form_limits` changes the numbers, then the new numbers apply.
3. **F3 Review and decide:** the owner opens Dealer Applications and approves or declines.
   - [x] Given a user with `manage_woocommerce`, when they open the screen, then they see applications newest first, filterable by status, with name, company, email, phone, message and date; and a user without it gets the standard no-permission page.
   - [x] Given a pending application, when the owner chooses Approve and a role (default: the first trade role) and confirms, then status is `approved`, the account change in F5 happens, and the applicant is emailed (F4).
   - [x] Given a pending application, when the owner chooses Decline, then status is `declined` with the decision date, and the applicant is emailed.
   - [x] Given an application already decided, when the same action is sent again, then nothing changes, nothing is emailed, and the screen says "Already decided."
   - [x] Given a hand-made request for Approve with no nonce, or a role that is not a trade role, then it is refused and nothing changes.
   - [x] Given bulk actions on selected applications, when "Decline" is chosen, then each is declined once and a count notice shows. Bulk approve is not offered.
4. **F4 Emails:** three emails, from the site's own mail (`wp_mail`), plain text, filterable.
   - [x] Given a new application, then the owner address gets name, company, email, phone, the message and a link to the screen.
   - [x] Given an approval, then the applicant gets a message that says they are approved and, for a new account, the WordPress set-password email (F5); given a decline, a short polite message, with no reason from the owner unless the owner typed one in the decision box.
   - [x] Given `wp_mail` returns false, then the application shows "Email not sent" with a "Send again" action, and the event is in the log (CORE C6). The decision itself still stands.
   - [x] Given any email, then the applicant's message text is never put into another applicant's email, and header injection characters (newlines) in name or email are removed or the application refused.
5. **F5 Approval creates or updates the account:** the owner may later choose to review accounts by hand instead.
   - [x] Given an email that has no user, when approved, then a user with the WooCommerce `customer` role plus the chosen trade role is created with a generated username, the name and phone saved to billing fields, and WordPress's set-password email is sent.
   - [x] Given an email that belongs to a user, when approved, then the chosen trade role is added and the user's other roles are kept.
   - [x] Given the chosen role is `administrator`, or any role with `manage_options`, `edit_users`, `promote_users` or `install_plugins`, or any role not ticked in settings, then it is refused at save and at approval, with a message.
   - [x] Given the settings screen, then it lists only roles that pass that test, and none is ticked by default; until one is ticked, Approve is disabled with "Choose a trade role in Settings first."
   - [x] Given a site developer hooks `perfda_after_approval( int $user_id, int $application_id )`, when an application is approved, then the action runs once with the new or updated user's id and the application id. Nothing in this plugin shows a pay-on-account tickbox or edits Purchase Orders' data directly. The tickbox is later (§7), once Performant Purchase Orders documents the function to call.
   - [x] Given the user creation fails (for example a username clash or a hook returns an error), then the application stays `pending`, the error is shown, and no email is sent.
6. **F6 Retention:** declined applications are deleted after a setting of days.
   - [x] Given a retention of N days (default 90, range 7 to 3650; an owner can type 0 to keep until deleted by hand), when a declined application's decision date is older than N days, then a daily batch deletes it, 100 rows per batch, and logs the count.
   - [x] Given pending applications, then they are never deleted by retention. Approved applications are kept (they are the owner's record of the decision) and are removed by the eraser or by hand.
   - [x] Given the owner deletes an application by hand, then its row is removed at once.
7. **F7 Privacy tools:**
   - [x] Given a request in Tools → Export Personal Data for an email, then the export holds that person's applications (all fields, dates, status).
   - [x] Given Tools → Erase Personal Data for an email, then its applications are deleted and the result says how many; the WordPress user, if any, is untouched (WordPress's own eraser handles users).
   - [x] Given the Privacy Policy guide, then it suggests text naming what is stored, why, the retention setting, and that no outside service is used.
8. **F8 Developer hooks:**
   - [x] Given `perfda_application_is_approvable( bool, array $application )` returns false, then Approve is refused with its message.
   - [x] Given `perfda_after_approval` and `perfda_after_decline` actions, then each fires once per decision with the ids. `perfda_after_decline( int $application_id, string $note )` also passes the owner's optional message to the applicant (`''` for bulk decline); the note is emailed, never stored.
9. **F9 Extra form fields (v0.3):** the owner adds up to 5 text fields to the form.
   - [x] Given Settings, when the owner adds a field with a label, a required tick and one line or several lines, then up to 5 are kept, and a sixth is refused with a message. With none defined the form is the five fields of F1 and nothing else changes.
   - [x] Given defined fields, when the form loads, then each shows after the message field, and the page's HTML still holds no per-visitor value.
   - [x] Given a required field left empty or an answer over 1,000 characters, when sent, then nothing is stored and the field's error is shown with the typed values kept.
   - [x] Given a valid submission, then the answers are stored as plain text in one JSON column of the applications table, keyed by field id with the label at the time of saving; the list screen and the owner email (F4) show them, escaped on output; the applicant's own answers never appear in another applicant's response or email (§6 4).
   - [x] Given F7, then the exporter includes the answers and the eraser deletes them with the row.
   - [x] Given a field is removed or renamed, then stored answers keep the label they were saved with.
10. **F10 Customizable emails (v0.3):** the owner edits the three emails on the Settings tab.
   - [x] Given Settings, then each of the owner, approval and decline emails has a subject and a plain-text body, with the placeholders `{name}`, `{company}` and `{site}`, and a "Reset to default" link that restores the built-in text.
   - [x] Given a saved template, when an email is sent, then the placeholders are replaced with the application's values, newlines are removed from the subject, and the existing filters still run on the result.
   - [x] Given an unknown placeholder or an empty body, then the unknown placeholder is left as typed and an empty body falls back to the default.
   - [x] Given the applicant's name contains placeholder-like text, then it is not expanded a second time, and one applicant's data never reaches another's email (§6 4).
11. **F11 CSV export (v0.3):** the owner downloads the applications list as a file. Import is not offered.
   - [x] Given a user with `manage_woocommerce`, when they choose Export on the list with a status filter, then they download a CSV of the applications in that status (all if none), by `admin-post.php` with a nonce; a user without the capability, or a request without a nonce, is refused.
   - [x] Given a cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return, then it is written with a leading apostrophe so a spreadsheet does not run it as a formula.
   - [x] Given 1,000 rows, then the file is written in batches without loading every row at once, and the request makes no outside call (§6 1).

## 9. Design

- **Components** (14, one job each; CORE excluded): `Lifecycle` (activation, uninstall, version check; CORE C12), `Settings` (owner address, trade roles, retention, keep data, the form key and the capability), `Applications` (the table's one reader and writer, with the status rules), `Form` (shortcode and block render, the field list), `Submission` (reads a POST, validates, stores, returns the one response), `SpamGuard` (honeypot, signed time token, rate limit), `Roles` (the one rule that says which roles may be granted), `Approval` (approve and decline, creating or updating the user; the only code that touches users), `Mailer` (the three emails, send-again), `Admin\ApplicationsScreen` (menu, delete and bulk handlers, notices), `Admin\ApplicationsTable` (the `WP_List_Table`: columns, status views, row actions, the decision controls, bulk actions), `Admin\SettingsScreen`, `Privacy` (exporter, eraser, policy text; uses CORE C13), `Retention` (the daily batch via CORE C5). **Added in v0.3** (SPEC change, built later): `CustomFields` (F9: the field definitions and their answers), `EmailTemplates` (F10: stored templates and placeholders; used by `Mailer`), `Admin\CsvExport` (F11).
- **Data:**

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Applications | custom table `{prefix}perfda_applications`: `id`, `status` (`pending`, `approved`, `declined`), `name`, `company`, `email`, `phone`, `message`, `created_at`, `decided_at`, `user_id` (null until approved), `mail_status`, and from v0.3 `extra` (JSON of the answers to F9, null if none); indexes on `status`, `email`, `decided_at`. Row cap 10,000: past it the form refuses with "Applications are closed for now." and the owner sees a notice | none | yes, unless "keep data" |
| Trade roles ticked | option `perfda_trade_roles` (array, autoload off) | none | yes |
| Owner address | option `perfda_owner_email` | the administrator email at activation | yes |
| Retention days | option `perfda_retention_days` | 90 | yes |
| Time-token key | option `perfda_form_key` (random, autoload off) | made at activation | yes |
| Rate-limit counters | transients `perfda_rl_*` (hash of address, never the address) | none | yes (expire in 1 hour or 1 day) |
| Form answers and list notices | transients `perfda_r_*` (the form's errors and typed values, 10 minutes) and `perfda_notice_<user id>` (the list's one message, 5 minutes) | none | `perfda_r_*` yes; `perfda_notice_*` no: it expires within 5 minutes and uninstall does not delete it |
| Keep data on uninstall | option `perfda_keep_data` | off | yes |
| Event log | option `perfda_log` (autoload off; 200 lines, 30 days; ids and counts only) | none | yes |
| Extra fields and email templates (v0.3) | options `perfda_custom_fields` and `perfda_email_templates` (autoload off) | none; built-in text | yes |
| Schema version | option `perfda_db_version` | set on activation | yes |

- **Hooks and REST:** no custom REST routes; the form posts to `admin-post.php` (action `perfda_apply`, for logged-out and logged-in visitors, no nonce, checks per F2). Admin actions use `admin-post.php` with a nonce and `manage_woocommerce`. Filters: `perfda_form_limits`, `perfda_application_is_approvable`, `perfda_trade_role_choices`, `perfda_capability` (default `manage_woocommerce`). Actions: `perfda_application_created`, `perfda_after_approval`, `perfda_after_decline`. These are the public names and are documented in the readme.
- **Admin UI:** one submenu under WooCommerce → Dealer Applications, with a native list table and a Settings tab on the same screen. Empty state: "No applications yet. Put the form on a page with the Dealer application block." Error states show the cause and the fix. The pending count is not shown in the admin menu bar or a dashboard widget.
- **Component → flows map:**

| Component | Flows | Roles |
| --- | --- | --- |
| `Form`, `Submission` | F1 | visitor, customer |
| `SpamGuard` | F2 | visitor |
| `Applications`, `Admin\ApplicationsScreen`, `Admin\ApplicationsTable` | F3, F6 | shop_manager, administrator |
| `Roles`, `Admin\SettingsScreen`, `Settings` | F5, F3 | administrator |
| `Approval` | F3, F5, F8 | shop_manager, administrator |
| `Mailer` | F4 | owner, applicant |
| `Privacy` | F7 | administrator |
| `Retention` | F6 | administrator |
| `Lifecycle` | §14 | administrator |
| `CustomFields` (v0.3) | F9, F1, F7 | administrator, visitor |
| `EmailTemplates` (v0.3) | F10, F4 | administrator |
| `Admin\CsvExport` (v0.3) | F11 | shop_manager, administrator |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page with no form (active vs inactive) | +0 queries, 0 bytes of our code | QUALITY.md §5 PR gate |
| Page with the form | ≤ 1 query of ours (none when the settings are cached); no script; ≤ 2 KB of CSS, only on that page | query-count test and size test |
| A submission (F1) | ≤ 4 queries of ours (rate check, duplicate check, insert, count) and 1 email | test on that request |
| Applications screen (1,000 rows, 20 per page) | ≤ 5 queries of ours | test on the large fixture |
| Page with the form, v0.3 | still ≤ 1 query of ours (the field definitions live in one cached option) | the same query-count test, with 5 fields |
| Retention batch | 100 rows per batch, 20 s limit, resumable | test with 5,000 declined rows |

Time budgets (submission under 300 ms) are recorded and judged nightly or at release, not in a PR gate.

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md`.
- Runs alongside: page caches (the form works on a cached page, F2), wholesale and pricing plugins (they read the role), Performant Purchase Orders (F5), WooCommerce's own registration and the block checkout (unchanged).
- Multisite: per-site tables, options and roles; network activation is allowed; uninstall loops the sites.
- Block and classic editor: the form is a block and a shortcode. Page builders show the shortcode.
- WooCommerce: HPOS and block checkout are declared compatible; the plugin touches no orders.

## 12. Tests that prove it

| Pain / flow | Test (type, file) | Passes when |
| --- | --- | --- |
| F1 | e2e: form on a page; PHPUnit `SubmissionTest` | stored once; same response for a repeat email; errors keep typed values |
| F1, P5 | e2e: page cached a day, then submit | still accepted (token is not session-bound) |
| F2, P5 | PHPUnit `SpamGuardTest`: filled honeypot, too fast, too slow, bad signature, rate limits | each is refused and nothing is stored |
| F3 | e2e: approve, decline, repeat the action, bulk decline | status as the criteria; a repeat sends no second email |
| F3, §6 | PHPUnit: forged approve (no nonce, no capability, bad role) | refused; nothing changes |
| F4, P1 | PHPUnit with `wp_mail` forced to fail | "Email not sent", then "Send again" works |
| F4 | PHPUnit: newline in name and email | no header injection |
| F5 | PHPUnit `ApprovalTest`: new email; existing user with two roles | new user has customer and trade role; existing user keeps all roles |
| F5, §6 2 | PHPUnit `RolesTest`: administrator, a custom role with `edit_users`, an unticked role | refused at save and at approval |
| F5 | PHPUnit `ApprovalTest`: approval fires `perfda_after_approval` once with the user and application ids; a repeat approval fires nothing | one call per approval; no Purchase Orders data written |
| §6 3, 8 | PHPUnit: before and after a submission and approval, checkout settings, prices and tax options are identical; no user exists after F1 | unchanged |
| §6 4 | PHPUnit: two applicants; responses and emails | no data of the other appears |
| F6 | PHPUnit with a frozen clock and 5,000 rows | only declined rows older than N days go, 100 per batch; pending kept |
| F7 | PHPUnit: exporter and eraser by email | as the criteria; the user untouched |
| §6 1 | outbound-request logger over every flow | no request leaves the site |
| §6 7, P4 | e2e: a page with no form | no script or style of ours |
| F9 (v0.3) | PHPUnit `CustomFieldsTest`; e2e: form with two fields | the limit of 5, required and length errors, answers stored, listed, exported and erased |
| F10 (v0.3) | PHPUnit `EmailTemplatesTest` | placeholders replaced once, subject newlines removed, reset restores the default, empty body falls back |
| F11 (v0.3) | PHPUnit `CsvExportTest` | capability and nonce refused, status filter, formula cells prefixed, batches, no outside request |
| §14 | uninstall leftover scan | nothing left (table, options, transients, events) |

Edge cases to test: an email in capitals or with a plus tag; a Unicode name; a message with HTML or `<script>` (stored raw, escaped on output, stripped in the email); an applicant whose username would clash; an existing user with the trade role already; the owner address missing or invalid; the table at its row cap; multisite; a logged-in customer who applies; two owners pressing Approve at once (second gets "Already decided").

## 13. Privacy, security and outside connections

- **Outside requests:** none. No captcha, no spam-check service, no telemetry. The three emails use the site's own mail.
- **Personal data stored:** name, company, email, phone and message of an applicant, and the answers to the owner's extra questions (F9), with dates and status, in the site's own database. The legal basis is the applicant's own request. Retention: declined applications go after the setting; pending ones stay until decided or deleted; approved ones stay until the eraser or the owner removes them. The IP address is not stored; the rate limit keeps a one-way hash in a transient that expires in at most a day. Exporter, eraser and privacy-policy text: F7.
- **Security:** the public form is the only unauthenticated write. Its protection is F2, not a nonce (§6 6). Every input is sanitised on save and escaped on output; the stored message is plain text. Admin actions need `manage_woocommerce` and a nonce. Role grants pass `Roles` only. Error messages never say whether an email is already a customer (§6 9).
- **External services:** the plugin makes no outside request, so the readme has no "External services" section; its Privacy section says that nothing is sent to an outside service.

## 14. Install, upgrade, deactivate, uninstall

- **Install:** creates the table, the key and the defaults; registers the retention event; adds no pages. **Deactivate:** removes the scheduled events; the plugin is not loaded, so `[perfda_form]` prints as plain text and the block shows nothing on the front end; no data is lost. **Upgrade:** no earlier version; `perfda_db_version` is compared on load, migrations through CORE C12 and never reset settings.
- **Uninstall:** always removes the scheduled events and the `perfda_rl_*` and `perfda_r_*` transients; removes the table and options unless "keep data" is ticked. Users and roles created by approval are not removed: they are the store's accounts. The `perfda_notice_*` transients are not removed; they expire within 5 minutes.

## 15. Open questions

1. ~~The WooCommerce version floor, and `wc_create_new_customer`.~~ Settled: approval calls `wp_insert_user()` with `wc_create_new_customer_username()` for the login (WooCommerce's username rules) and then `wp_new_user_notification( $id, null, 'user' )`. `wc_create_new_customer()` is not used: it also sends WooCommerce's own new-account email and refuses an empty password when "generate password" is off. Both functions exist on the plugin header's floor (WooCommerce 11.2); confirmed in `ApprovalTest` on the dev stack.
2. ~~Read the competitors' plugin pages and free readmes and fix the feature table in §4 before the first release. *The developer.*~~ **Resolved 2026-12-29 (#94):** the four free plugin pages and readmes were read (sources in §16); §4's rows are confirmed or added, and the four `decide` rows are for the owner.
3. Whether the signed time token needs to rotate its key on a schedule; the default is no. *The developer, first F2 issue.* **Answered (#10):** the key does not rotate on a schedule; a rotation would break every cached page.
4. The shortcode's behaviour for a visitor who is logged in and already holds a trade role: this spec shows a message "You already have a trade account." *The developer confirms it against WooCommerce's account pages.* **Answered (#75):** kept. Shown only to a signed-in user who holds a trade role, about their own account; it never depends on a submitted email, so §6 9 holds. A signed-out visitor and a signed-in customer without a trade role see the form. Proved by `FormTest::test_trade_user_sees_notice_customer_sees_form`. WooCommerce's My account page is its standard `[woocommerce_my_account]` page and does not repeat the notice's wording.

## 16. Sources

- Factory `research/performant-dealer-applications.md`: installs, ratings, review titles, overlaps (2026-12-25).
- New User Approve reviews: https://wordpress.org/support/plugin/new-user-approve/reviews/ (2026-12-25).
- WooCommerce Wholesale Prices reviews: https://wordpress.org/support/plugin/woocommerce-wholesale-prices/reviews/ (2026-12-25).
- Whols, B2BKing, WholesaleX plugin pages (premium lists): https://wordpress.org/plugins/whols/ , https://wordpress.org/plugins/b2bking-wholesale-for-woocommerce/ , https://wordpress.org/plugins/wholesalex/ (2026-12-25).
- Free features, read 2026-12-29: plugin pages https://wordpress.org/plugins/new-user-approve/ , https://wordpress.org/plugins/b2bking-wholesale-for-woocommerce/ , https://wordpress.org/plugins/whols/ , https://wordpress.org/plugins/wholesalex/ ; readmes from https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=SLUG (versions read: New User Approve 3.3.2, B2BKing 5.2.90, Whols 2.4.18, WholesaleX 3.2.5).
