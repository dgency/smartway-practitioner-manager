=== Smartway Practitioner Manager ===
Contributors: dgency
Tags: woocommerce, practitioner, wholesale, approval, registration
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Practitioner applications, review and approval for WooCommerce.

== Description ==

Smartway Practitioner Manager gives the shop team one place to review practitioner applications and decide on them,
with a full history of every decision. Customers see the site brand (Detoxamin by default; change it in Settings).

Features:

* **Applications list** (Practitioner > All Practitioner): summary cards (Total, Pending, Approved, Declined), search by
  name, email, practice or reference (PR-00012), status views, date filter, sorting, paging and bulk Approve / Decline.
* **Pending Practitioner** submenu with a live count bubble.
* **Details screen**: personal and professional details, the license document (administrators only, through the
  existing secure download), status, reviewer, notification status and a chronological activity history.
* **One decision path**: Approve, Decline (optional reason shown to the applicant, separate internal note, optional
  email), Revoke practitioner access, Reopen, Resend the last email, internal notes. Every change is checked against
  the current status in one database statement, so a double click or two admins at once cannot process an
  application twice.
* **Emails** (branded through the site design plugin when it is active, plain fallback otherwise): application
  received (applicant), new application (admin recipients from Settings), approved (with a one-time set-password link
  for new accounts) and declined. Each send is recorded; a failed email never undoes a decision. On the development
  site (new., staging., dev. hosts) customer emails are blocked by the design plugin and the admin sees the link instead.
* **Intake**: the existing designed form on /practitioner-apply/ stays. Its REST route asks this plugin to validate
  (required fields, practitioner type, terms, a license number, website or document, honeypot, rate limit, duplicate
  and existing-account checks) and to store the application.
* **Front end**: signed-in applicants whose application is pending or declined see a status message on the My Account
  dashboard and are sent there from practitioner-only pages (Settings > restricted page slugs).
* **Import existing records** (Practitioner > Import existing records): a dry-run report first, then an explicit,
  repeatable import that creates application records for users who already have the practitioner role (about 993
  imported from the old site) and for the practitioner form submissions stored by the design plugin. Uncertain
  records are flagged for review (role removed, deleted account, duplicate, staff email, incomplete). The import never
  changes roles or user data and never sends email.
* **Sync with changes made elsewhere**: when someone adds or removes the practitioner role in Users (or another plugin
  does), the change is recorded in the history and the application status follows. The change itself is never undone.
* **Old approval button closed**: the design plugin's "Practitioner account" box on form submissions is replaced, and
  old approve links are routed through this plugin, so there is a single approval path with history.

= Roles: why there is no "pending" or "declined" role =

Approval gives the EXISTING `practitioner` role. That role is the only switch for wholesale prices (WooCommerce
Customer Role-Based Pricing), the practitioner portal, the $500 free-shipping rule and the practitioner sign-in
redirect, and this plugin only ever gives it through Approve.

The plugin does NOT create `smartway_practitioner`, `smartway_pending_practitioner` or `smartway_declined_practitioner`
roles. Any extra role would become a pricing role in the role-based pricing plugin and in the design plugin's price
lists. Pending and declined applicants keep whatever role they already had (customer, or no account at all), so they
simply shop at retail prices. The plugin never creates, edits or deletes the role definition; it only adds or removes
the role on individual users.

* Approve: the user's roles are saved first, then `practitioner` is added and `customer` removed; every other role is
  kept. A new account is created when the applicant has none. Staff accounts are refused.
* Revoke: `practitioner` is removed and the saved roles come back (or `customer` when nothing is left). The account
  keeps its orders and customer access.

Status of a user: approved = has the practitioner role; otherwise the latest application decides (pending or declined).

= Shortcodes =

* `[smartway_practitioner_registration]` renders the practitioner application form (the same markup as the designed
  form, driven by the design plugin's scripts). Signed-in applicants with a status see their status box instead;
  declined applicants see the message and the form so they can apply again.
* `[smartway_practitioner_status]` shows the signed-in user's application status, submission date, reference and,
  for declined applications, the reason if one was given. Guests see a sign-in link. It never looks anything up by email.
* `[smartway_practitioner_login]` is not provided: practitioners use the site's existing sign-in.

An Elementor widget "Practitioner application" renders the registration shortcode when Elementor is active.

= Developer API =

* `smartway_pm()` returns the plugin object (services: approval, access, migration, email, registration, ...).
* `smartway_pm_user_status( $user_id )` returns 'approved', 'pending', 'declined' or ''.
* `smartway_pm_is_approved( $user = null )`.
* `smartway_pm_intake_validate( $fields, $request )` and `smartway_pm_intake_store( $submission_id, $fields, $request, $has_file )`
  are called by the design plugin's form route.
* Actions: `smartway_pm/application_created`, `smartway_pm/application_approved` ($id, $user_id),
  `smartway_pm/application_declined`, `smartway_pm/application_reopened`, `smartway_pm/application_revoked`
  ($id, $user_id), `smartway_pm/loaded`. Filters: `smartway_pm/admin_recipients`, `smartway_pm/email_args`,
  `smartway_pm/user_status`.

The plugin registers no public REST routes. Every admin change is a nonce-checked POST to admin-post.php and needs the
`manage_smartway_practitioners` capability, which administrators get on activation.

== Installation ==

1. Upload the `smartway-practitioner-manager` folder to `/wp-content/plugins/` and activate it.
2. Open Practitioner > Settings: check the admin notification recipients and the brand name.
3. Open Practitioner > Import existing records, read the report, then run the import.
4. Optional: send a test application from /practitioner-apply/.

== Frequently Asked Questions ==

= Is deactivating safe? =

Yes. Deactivation deletes nothing, changes no role and grants nothing. Everybody keeps the role they have: approved
practitioners keep their wholesale prices and portal. While the plugin is inactive the design plugin's form route
falls back to its previous behaviour (submissions are stored as form submissions and the design's own emails are sent).

= How do I roll back? =

1. Deactivate the plugin (or replace its folder with the earlier copy and keep it active).
2. Nothing else is needed: the tables, history and settings stay in place, and the plugin's database tables are only
   ever extended, never rewritten.
3. Re-activating, or installing the newer copy again, continues where it left off. If two copies are active by
   mistake, the second one stops quietly instead of breaking the site.
4. Applications that arrived while the plugin was inactive are ordinary form submissions; the import (step 3 of
   Installation) picks them up later. It is safe to run it more than once.

= What happens when I delete the plugin? =

By default nothing is removed: deleting the plugin from the Plugins screen leaves the applications, history and
settings in the database.

All plugin data is removed only when "Delete all plugin data when the plugin is deleted" (Settings > Danger zone) is
turned on before deleting. Then the two tables (`{prefix}spm_applications`, `{prefix}spm_events`), the options and
transients that start with `spm_`, the plugin's own `_spm_` user and post meta, the list screens' screen options
(per-page count and hidden columns) and the `manage_smartway_practitioners` capability are removed.

Even then the plugin never removes: the `practitioner` role or any user's roles, user accounts, orders, the design
plugin's form submissions, their data or the uploaded license documents.

= Who can review applications? =

Users with the `manage_smartway_practitioners` capability (administrators by default). Downloading a license document
also needs `manage_options`, because it goes through the design plugin's protected download.

== Changelog ==

= 1.1.0 =
* Applications, review and approval with history, emails, import of existing practitioners and submissions, role sync,
  front-end status, shortcodes and an Elementor widget.
