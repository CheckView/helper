=== CheckView – Form & Checkout Testing ===
Contributors: checkview, inspry
Donate link: https://checkview.io/
Tags: form testing, form monitoring, wordpress testing, woocommerce testing, site monitoring
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html
Stable tag: 2.6.13

[CheckView](https://checkview.io/) automates WordPress form and WooCommerce testing, monitoring key flows on a schedule to catch failures before they cost you leads or sales.

== Description ==

Websites rarely fail loudly. Forms stop submitting. Leads disappear. Emails never send. Checkout buttons break quietly in the background. These issues often go unnoticed until sales or leads are lost.

CheckView automatically tests your WordPress forms on a schedule, using real browser sessions to verify that submissions complete successfully and emails are sent. It also supports testing logins, carts, and WooCommerce checkout flows.

Built specifically for WordPress and WooCommerce, CheckView helps site owners, developers, and agencies detect problems early and resolve them faster, without writing code or setting up complex testing infrastructure.

https://www.youtube.com/watch?v=b2uAcpdsjpM

== Works Well With ==

CheckView works well with popular WordPress form and eCommerce plugins including Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Ninja Forms, Formidable Forms, Forminator, WS Form, Elementor Pro Forms (classic), and WooCommerce.

== Important ==

This plugin requires an active [CheckView](https://checkview.io/) account.  The plugin can be installed and activated without an account, but automated testing features are only available once the site is connected to the CheckView platform.

== Key Features ==

= Automated WordPress Form Testing =

   * Run real browser-based tests on WordPress forms, including multi-step and dynamic forms
   * Validate form submissions from start to finish, including email notifications
   * Test WooCommerce checkout flows alongside forms for the most complete coverage
   * Verify full form submissions, including email notifications and stored entries
   * See whether your form emails pass SPF and DKIM, the checks Gmail, Outlook and Yahoo use
   * Run tests as a desktop browser or an emulated mobile device
   * Test forms that open in popups or modals and forms with file upload fields
   * Confirm WooCommerce order creation when testing checkout flows
   * Test real WooCommerce products or automated test products
   * Detect silent failures that uptime monitoring alone cannot catch

= Scheduled Monitoring & Alerts =

   * Schedule tests to run daily, weekly or monthly
   * Get alerts by email, Slack or webhook when a test fails
   * Turn on Auto-Retry and a failed scheduled test runs again, which helps tell a real problem from a brief hiccup
   * View detailed failure logs and video recordings showing exactly where the test broke
   * Get an AI summary of why a test failed and what to try next

= No-Code, One-Click Setup =

   * Connect your site to CheckView with a single click
   * No Chrome extensions, GitHub repositories, or custom scripts required
   * Replace repetitive manual testing with reliable automated coverage
   * Tests are executed externally without impacting visitor page load times

= Custom Test Flows =

   * Customize test steps to match your theme, plugins, and site structure
   * Adjust URLs, selectors, and checkout behavior using the built-in test flow editor
   * Designed to adapt to real-world WordPress customization
   * Build or rebuild a custom test flow with AI (beta)
   * Keep login test passwords encrypted instead of in plain text

= AI Assistants and REST API =

   * Connect CheckView to Claude, Claude Code, Cursor and other AI assistants through the CheckView MCP server
   * Ask your assistant to run tests, read results and create form and checkout tests
   * Automate CheckView with the REST API for websites, test flows and results

== Who CheckView Is For ==

   * Sites that rely on contact, lead, or application forms
   * WooCommerce stores where checkout reliability matters
   * Agencies managing multiple WordPress sites
   * Teams that want automated testing without writing code

== Common Use Cases ==

*  Monitoring contact and lead forms after plugin or theme updates
*  Verifying checkout functionality before marketing campaigns
*  Catching silent failures caused by security, theme, or plugin conflicts

== Built for Form-Heavy Sites, Agencies & Multiple Websites ==

   * Monitor multiple sites from a single dashboard
   * Track site health and test results across client websites
   * Complement existing uptime monitoring with functional testing
   * White label mode hides the plugin or renames it in WordPress admin so clients do not see the CheckView name

== Privacy & Data Protection ==

   * Test data is automatically purged from your website after each run
   * No personal customer data is stored
   * Designed to protect the integrity of form submissions and WooCommerce orders
   * Help keep test submissions and orders out of your CRM, mailing lists, webhooks and other integrations. Turn on the Disable Form Integrations During Tests setting (Disable Actions in the plugin changelog)
   * Common analytics, ad and session replay trackers such as GA4 and the Meta Pixel are blocked during tests so most test traffic stays out of your reports. You can add or turn off blocked scripts under Excluded Scripts
   * All requests are authenticated, and the plugin only responds to authorized CheckView test traffic

== Account and Pricing ==

   * CheckView is currently available to agencies and site owners via the CheckView platform. An active account at [CheckView](https://checkview.io/) is required. Please visit the site for current plans and availability.

== Data Usage Transparency ==

When connected, CheckView may access the following non-sensitive data strictly for testing purposes:

  * WordPress site metadata (core version, active theme, installed plugins)
  * Form and WooCommerce metadata needed to generate and validate tests (no personal customer data)
  * Product names and images used for checkout test selection
  * CheckView's own logs for test requests. They include the host names your server contacts while it handles a test. They also include any PHP fatal error during a test, with credentials hidden
  * The notification emails a test submission or test order sends (see External Services below)

== External Services ==

This plugin connects to the following services.

  * CheckView (app.checkview.io and verify.checkview.io). The plugin downloads CheckView's public key which it uses to confirm that a request really comes from CheckView. It also downloads the list of IP addresses CheckView tests from. That list lets test traffic get past your security and anti-spam plugins. The key is downloaded when a request needs checking and no copy from the last 12 hours is cached. The IP list is downloaded during tests and by an hourly background check when the cached copy is older than 12 hours. These downloads carry no form or visitor data. Like every WordPress HTTP request they identify the site by its URL and WordPress version. Once the site is connected, the CheckView platform calls the plugin's REST API to read the data listed above and to run tests. [Terms of Service](https://checkview.io/terms-of-service/), [Privacy Policy](https://checkview.io/privacy-policy/).
  * CheckView test inbox (test-mail.checkview.io). During a test the notification emails for the test submission or order are sent to CheckView's test inbox so CheckView can confirm they were sent. Your real recipients get them only if Deliver Test Emails to Form Recipients is on.
  * CleanTalk (api.cleantalk.org). Used only when the CleanTalk plugin is active and has a valid key. During a CheckView test the plugin reads your CleanTalk Anti-Spam and SpamFireWall allow lists and adds CheckView's test IP address to both and its email domains to the Anti-Spam list. The request carries your site's CleanTalk account token. [License Agreement and Privacy Policy](https://cleantalk.org/publicoffer).

== What CheckView Does Not Do ==

CheckView does not replace manual QA, visual regression testing, or load testing tools. It is designed specifically to verify that critical WordPress actions, such as form submissions and checkout flows, function correctly over time and may require manual adjustment depending on your specific website setup.

== Installation ==

1. Upload the CheckView plugin to the /wp-content/plugins/ directory

2. Activate the plugin from the Plugins menu in WordPress

3. Return to [CheckView](https://checkview.io/) to connect your site and configure tests

== Documentation ==
Extensive documentation can be found in our [Docs](https://checkview.io/docs/) hub.

== Support ==
Support is available directly within the CheckView dashboard. Our team can help troubleshoot issues, configure your tests, and build custom test flows for your site.

== Frequently Asked Questions ==

= Do I need a CheckView account? =

Yes. A [CheckView](https://checkview.io/) account is required to enable automated testing features. The plugin alone does not perform testing without being connected to the platform.

= Which form plugins does CheckView support? =

CheckView supports automated testing for many popular WordPress form plugins, including WS Form, WPForms, Ninja Forms, Gravity Forms, Formidable Forms, Forminator, Contact Form 7, Fluent Forms, and Elementor Pro Forms (classic). Elementor support covers the classic Form widget and requires Elementor Pro; V4 "Atomic" forms are not supported.

= If my preferred form plugin is not listed, can I still use CheckView? =

Yes. CheckView can still be used with other form plugins, though validation may be more limited and some manual setup may be required using the test flow editor. Our support team is available to help ensure your tests are configured correctly.

Support continues to expand and CheckView is designed to adapt to custom themes and form configurations using customizable test flows. 

= Can CheckView test WooCommerce checkout flows? =

Yes. CheckView is designed to automatically generate test flows for standard WooCommerce product, cart, and checkout pages, allowing sites to be tested for add-to-cart functionality and the full checkout process.

CheckView can safely test payment gateways using its built-in dummy checkout method or by leveraging Stripe in test mode, ensuring checkout functionality is validated without processing real transactions.

= Can I use CheckView to test logins, learning management systems, or specific user flows? =

Yes. CheckView can be used to test a wide range of user flows, including logins, learning management systems, and other custom interactions. These tests may require manual configuration, but CheckView provides powerful assertion support to validate specific actions, messages, and outcomes throughout the flow.

= Does CheckView replace uptime monitoring? =

No. CheckView complements uptime monitoring.

Uptime monitoring checks whether a site is online. CheckView verifies that critical actions, such as form submissions and checkout flows, actually work. A site can be online while forms or checkout are broken. CheckView is designed to catch those silent failures.

= Will automated tests affect real users or create real orders? =

No. CheckView is designed to run safely in the background.

Form data and test orders are automatically handled and cleaned up after each test. No real customer data is stored, and test activity is isolated from real users.

= Does CheckView work with CAPTCHA and anti-spam plugins? =

Yes. CheckView includes compatibility handling for common CAPTCHA and anti-spam solutions, including honeypots, Google reCAPTCHA, hCaptcha, Cloudflare Turnstile, WP Armour, Akismet, OOPSpam, CleanTalk and popular security plugins such as Solid Security, Defender, All In One Security and Wordfence.

These protections are safely bypassed during automated tests while remaining active for real visitors.

= Do I need to write code or configure scripts? =

No. CheckView is a no-code solution.

Most sites can connect and start testing with a single click. Custom test flows can be adjusted visually without writing code.

= Can I use CheckView on multiple websites? =

Yes. CheckView is built for agencies and site owners managing multiple WordPress websites. All connected sites can be monitored from a single dashboard.

= What happens when a test fails? =

When a test fails, CheckView records the failure, captures logs and a video replay, and sends an alert by email, Slack or webhook so you can see exactly where and why the issue occurred. An AI summary can explain what likely went wrong.

= Does this slow down my site? =

No. CheckView runs tests externally using real browser sessions and does not add load to normal visitor traffic. Tests are executed on a schedule and are designed to have minimal impact on site performance.

= Can I pause or schedule tests? =

Yes. Tests can be scheduled to run automatically, and you can pause or adjust test schedules at any time through the CheckView dashboard.

= Is this suitable for staging or production sites? =

Yes. CheckView can be used on both staging and production environments. Many users run tests in production to ensure real-world functionality, while others use staging for pre-release validation. Staging sites behind a username and password prompt can be tested too. Save the login in the site's settings. CheckView stores it encrypted and sends it only to that site.

= Does CheckView work with custom themes? =

Yes. CheckView is designed to work with custom WordPress themes. Test flows can be adjusted to match custom layouts, selectors, and user flows using our visual step editor, allowing testing to align with how your site is built.

= What data does CheckView store during tests? =
CheckView runs tests externally. Temporary test data created on your site (such as test entries or test orders) is cleaned up after each run. CheckView does not store customer personal data as part of testing.

= Where do I get support? =

Support and test configuration are handled through the CheckView platform. Please visit [CheckView](https://checkview.io/) for documentation and support resources.

== Screenshots ==

1. Create a test flow: pick a form or WooCommerce product and choose how often CheckView tests it.

2. A test flow's run history, with a pass or fail for every run, the latest result and a video of the test.

3. The plugin's general settings in WordPress admin, where you can choose whether its data is deleted on uninstall and refresh the CheckView cache.

== Changelog ==

= 2.6.13 =
* Ninja Forms: During a test, the widgets of the built-in Cloudflare Turnstile and hCaptcha no longer load. Tests of these forms already passed, but the widget still ran in the test browser. Visitors see the captcha as before.

= 2.6.12 =
* Email tests: When a notification's recipient is blank or not a valid email address, CheckView now stops that email during a test so it cannot reach anyone. Until now an invalid address was left as it was and a mailer that sends through its own service without checking the address (such as Elastic Email Sender) could deliver the test email to the site's real recipient. WPForms is covered too, including notifications WPForms Pro sends later in the background.
* Email tests: With a blank or invalid recipient the test still fails and no email is sent.
* Email tests: A recipient that holds an invisible character, such as a non-breaking or zero-width space left by a copy and paste, now counts as a valid address and the test email goes to CheckView's inbox. CheckView's log notes it so the recipient can be retyped, since WordPress's own mailer rejects such an address.
* Email tests: An email sent during a test with a blank To but a valid Cc or Bcc is now redirected to CheckView's inbox like any other test email.
* Email tests: The log line for an invalid recipient now describes it (its length and whether it holds an @, non-ASCII or control characters) without showing the address.

= 2.6.11 =
* Forms: Test entries in Gravity Forms, Fluent Forms and Ninja Forms are now deleted even when WP-Cron does not run on the site or loses the scheduled delete. This applies to tests run after this update. Each later test, and CheckView's daily cleanup, deletes test entries still there 20 minutes after their test. Until now such entries could pile up in the form plugin.

= 2.6.10 =
* Tracking: When a test runs with Disable Actions on, the Stape Conversion Tracking plugin no longer sends the test order to your server container through its order webhooks. It also no longer adds the test's customer to Google Ads Customer Match. Until now a test order could be reported as a real sale this way. Purchase events that Stape sends from the browser are blocked separately by CheckView's test browser.
* Tracking: A status change made outside the test is not covered, such as one made later by a payment gateway. Stape's one-time upload of past customers to Customer Match is not covered either.

= 2.6.9 =
* Contact Form 7: Its Google reCAPTCHA no longer loads on the pages a test opens. CheckView tried to remove it but usually did so before Contact Form 7 had added it. Until now an error from Google could stop the test from submitting the form.
* Contact Form 7: The Cloudflare Turnstile built into Contact Form 7 6.2 or later no longer loads on the pages a test opens.
* Contact Form 7: Your visitors still get both reCAPTCHA and Turnstile. Test pages served from a full-page cache are not covered by either change.

= 2.6.8 =
* WooCommerce: A test order no longer sends a "new order" alert to phones that use the WooCommerce mobile app (WooCommerce 10.7 or later). This applies whatever the test's Disable Actions setting. Until now tapping the alert opened an order CheckView had already deleted. Alerts sent by WordPress.com through Jetpack rather than by WooCommerce itself are not covered.
* Admin: The footer credit on CheckView's settings page now links to CheckView and is hidden when CheckView hidden mode is on.

= 2.6.7 =
* WooCommerce: When a test runs with Disable Actions on, its order is no longer recorded with Avalara by WooCommerce AvaTax, or pushed or queued for QuickBooks by MyWorks Sync for QuickBooks Online when the order is placed or paid. A scheduled MyWorks sync that runs while the test order still exists is not covered.
* WooCommerce: When a test runs with Disable Actions on, Kit (ConvertKit) for WooCommerce no longer adds the test's customer to your Kit list or records the test order as a purchase in Kit. It also no longer keeps the test's checkout email for its abandoned cart tagging.
* WooCommerce: ShipStation for WooCommerce no longer imports a test order, whatever the test's Disable Actions setting, when it checks the store for new orders while the test order still exists.
* Tracking: When a test runs with Disable Actions on, the test's page views, cart, checkout and purchase are no longer sent to ad platforms from your site's server by Facebook for WooCommerce (3.3.0 or later), PixelYourSite (11.4.8 or later for all pixels, earlier versions for Meta and most OpenAI events), Pinterest for WooCommerce (1.6.3 or later) or Meta Pixel for WordPress. Before, a test checkout could be counted as a real purchase in ad reporting. On older Facebook for WooCommerce and Pinterest for WooCommerce versions the pixel is switched off for the test's pages instead. Events a plugin sends later from a scheduled job are not covered. Turn Disable Actions off for a test that should reach your Conversions API.
* Logs: During a test, CheckView now records which hosts your site's server calls through the WordPress HTTP API while it handles the test's own requests: host name, method and count, in a new outbound log. It never writes the full address, query strings, headers, keys or content. Nothing is blocked, delayed or changed. Plugins that use their own HTTP client and calls made later by scheduled jobs are not covered. To turn it off, run `wp option update cv_outbound_watch off` with WP-CLI or return false from the `checkview_outbound_watch_enabled` filter.

= 2.6.6 =
* WooCommerce: URGENT for stores that use the WooCommerce Stripe Gateway plugin, version 11.3.0 (released December 8th, 2026) or later. Please update now. A CheckView checkout test could leave the store's Stripe in test mode. This is caused by a change in Stripe Gateway 11.3.0. That version began refreshing its saved payment method list during ordinary storefront visits and saving its settings when the list changed. Earlier versions did not do this. CheckView has long put Stripe in test mode for its own test visits only. That has not changed. With the Stripe change a test visit's test mode was saved along with the refreshed settings. The store could not take real payments until someone switched it back. CheckView now keeps the store's real Stripe mode whenever the settings are saved during a test.
* WooCommerce: Every checkout test can switch Stripe to test mode until you update. Open WooCommerce > Settings > Payments after the update. If Stripe shows "Test mode" and you did not set that, switch test mode off in the Stripe settings.
* WooCommerce: The same protection now covers the Simple Cloudflare Turnstile list of skipped payment methods. CheckView adjusts that list during a test.

= 2.6.5 =
* WooCommerce: When a test runs with Disable Actions on, its order is now held back from webhooks and Mailchimp until CheckView deletes it, not only while the test is running, and the MailerLite block no longer lapses after a day. Before, another plugin saving the order shortly after the test (a background job, for example) could still send it to a connected system such as an order-management or shipping service. The "Order updated" webhook for a pending order that the checkout reuses is now held back too.
* WooCommerce: The same now covers custom Action webhooks on order events and sub-orders other plugins create for the test order. On stores that require an account at checkout, webhooks for the customer account a test creates are also held back for as long as that account exists.
* WooCommerce: An integration that asks the WooCommerce REST API by ID for a test order held back this way now gets "Invalid ID", and order lists that name the ID directly leave it out, as other order lists already did.
* WooCommerce: With Disable Actions off, the "Order deleted" webhook for a test order is now sent like the test's other webhooks instead of always being held back.

= 2.6.4 =
* WP 7.2 compatibility: Bump "Tested up to" to 7.2.
* WooCommerce: Declare compatibility with WooCommerce 11.3 (was 8.3), so WooCommerce no longer marks CheckView as untested with current versions.
* Contact Form 7: A drop-down left empty no longer writes an "Undefined array key 0" PHP warning to the error log during a CheckView test.
* Contact Form 7: On a form whose drop-down options send a different value than they show (CF7 "pipes", for example "Sales|sales@example.com"), the notification's recipient during a CheckView test is now worked out as it is for a real submission, so the test email reaches CheckView's inbox again. Since 2.6.3 an email addressed only through such a drop-down was left unaddressed, so the email test failed. CheckView's stored entry still records the option that was chosen, now also for multiple-choice drop-downs and for options whose label contains a quote or slash.
* Updates: On hosts that restrict PHP's OPcache API (for example Pressable), the plugin no longer writes a PHP warning for each of its files when it is activated or updated, and its log line now says the cache was not cleared instead of claiming it was.

= 2.6.3 =
* Connection: The plugin now also accepts CheckView's signed token from the request URL when the Authorization header is missing or holds other credentials. This fixes CheckView's requests on servers that drop the Authorization header, and prepares for testing sites behind an HTTP basic auth password prompt, which CheckView will support in a later update.
* Application passwords: On a site that uses WordPress application passwords and sits behind an HTTP basic auth password prompt, requests made while connecting a site or during a CheckView test (for example a form submitted through the REST API) are no longer read as an application password login, so WordPress will not reject them. This takes effect once CheckView supports testing sites behind HTTP basic auth. Other requests are unaffected.
* Email tests: When a form or WooCommerce would send a notification to nobody, CheckView no longer sends that email to its test inbox, so the email test now fails just as the real email would. A blank recipient list (for example Forminator routing rules that match no address) is caught for Forminator, Formidable, Contact Form 7, Elementor, Ninja Forms, WPForms and WooCommerce. A recipient that is not a valid email address (for example an unreplaced [your-email] tag, or a mistyped WooCommerce order recipient) is caught for Forminator, Contact Form 7, Elementor, Ninja Forms, WPForms and WooCommerce, and for notifications that custom code sends straight through wp_mail() during a test. Fluent Forms and Everest Forms are unchanged and still send such an email to the test inbox. To restore the previous behaviour, add define( 'CHECKVIEW_GUARD_UNADDRESSED_EMAIL', false ); to wp-config.php.
* WooCommerce: The order email recipient filter used during a test now runs after store code, so it sees the final recipient list. A store snippet that blanks the recipient for test orders now makes the email test fail, as it would for a real order.

= 2.6.2 =
* Speed: Ordinary visitors' requests no longer read CheckView's whitelist. It is read only for a request that could be a CheckView test, and refreshed hourly in the background. This also covers the Solid Security and Defender allowlists.
* Speed: CheckView's whitelist download gives up after 5 seconds instead of 500, and a failed download is retried after 5 minutes instead of on every request.
* Defender: A CheckView test no longer replaces Defender's Global IP allow and block lists. CheckView's allowlists now also apply to Defender Pro and Solid Security Pro.
* WooCommerce: The CheckView test product is no longer created on every store. It is created as a draft when CheckView first needs it and published when a WooCommerce test runs. On update, an existing published test product is switched to draft once.
* WooCommerce: The product list sent to CheckView now includes stock status and refreshes as soon as a product changes, including on sites using Redis or Memcached.
* WooCommerce: Only the test's own order is marked as a CheckView test order. Before, another order saved in the same request (for example a subscription renewal) could be marked and then deleted by the clean-up.
* WooCommerce: Test order clean-up now deletes a customer only if a CheckView test created it, and never one with admin rights or with orders left.
* WooCommerce: The delete test orders endpoint now needs an order id and only deletes CheckView test orders.
* WooCommerce: An order email sent from a request on the server itself (for example WP-Cron) no longer goes to CheckView instead of the shop.
* Test users: A daily clean-up removes CheckView test users left behind by failed test checkouts and by tests on registration forms.
* Forms: CC and BCC recipients are now removed from every test email unless delivery to form recipients is turned on. WPForms test notifications no longer reach CC recipients or extra Send To addresses.
* WPForms: Forms added with the WPForms Divi module or Elementor widget now stay on the page for the whole CheckView test.
* Logs: When a test finds no entry, the log no longer says the submission "likely succeeded".

= 2.6.1 =
* Formidable: Stop listing forms with no published status. Formidable shows no submit button on them, so a test could never submit.
* Formidable: On Formidable 7.0 and later, a CheckView test flagged by StopForumSpam, Akismet or the WordPress comment spam check is no longer saved as a spam entry, which also stopped its notification email.
* WPForms: Turn off modern anti-spam during CheckView test runs. Its two hidden decoy fields move to a random position on every page load, which made tests with position-based selectors fail at random. Real visitors keep the protection.
* hCaptcha: hCaptcha for WordPress is now skipped on the first request of a CheckView test, not only after an earlier test from the same runner IP. Fixes alternating pass/fail on sites using it.
* Gravity Forms: Forms are now found on sites with no feed add-ons and WP_DEBUG_DISPLAY on, where a database error was breaking the response.
* Security: Hardened how CheckView test requests are verified.
* Fix: Pages rendered for a CheckView test are no longer stored by page caches.

= 2.6.0 =
* Security: hCaptcha is only skipped for verified CheckView test requests.
* WooCommerce: When Disable Actions is on, CheckView test checkouts no longer reach MailerLite (MailerLite for WooCommerce): no cart, checkout email, or order sync, including order status changes after the test ends.
* Elementor: Find forms inside a saved template that a page embeds with the Template widget or the [elementor-template] shortcode, including templates nested in templates, and list them against the pages that embed them. Also list a page once per form when the same form appears on it more than once.
* WooCommerce: Hide CheckView testing product from the public store API.
* Formidable: Bypass CleanTalk's spam check during CheckView tests.
* Formidable: Bypass Formidable's other spam checks during CheckView tests, so they no longer fail tests with no sign of the cause.
* Formidable: The User Registration action now follows Disable Actions, so tests no longer create a real user account on each run.
* Formidable: List only forms a visitor can submit. Templates and repeater/embedded child forms are no longer listed, and published forms with a blank status now show up.
* Form discovery: Find forms placed with the block editor or with quoted shortcodes in Formidable, Ninja Forms, Contact Form 7, Forminator and Everest Forms.
* Form discovery: Find Gravity Forms placed with the [gravityforms] shortcode or a single-quoted ID, Ninja Forms placed with the [ninja_forms] shortcode or extra shortcode attributes, and Contact Form 7 forms placed with the legacy [contact-form] shortcode.
* Form discovery: Stop listing another form's pages against a form whose ID is a prefix of it (form 12 no longer picks up pages for form 123). Affects Gravity Forms, Fluent Forms, WS Form, Ninja Forms, Forminator, Everest Forms and Contact Form 7.
* Contact Form 7: A form missing its hash no longer claims every Contact Form 7 page on the site, and is identified by its post ID instead.
* Forminator: Forminator forms now appear in CheckView.
* WP Armour: Unhook WP Armour's honeypot during CheckView tests for Gravity Forms, Fluent Forms, Formidable, Contact Form 7, WPForms and Elementor. The existing spam bypasses could not reach it.
* WooCommerce: Filter the store products list by product type correctly, and stop caching filtered results as the full list.
* Uninstall: Remove CheckView's database tables and options on uninstall. They were left behind before.
* Developer: Plugin functions and constants now use the checkview_/CHECKVIEW_ prefix. For example, CV_TEST_ID is now CHECKVIEW_TEST_ID and TEST_EMAIL is now CHECKVIEW_TEST_EMAIL. Update any custom code that uses the old names.

= 2.5.1 =
* Release the 2.5.0 changes below. 2.5.0 was published with the wrong stable tag, so WordPress.org never offered it to sites.

= 2.5.0 =
* Email: when "allow original recipients" is turned on in CheckView, test notifications go to the form's real recipients as well as the CheckView test inbox. Off by default; nothing changes unless it is enabled.
* Contact Form 7: finish the test after the notification is sent, not before.
* Fluent Forms: CheckView test submissions no longer count against Fluent's 5-per-30-seconds limit, so bursts of tests on one site stop failing with 429. Visitors keep the limit.

= 2.4.3 =
* Stop changing PHP's error reporting level on REST requests. It applied to every REST request on the site, not only CheckView's, and turned deprecation notices on (and warnings off) in the site's PHP error log.
* Logs: Stop writing a "bot check" log line for every request that carries a CheckView test ID but no request signature. Anyone could trigger those by adding the parameter to a URL. One such line is still kept every 10 minutes, so a host that strips the signature header still leaves a trace.

= 2.4.2 =
* Logs: Save any PHP fatal error that happens during a test, so a failed test can be looked into without server log access. Credentials are hidden before the error is sent.
* Logs: Give each site its own hard-to-guess logs folder, since the old shared name was not protected on every server. Existing logs are moved over for you.
* Logs: Keep the site-info request from returning log contents, which could use up too much memory and crash on sites with big logs. Logs are still available on their own.
* Logs: Read only the recent part of each log file, so one busy day cannot make the response huge.
* Forminator: Save each part of a multi-part field (name, address, date, time) on its own, so every part can be checked separately.
* Forminator: Skip add-on actions (Mailchimp, webhooks and the rest) on test submissions, following the test's suppression settings.

= 2.4.1 =
* Elementor: Detect forms placed through a Global Widget and list them against the pages that render them.
* Logs: Clean up old logs (default: 30 day retention).

= 2.4.0 =
* WP 7.1 compatibility: bump "Tested up to" to 7.1.
* Stop loading admin assets from third-party CDNs: bundle SweetAlert2 and the Poppins webfont locally, and drop the unused Bootstrap stylesheet.
* Fix the WooCommerce checkout payment method's text domain so its label is translatable.
* Correct the PHPCS ruleset, which still carried scaffold placeholders and checked against PHP 5.6.
* Form detection performance and accuracy improvements.
* Local development improvements.

= 2.3.3 =
* Formidable: Strengthen test clean up.
* Gravity Forms: Stop 500 errors related to argument count when Zero Spam fires certain filters.
* Improve REST API sub-request handling.

= 2.3.2 =
* Security: fix an authentication bypass in the REST API request filter. Reported by Usama Arshad.

= 2.3.1 =
* PHP 8.4 compatibility: upgrade bundled firebase/php-jwt to 7.1.0 and raise the minimum PHP version to 8.0.
* Correct Elementor watermark capture gating and document proxy IP limitations.
* Query Elementor submissions by the element id Elementor actually stores, and remove the submission's actions-log rows on cleanup.
* Prevent Simple Cloudflare Turnstile's Elementor widget from rendering during tests.
* Reduce the shipped bundle size by removing unused dependencies.

= 2.3.0 =
* Add Elementor Pro Forms support (forms list, test results, upload field file types, save-to-database action).
* Suppress test orders from Shippo shipment sync and fix Mailchimp suppression on WC Blocks checkout.
* Remove deprecated cv_running cookie check.
* Fix bot detection for REST API form submissions (e.g. WS Form).
* Persist test type via plugin-set cookie for deep navigations (Woo checkout, multi-step forms).
* Remove unused test customer creation/management endpoints and related code.
* Remove dead checkview_get_status AJAX endpoint.
* Hide test product from Query Loop blocks (catalog_visibility only applies to WC queries).
* Hide test product from Qi Addons for Elementor product widgets (Product Slider, Product List).
* Fix CHECKVIEW_VERSION constant mismatch.
* Invalidate OPcache on plugin activation and version change to prevent stale bytecode on hosts with validate_timestamps=0.
* Refactor anonymous closures in main plugin file to named functions with docblocks.

= 2.2.1 =
* Remove unnecessary files and binaries.
* Remove hardcoded public bot IPs.
* Defense-in-depth for Woo test gateway availability with additional bot checks.

= 2.2.0 =
* Security: require RS256-signed header for bot detection by default.
* Security: add `is_request_signed()` to `is_bot()`; verifies signature via existing JWT RS256 key with expiry checks.
* Security: add `checkview_require_signed_request` filter to control enforcement (default `true`); log `sig_ok` and mode on each bot check.

= 2.1.0 =
* WP 7.0 compatibility: superglobal hygiene (scope test-credentials to $_GET), header handling alignment.
* Gravity Forms: scope validation bypass to anti-bot failures only; widen anti-bot marker detection; add extension filters via `checkview_anti_bot_field_types`.
* Gravity Forms: explicitly unhook GF reCAPTCHA Add-On v2.x and GF Cloudflare Turnstile Add-On during test runs.
* Gravity Forms: bypass CleanTalk Spam Protect during test submissions via sentinel flag.
* Gravity Forms: redirect notification mail to test inbox under GF 2.10 Background Notifications; handle \n-only line endings in notification headers.
* Harden cv_entry writes across all form helpers: single-source column-limit map, last_error logging, meta_key truncation.
* Skip cv_entry_meta inserts when parent cv_entry insert fails.
* Truncate source_url to 200 chars before cv_entry insert.
* Log wpdb->last_error on cv_used_nonces insert failure.
* Sanitize CRLF and control characters in admin log entries.
* Guard dbDelta callsites against fatal from install-helper.php redeclaration.
* CF7: remove dead meta_key assignment superseded by checkview_truncate_meta_key().

= 2.0.35 =
* Suppress webhooks and Mailchimp pushes on CheckView test orders.
* Fix order cleanup, transient scoping, and webhook suppression across all WooCommerce event types.
* Fix accessing array offset on string value PHP error.
* Wrap WS Form db_delete in try/catch so WP options still delete on error.
* Add defensive backstop for GF 2.7+ honeypot abort path.
* Raise minimum PHP version to 7.4.
* Improved logging.

= 2.0.34 =
* Properly implement disable_actions for WPForms.

= 2.0.33 =
* Fix Ninja Forms reCAPTCHA bypass: non-essential NF actions (reCAPTCHA, webhooks, payment, CRM) are now disabled unconditionally during CheckView tests so `ninja_forms_after_submission` can fire and submissions can be captured.
* Add Gravity Forms reCAPTCHA Add-On (v2.x) bypass via `gform_validation` filter at `PHP_INT_MAX`, registered only when `is_bot()` is true.
* Tighten security on `remove_gravityforms_recaptcha_addon()` — now requires a valid UUIDv4 + test_type instead of a bare `isset()` check.
* Switch `checkview_my_hcap_activate()` from `isset()` to `CheckView::is_bot()` and guard `checkview_get_visitor_ip()` before the bot check to avoid fatals on hCaptcha activation.
* Fix form page dropdown returning Kadence Element (popup/hook) container URLs instead of real display URLs.
* Add `kadence_element` post type to the form-host page exclusion list across all supported form plugins, reusable block recursion, and the WPForms location-meta lookup.
* Fix Contact Form 7 file uploads not being discoverable by CheckView SaaS validation: files are now also stored under the original input name (in addition to the legacy `{name}cv_cf7_file` key) so `assert_form_submitted` correctly verifies CF7 uploads instead of silently passing on broken forms.
* Fix Fluent Forms disable_actions handler stripping the native email feed alongside third-party integrations during CheckView tests, causing `assert_email_received` to time out. The handler now preserves the native `notifications` feed key while still suppressing third-party feeds (slack, mailchimp, webhook, zapier, etc.).
* Fix Gravity Forms async feed integrations (Mailchimp, Webhooks, Zapier, etc.) silently failing on CheckView tests: GF entry deletion is now deferred 15 minutes via `wp_schedule_single_event` so `GF_Background_Process` can re-fetch the entry. Emergency rollback: `define( 'CHECKVIEW_GF_DEFER_ENTRY_DELETE', false )`.
* Fix Fluent Forms Pro async feed integrations (Mailchimp, Webhook, Slack, Zapier, HubSpot, Pipedrive) silently failing on CheckView tests: FF submission deletion is now deferred so `GlobalNotificationHandler`'s queued Action Scheduler feeds can complete. Emergency rollback: `define( 'CHECKVIEW_FF_DEFER_ENTRY_DELETE', false )`.
* Defer Ninja Forms submission deletion as defense-in-depth against future async NF add-ons (current Add-Ons Pack runs Mailchimp/Webhooks before priority 99 and is unaffected). Cron handler is confined to `post_type='nf_sub'` so a poisoned cron event cannot delete unrelated content. Emergency rollback: `define( 'CHECKVIEW_NF_DEFER_ENTRY_DELETE', false )`.
* Wire the `disable_actions` flow-level toggle end-to-end on Contact Form 7 and Ninja Forms — previously CF7 had no support and NF always suppressed regardless of the flag. New CF7 enumerator removes third-party callbacks on `wpcf7_before_send_mail` / `wpcf7_mail_sent` while preserving WPCF7 core, Closures, and CheckView's own callbacks. NF now respects the per-test option instead of suppressing unconditionally.
* Harden the `disable_actions` request-param parser to strict equality (`'true' === $disable_actions`) so the literal string `'false'` is no longer treated as truthy.

= 2.0.32 =
* Fix WP Forms simple name fields.

= 2.0.31 =
* Add Everest Forms support.
* Fix path traversal vulnerability and add missing capability checks.
* Fix bot detection when SaaS omits checkview_test_type param.
* Fix Fluent Forms entry clone failing silently due to swallowed exception.
* Fix Fluent Forms Turnstile bypass failing on AJAX submissions.
* Fix wp_block detection bug.
* Fix EVF reCAPTCHA bypass for both rendering paths.
* Bypass WP Force Login plugin redirect for CheckView bot visits.
* Add per-test scoping for disable_actions, disable_email_receipt, disable_webhooks.
* Use PHP_INT_MAX priority for REST auth bypass to run after theme filters.
* Add diagnostic logging when form entry clone handler fails silently.
* Fix Ninja Forms conditional field values cleared by server-side action processing.
* Fix Formidable Forms name field isset checks and defensive guards.
* Fix multi-step form email delivery via cookie fallback.
* Fix WPForms Simple Name field storing empty value.
* Add sub_fields array guards for Formidable name field cloning.
* Add isset guards for WPForms name field sub-keys.
* Fix CF7 and Forminator email scoping to use per-test option.
* Fix Fluent Forms disable_actions handler returning malformed value instead of empty array.
* Fix !defined() guards on helper functions corrected to !function_exists().
* Sanitize Ninja Forms raw POST field values with sanitize_text_field() before DB insert.

= 2.0.30 =
* Fix Simple Cloudflare Turnstile bypass for WooCommerce block checkout.
* Fix "Invalid UUID" log buildup.

= 2.0.29 =
* Add support for query parameter-based test type detection.
* Disallow caching and bypass WordPress-level authentication for CheckView API endpoints.
* Improve bot detection logging.
* Improve CheckView session logging.
* Fire a new action (`checkview_before_init_current_test`) right before initializing a test.

= 2.0.28 =
* Allow "draft" status when retrieving store products.

= 2.0.27 =
* Add support for Fluent Forms fields: Terms and Conditions, GDPR Acceptance.
* Delay deletion of cloned form results by one day.
* Improved logging for scheduled deletion.

= 2.0.26 =
* Add logging for email submissions and headers across all form helper classes.

= 2.0.25 =
* Add new filter, `checkview_jwt_leeway`, for JWT leeway configuration (in seconds).

= 2.0.24 =
* Confirmed compatibility with WordPress 6.9.

= 2.0.23 =
* Trim ports when detecting IP addresses.

= 2.0.22 =
* Handle CF7 piped value mismatches.

= 2.0.21 =
* Handle errors when setting up logs folder.
* New filter that allows modification of the site URL used in JWT authentication.

= 2.0.20 =
* Only run testing code for requests with newly required cookie.
* Only run relevant test code for the specified test type in the newly required cookie.
* Add check for WS Forms before attempting to run code.
* Better handle page ID retrieval.
* Extract all code from I18n class into a single function.
* Extract all code from Public class into a single function.
* Make helper methods of Woo class static.
* Improve logging.

= 2.0.19 =
* Improve logging.
* Add hooks for disabling WP Forms CAPTCHAs/Turnstiles for tests.
* Disable test-related hooks on API requests.
* Disable Fluent Forms token-based spam prevention for tests.
* Remove Fluent Forms CAPTCHA/Turnstile key swap.
* Disable Fluent Forms CAPTCHAs using newly provided hook.

= 2.0.18 =
* Improve logging when querying for available test results.
* Increase JWT leeway.
* Remove unreachable/unnecessary code.
* Retrieve WooCommerce order IDs via method instead of protected property.

= 2.0.17 =
* Add polyfill for array_find function.

= 2.0.16 =
* Check status of CleanTalk token before attempting API requests.
* Separate transients for CleanTalk Antispam and CleanTalk Spam Firewall IPs.
* Improve validation and handling of data from CleanTalk requests.
* Utilize CleanTalk service ID for requests, greatly reducing CleanTalk API response times.
* Lower CleanTalk API timeout errors.
* Correct record types in CleanTalk POST requests.
* Loosen checks for IPs/domains in CleanTalk responses.
* Improve logging.

= 2.0.15 =
* Fixed an issue where CleanTalk requests were not properly being requested and cached.
* Errored CleanTalk API requests now return an empty array instead of null.

= 2.0.14 =
* Fixed an issue where CleanTalk requests were not properly being requested and cached.

= 2.0.13 =
* Added SaaS IP addresses to the CleanTalk Firewall.
* Removed empty files from the plugin.
* Added CheckView hidden mode.
* Removed conflict with WPML during authentications.
* Added method to delete WooCommerce test orders when cronjobs are disabled.
* Added robustness to the logs.
* Added compatibility check with WordPress 6.8.

= 2.0.12 =
* Added Google reCAPTCHA bypass for reCaptcha Integration for WooCommerce by I13 Web Solution.
* Added Google reCAPTCHA bypass for Google reCaptcha for WooCommerce by KoalaApps.
* Added Cloudflare Turnstile bypass for Enhanced Cloudflare Turnstile for WooCommerce by Press75.
* Whitelisted SaaS IP in WordFence.
* Whitelisted SaaS IP in All in One Security.
* Platform Filter bypass in SolidWP.
* Platform Filter bypass in Defender Pro.
* Fixed CheckView email diversion issues for Formidable Forms and WPForms.
* Suppressed Custom Captcha field for WPForms.
* Added Stripe test mode options for Gravity Forms.

= 2.0.11 =
* Resolved PHP errors related to the undefined wpforms() function.
* Removed IP address check from WooCommerce API-based helper endpoints.
* Corrected automated testing email handling in unit test cases.
* Resolved undefined index error in Formidable Forms by adding compatibility for repeater conditional fields.
* Enhanced formslist endpoint to properly handle empty form lists.

= 2.0.10 =
* Enhanced Cloudflare Turnstile integration with Fluent Forms by leveraging cron to prevent premature deactivation of test keys.
*  Fixed an issue with websites using Fluent Forms who upgraded from Google reCAPTCHA v2 to v3 encountered invalid key errors.

= 2.0.9 =
* **Urgent Bug Fix**: Addressed a critical, but intermittent issue preventing WooCommerce transactional emails from sending during automated test execution. This occurred regardless of whether the tests were directly related to WooCommerce, as long as WooCommerce was active on the site.

= 2.0.8 =   
* Added Recaptcha V2 bypass in FluentForms.  
* Updated the init hook to re-enable Recaptcha V2 and Cloudflare Turnstile after test completion.  
* Added suppression of BCC and CC fields in all forms.  
* Updated IP address check function to adapt to different server settings.    
* Updated log saving and retrieval methods.  
* Added a new endpoint to share helper logs.  
* Added function to delete logs after 7 days.    
* Delayed checkview entry deletion in WS Form.  
* Appended test ID to test emails for SaaS notifications.   
* Resolved warnings in Formidable Forms and GravityForms.  
* Resolved WSF entry deletion issues by delaying entry deletion.  
* Whitelisted SaaS IP addresses in WordFence, All in One Security, SolidWP, and Defender Pro.

= 2.0.7 =
* Updated IP address check function to adapt to different server configurations.

= 2.0.6 = 
* Added fix for WooCommerce order deletion global scope issue.

= 2.0.5 =
* Added Honeypot bypass for FluentForms.
* Resolved CleanTalk fixes.
* Exposed helper logs to SaaS via API endpoint.
* Added Bcc and CC email suppressions FluentForms.
* Added Flamingo Cf7 support.

= 2.0.4 =
* Added nonce table creation function in token verification process.

= 2.0.3 =
* Added upgrade.php dependencies in upgrader hook.
* Updated CF7 hooks priority.

= 2.0.2 =
* Resolved updater hook bug by adding global $wpdb variable.

= 2.0.1 =

* **New Integration**: Added support for WS Form.
* **Updates**:
  * Updated Contact Form 7 (CF7) hooks priority for better compatibility.
* **Stability Improvements**:
  * Enhanced plugin stability by shifting updates to the update hook.
* **Code Quality**:
  * Improved cognitive complexity by restructuring code for better readability and maintainability.
* **Performance Enhancements**:
  * Reduced database queries for faster load times.
  * Added caching mechanisms to enhance performance.
  * Added limit for WooCommerce Products to first 1000 by date modified.
  * Updated form delete endpoint to store results for 7 days.
* **New Features**:
  * Updated CleanTalk whitelisted IP addresses function to accumulate IPs across all sites.
  * Added functionality to enable or disable admin email notifications for all form submissions and WooCommerce orders made by SaaS.

= 2.0.0 =

* Resolved token validation issues (SaaS was bypassing without token for forms list endpoint).

* Resolved IP address validation issues (SaaS was not able to bypass even with valid IP address).

* Added data validations (IP address and test ID validations).

* Added API validations (Added extra layer of security with nonce addition).

* Added SaaS IP address validation.

* Added SaaS nonce token validation in all API endpoints.

* Added SSL checks for all API calls.

* Added new database table for storing used nonces.

* Added cron job to delete expired nonces.

* Added logs for API and internal functions.

* Resolved hCaptcha missing fields error after NinjaForms latest updates.

* Added endpoint to expose version changes for installed plugins.

* Resolved Recaptcha validation error in WPForms.

* Resolved Cloudflare Turnstile validation errors in FluentForms.

* Updated container IP addresses.

= 1.1.22 =
* Added a patch to ensure the Contact Form 7 module loads during AJAX requests.
* Resolved CAPTCHA errors for Contact Form 7.
* Updated the checkview_get_api_ip() function to address CleanTalk and hCaptcha bypass issues for SaaS IP addresses.

= 1.1.21 =
* Added a patch for CleanTalk whitelisting for SaaS IP addresses.
* Added a patch to divert Ninja Forms BCC and CC for admin notifications.
* Updated the priority of the checkview_get_visitor_ip() function definition to resolve the undefined function issue.
* Skipped CleanTalk deactivation function to avoid whitelisting failure. 
* Added cache to store list of whitelisted SaaS IP addresses.

= 1.1.20 =
* Updated endpoint url to retrieve the whitelisted IP's for CheckView SaaS.
* Updated SaaS IP address checks.

= 1.1.19 =
* Added internal logs to track API calls for delete endpoint.
* Resolved Cloudflare Turnstile bypass in WPForms latest updates.
* Added cron to delete CheckView test results after 7 days.

= 1.1.18 =
* Added internal logs to track IP address bypass.
* Updated IP validation checks.
* Added hCaptcha whitelisting for SaaS IP address.
* Added functions to handle parallel sessions for all forms.
* Added functions to handle parallel sessions for WooCommerce.

= 1.1.17 =
* Removed wp_die from IP address validations.
* Added internal logs to track IP address bypass.

= 1.1.16 =
* Added hCaptcha bypass in Ninja Forms.
* Updated SaaS public key address.
* Added wpdb->prepare compatibility across all direct database calls.
* Implemented Content Security Policy to avoid Cross-Site Scripting (XSS) Vulnerability.
* Added validations for SaaS IP addresses.
* Added checks to avoid default product duplications.
* Added auto restore from trash feature for the default product.

= 1.1.15 =
* Added filter for invalid URLs in CF7 and Ninja Forms.
* Added new endpoint to pull additional site info.
* Updated general functions to include CheckView slug to avoid conflicts.
* Added GitHub workflows for all forms (except Gravity Forms) and WooCommerce.
* Added hCaptcha bypass in Ninja Forms.
* Removed admin menu title settings from CheckView settings.
* Added function to bypass Gravity Forms reCaptcha addon.
* Added 2 new constants CHECKVIEW_URI & CHECKVIEW_EMAIL.
* Updated CheckView info email with CHECKVIEW_EMAIL constant.
* Updated php unit test cases with CHECKVIEW_EMAIL constant.
* Updated noindex bot check for CheckView default product to work for all SEO plugins.

= 1.1.14 =
* Added hCaptcha spam bypass in all forms.
* Added Google Recaptcha V3 bypass in Gravity Forms.
* Added hCaptcha spam bypass in WooCommerce checkout.
* Added Google Recaptcha V3 bypass in Ninja Forms (addon based).

= 1.1.13 =
* Added spam check bypass in all forms and WooCommerce.

= 1.1.12 =
* Added Google Recaptcha, hCaptcha, and Cloudflare Turnstile bypass in Gravity Forms.
* Added Google Recaptcha V3 bypass in FluentForms.
* Updated CheckView email address to divert admin notifications across all forms.
* Added Cloudflare Turnstile bypass in WooCommerce checkout.

= 1.1.11 =
* Added compatibility with FluentForms 5.1.19.
* Updated email filter hook for admin email notification of FluentForms.
* Updated email action hook for form submission of FluentForms.

= 1.1.10 =
* Resolved Cloudflare Turnstile bypass error with WPForms.
* Resolved Google Recaptcha bypass error with FluentForms.

= 1.1.9 =
* Added dimensions for Test Product.

= 1.1.8 =
* Resolved token validation issue.

= 1.1.7 =
* Added unit tests.
* Resolved PHP memory limit issue while retrieving orders.
* Updated single order endpoint to accept all requests.

= 1.1.6 =
* Declared compatibility with WooCommerce HPOS.
* Updated plugin's name.
* Updated payment gateway name.

= 1.1.5 =
* Resolved WooCommerce admin emails disabling issues.
* Updated dependencies area.
* Updated default emails sending address for WooCommerce emails to [CheckView](https://checkview.io/).
* Added POST call support to delete order endpoint.
* Added order ID support to delete order endpoint.

= 1.1.4 =
* Re-introduced `registerformtest` endpoint.
* Updated default emails sending address for [CheckView](https://checkview.io/).

= 1.1.3 =
* Removed Cache from `getformresults` endpoint.
* Updated testing product name.
* Added auto cache refresh on plugin's update.

= 1.1.2 =
* Added conditions so WooCommerce Automated Testing feature does not load in the absence of WooCommerce.

= 1.1.1 =
* Added conditions so WooCommerce Automated Testing feature does not load in the absence of WooCommerce.

= 1.1.0 =
* Added WooCommerce Automated Testing feature.
* Shifted WooCommerce Automated Testing functions from `functions.php` to class.
* Updated stock prevention feature.
* Updated default testing product name.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 2.6.13 =
Ninja Forms: the built-in Cloudflare Turnstile and hCaptcha widgets no longer load in the test browser. Visitors see the captcha as before.

= 2.6.12 =
A test email whose recipient is blank or not a valid address is now stopped during a test. Mailers that send through their own service, such as Elastic Email Sender, could deliver it to the site's real recipient.

= 2.6.11 =
Gravity Forms, Fluent Forms and Ninja Forms: test entries are now deleted even on sites where WP-Cron does not run.

= 2.6.10 =
Stape users: with Disable Actions on, a test order no longer reaches your server container through Stape's order webhooks. Its customer is no longer added to Google Ads Customer Match.

= 2.6.9 =
Contact Form 7: its reCAPTCHA and built-in Cloudflare Turnstile no longer load during CheckView tests. Until now an error from Google could stop a test from submitting the form. Your visitors still get both.

= 2.6.8 =
WooCommerce 10.7 or later: CheckView test orders no longer send a "new order" alert to the WooCommerce mobile app.

= 2.6.7 =
ShipStation skips test orders. With Disable Actions on, test orders also stay out of AvaTax, QuickBooks and Kit. Your server no longer reports them to ad platforms via Facebook, Meta Pixel, PixelYourSite or Pinterest. Updating from 2.6.5 or earlier with Stripe? Check Stripe is not in test mode.

= 2.6.6 =
Urgent for WooCommerce stores on Stripe Gateway 11.3.0 or later: a change in that version of the Stripe plugin lets a CheckView checkout test leave Stripe in test mode and stop real payments. Update now and then check that Stripe is not in test mode.

= 2.6.5 =
With Disable Actions on, test orders are no longer sent to webhooks or Mailchimp when another plugin saves them after the test ends.

= 2.6.4 =
Fixes email tests that failed since 2.6.3 on Contact Form 7 forms whose drop-down options carry the recipient address (CF7 pipes, such as "Sales|sales@example.com").

= 2.6.3 =
Email tests now fail when a form's notification has no valid recipient, as the real email would. If a test turns red after this update, check that form's recipient (To) setting.
