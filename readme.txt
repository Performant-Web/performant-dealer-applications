=== Performant Dealer Applications ===
Tags: wholesale, b2b, dealer, application form, user approval
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A become-a-dealer form for WooCommerce. You approve or decline each application, and approval gives the customer a trade role.

== Description ==

Performant Dealer Applications is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* Activation creates the applications table and the default settings; uninstall removes them, unless "keep data" is set (on each site of a network).
* Roles: the one rule for which roles a dealer may be given. Administrator-level roles are always refused. Developers can narrow the offered roles with the filter `perfda_trade_role_choices`; a filter cannot add a refused role.
* Settings: the owner address (defaults to the administrator email), the trade roles (none ticked by default), the retention days (0, or 7 to 3650; default 90) and "keep data". Developers can change the capability that guards the admin screens with the filter `perfda_capability` (default `manage_woocommerce`).
