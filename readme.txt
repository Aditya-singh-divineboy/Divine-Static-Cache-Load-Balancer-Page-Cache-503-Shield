=== Divine Static Cache - Server Load & 503 Shield ===
Contributors: divineboyaditya
Donate link: https://diviniket.in
Tags: page cache, server shield, website speed, core web vitals, 503 error
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fast WordPress page caching to boost speed, Core Web Vitals, PageSpeed scores, and protect your site from 503 errors during traffic spikes.

== Description ==

**Divine Static Cache** makes your WordPress website load faster by saving ready-made copies of your public pages and serving them straight from your server. Instead of running heavy code and database lookups for every visitor, pages open almost instantly—helping improve **PageSpeed Insights**, **Core Web Vitals**, and **SEO**.

= Built to Prevent 503 Errors & Traffic Crashes =

Shared hosting and VPS plans often slow down or show **503 Service Unavailable** errors when many visitors arrive at once. By serving saved HTML pages directly, **Divine Static Cache** lowers CPU and server load and acts as a simple **server shield** that keeps your site online and smooth under heavy traffic.

= Key Features =

* **Instant Page Caching:** Saves public pages as fast static files so repeat visitors get near-instant load times with much lower server usage.
* **Traffic Spike & 503 Error Shield:** Reduces CPU and database pressure to help keep your site from crashing during sudden visitor surges.
* **Better Speed & Core Web Vitals:** Improves Time to First Byte (TTFB), page loading speed, and Google PageSpeed scores with zero complicated setup.
* **Contact Form & Captcha Safe:** Automatically keeps forms (including [Diviniket Forms](https://wordpress.org/plugins/divine-smart-forms/)) and CAPTCHA pages working properly without showing stale or broken submissions.
* **Smart Auto-Clear:** Automatically refreshes cached pages, your homepage, and category archives whenever you publish, update, or delete content.
* **Easy One-Click Controls:** Manage everything from **Settings → Divine Static Cache**, the Plugins screen **Settings** link, or the Admin Bar (**Purge All Cache** / **Purge This Page**).
* **Safe Setup & Clean Removal:** Automatically backs up your `.htaccess` file before adding rules, leaves existing security and redirect settings untouched, and cleans up on deactivation.

= Smart Exclusions (Always Fresh) =

Never caches private or dynamic pages, including:
* Logged-in users and WordPress admin screens
* Form submissions, live requests, and search results
* URLs with custom parameters or preview links
* WooCommerce cart, checkout, and account pages
* 404 error pages, feeds, and password-protected posts

= Connect & Learn More =

* **Developer:** Aditya Singh — [Diviniket.in](https://diviniket.in)
* **WordPress.org Profile:** [divineboyaditya](https://profiles.wordpress.org/divineboyaditya/)
* **LinkedIn:** [Aditya Singh](https://www.linkedin.com/in/devadityadivine)
* **YouTube Tutorials:** [Watch on YouTube](https://www.youtube.com/channel/UCzNLPUtOtWqrg0RpDq9JCMQ)
* **More Free Plugins:** [Diviniket Forms – Drag & Drop Contact Form Builder](https://wordpress.org/plugins/divine-smart-forms/)

== Screenshots ==

1. Simple **Settings → Divine Static Cache** dashboard showing cached page count, cache size, server rule status, one-click purge buttons, and URL purge tool.
2. Quick **Divine Cache** menu in the WordPress Admin Bar to **Purge All Cache** or **Purge This Page** directly from the front end.

== Installation ==

1. Upload the `divine-static-cache-server-load-503-shield` folder to `/wp-content/plugins/`, or upload the ZIP via **Plugins → Add New → Upload Plugin**.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Click the **Settings** link right next to Deactivate (or visit **Settings → Divine Static Cache**) to verify `.htaccess` rules and manage your cache.

== Frequently Asked Questions ==

= How do I verify that Apache is serving static HTML without PHP? =
Open an incognito browser window and inspect the response headers in Developer Tools. The first visit returns `X-Divine-Cache: MISS` (and generates the static HTML file). Reloading returns `X-Divine-Cache: HIT` directly from Apache without PHP execution.

= Will my contact forms and CAPTCHA continue working? =
Yes. `POST` and AJAX form submissions always bypass the cache, localized JavaScript form nonces are hydrated dynamically on cache hits, and pages with active server-side CAPTCHA widgets or hidden nonce inputs are automatically excluded from caching.

= Does it work with existing .htaccess rules (Wordfence, EWWW, redirects)? =
Yes. The plugin backs up your `.htaccess` first and inserts only its own `# BEGIN Divine Static Cache` block cleanly before `# BEGIN WordPress`, leaving existing security, redirect, GZIP, and WebP rules intact.

= Will activating this create duplicate files or exhaust hosting inodes? =
No. Only eligible public HTML pages (1 `index.html` per canonical URL) are cached, and only 1 `.htaccess.divine-cache-backup` file is created. Query-string URLs and 404s are never cached.

== Changelog ==

= 1.0.0 =
* Initial public release.
* Apache mod_rewrite static HTML full-page caching with automatic .htaccess backup and safe rule insertion.
* Dynamic JavaScript nonce hydration for AJAX forms and automatic form/CAPTCHA bypass protection.
* Automatic post, custom post type, archive, and taxonomy cache purging plus Settings and Admin Bar controls.
