=== GDPR Consent Scanner ===
Contributors: giuse
Tags: gdpr, cookies, consent, privacy
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Consent banner with prior blocking, cache-safe choices, a browser recorder for cookies and scripts, and a filesystem consent log.

== Description ==

GDPR Consent Scanner adds a consent banner and blocks non-essential scripts, iframes, pixels, and preconnect hints until the visitor chooses. The HTML kept in the page cache is always the blocked version. The choice is applied in the browser, so the cache stays anonymous and is never bypassed. Allowed scripts start without a reload, unless a category that was already accepted is turned off.

Visitors can accept all, reject all, or choose Preferences, Statistics, and Marketing. Necessary cookies stay on, and rejecting is as easy as accepting. A fixed button, or the `[gdpr_manage_consent]` shortcode, reopens the banner. Consent lasts 180 days, or until the policy version changes. Without JavaScript, non-essential cookies stay off.

The scanner is a browser recorder. An administrator starts it, browses the site, and stops it. It ends by itself after 20 minutes. It stores cookie names and script addresses, never cookie values. Known services are classified from a local list. Unknown ones stay uncategorized and are not blocked until a category is assigned. A row can warn a visitor who clicks a blocked element, or show a notice where a blocked iframe would have loaded. Tracker cookies listed in the rules are removed from HTTP responses. WordPress, WooCommerce, and the consent cookie are never removed.

Consent is stored as one JSON line per choice, in monthly files inside a protected folder under uploads. The log keeps a SHA-256 hash of the IP address and user agent, salted with the WordPress salt, not the raw values. Records can be filtered by consent ID and exported as CSV or JSON.

The plugin has no external services and no extra database tables. Public page views do not query the database for the log.

== Installation ==

1. Upload the `gdpr-consent-scanner` folder to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins screen in WordPress.
3. Open Settings, then GDPR Consent & Cookie Scanner, and set the banner text and the privacy policy URL.

== Frequently Asked Questions ==

= Where are consent records stored? =

In a randomly named folder under `wp-content/uploads`. The folder is blocked from public access. Uninstalling the plugin removes its settings and leaves the records in place.

= Does the banner load scripts from another site? =

No. The banner, the scanner, and the consent log all run on this site.

== Changelog ==

= 1.0.1 =
* Use the WordPress 6.9 template enhancement output buffer for HTML rewriting, with a legacy buffer that is always closed explicitly on shutdown.

= 1.0.0 =
* First release.
