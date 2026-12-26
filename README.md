# Divine Static Cache — Server Load & 503 Shield for WordPress

[![WordPress Tested](https://img.shields.io/badge/WordPress-6.0%20--%207.2-2271b1?logo=wordpress&logoColor=white)](https://wordpress.org/plugins/divine-static-cache-server-load-503-shield/)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![Version](https://img.shields.io/badge/Version-1.0.0-00a32a)](https://github.com/Aditya-singh-divineboy/Divine-Static-Cache-Load-Balancer-Page-Cache-503-Shield/releases)
[![License](https://img.shields.io/badge/License-GPLv2%2B-blue.svg)](https://www.gnu.org/licenses/gpl-2.0.html)
[![Developer](https://img.shields.io/badge/Made%20by-Diviniket.in-0ea5e9)](https://diviniket.in)

**A lightweight, zero-config WordPress page cache plugin and server load shield** that serves pre-generated static HTML pages directly from Apache — cutting PHP & MySQL usage, boosting **Core Web Vitals** and **Google PageSpeed Insights** scores, lowering **TTFB**, and helping **prevent 503 Service Unavailable errors** during traffic spikes.

---

## Screenshots

### Settings Dashboard (`Settings → Divine Static Cache`)
![Divine Static Cache WordPress Admin Settings Dashboard](./assets/screenshot-1.png)

### Front-End Admin Bar Quick Purge (`Divine Cache`)
![Divine Cache WordPress Admin Bar Dropdown](./assets/screenshot-2.png)

---

## Problems This Plugin Solves

If your WordPress website suffers from any of these issues, **Divine Static Cache** is built for you:

- **503 Service Unavailable / Resource Limit Reached** errors on shared hosting or VPS
- **High CPU usage**, **RAM spikes**, or **PHP worker exhaustion** during sudden traffic surges
- **Slow WordPress loading speed** and high **Time to First Byte (TTFB)**
- **MySQL / MariaDB database overload** from repeated anonymous page visits
- **Entry process limit (EP) hits** on cPanel, Hostinger, SiteGround, Namecheap, Bluehost, or GoDaddy Apache hosting
- **Low Google PageSpeed Insights & Core Web Vitals** scores (LCP, FCP, TTFB) hurting SEO rankings
- **Heavy, bloated caching plugins** that are complicated to configure or break contact forms & CAPTCHA
- **Website crashing during ads, viral posts, or festival sales traffic spikes**

Instead of booting WordPress, PHP, plugins, and the database for every single visitor, **Divine Static Cache** delivers saved static `.html` pages straight from disk via Apache `.htaccess` — like a lightweight server load balancer and traffic shield built right into your hosting.

---

## Key Features

- **True Static HTML Page Caching:** Serves cached public pages directly from Apache with **zero PHP and zero MySQL queries** on cache hits (`X-Divine-Cache: HIT`).
- **503 Error & Traffic Spike Shield:** Keeps your WordPress site fast and online under heavy visitor load by offloading public GET/HEAD traffic.
- **Core Web Vitals & PageSpeed Booster:** Dramatically lowers TTFB and improves page load speed, user experience, and search engine rankings.
- **Contact Form & CAPTCHA Safe:** Keeps AJAX contact forms (including [**Diviniket Forms – Drag & Drop Contact Form Builder**](https://wordpress.org/plugins/divine-smart-forms/)) working properly with fresh nonces, and automatically bypasses pages containing server-side CAPTCHA widgets.
- **Smart Auto-Purge:** Automatically clears the affected page, homepage, archives, and taxonomy caches whenever you publish, update, or delete content.
- **One-Click Cache Controls:** Purge all cache, sync `.htaccess` rules, or purge any specific URL right from **Settings → Divine Static Cache** or the **Divine Cache** Admin Bar menu.
- **Safe `.htaccess` Backup & Cleanup:** Backs up your existing `.htaccess` before inserting its rules cleanly above `# BEGIN WordPress` without breaking security, redirect, GZIP, or WebP rules. Cleans up automatically on deactivation.
- **Low Inode Footprint:** Stores only one `index.html` per canonical public URL and never caches 404s, search results, or query-string spam (`?utm=...`, `?s=...`).

---

## Smart Cache Exclusions (Always Fresh)

Dynamic and private pages are **never cached**:

- Logged-in WordPress users and `/wp-admin/` screens
- `POST`, `PUT`, `PATCH`, `DELETE`, AJAX, REST API, and cron requests
- Query-string URLs (`?s=`, `?utm_`, `?preview=true`, etc.)
- WooCommerce cart, checkout, and my-account pages
- 404 error pages, search pages, feeds, password-protected posts, and responses setting cookies

---

## How It Works

```text
Visitor Request
      │
      ├── Logged-in / POST / Cart / Query String ──► Normal WordPress (Always Fresh)
      │
      └── Public GET Request
             ├── Cache File Exists ──► Apache serves static HTML directly (X-Divine-Cache: HIT) — Zero PHP!
             └── First Visit       ──► WordPress renders & saves static HTML (X-Divine-Cache: MISS)
```

---

## Installation

### Option 1: Install from GitHub ZIP (Latest Release)
1. Download the plugin ZIP from this repository (**Code → Download ZIP** or the [**Releases**](https://github.com/Aditya-singh-divineboy/Divine-Static-Cache-Load-Balancer-Page-Cache-503-Shield/releases) page).
2. In your WordPress dashboard, go to **Plugins → Add New → Upload Plugin**.
3. Upload the ZIP file and click **Install Now → Activate Plugin**.
4. Visit **Settings → Divine Static Cache** to confirm `.htaccess Rewrite Rules` shows **Active**.

### Option 2: Manual Upload (FTP / File Manager)
1. Upload the `divine-static-cache-server-load-503-shield` folder to `/wp-content/plugins/`.
2. Activate the plugin from **Plugins** in WordPress.
3. Open **Settings → Divine Static Cache** to verify your cache status.

---

## How to Verify Static Caching Is Working

1. Open your website in an **Incognito / Private** browser window.
2. Open Developer Tools (`F12`) → **Network** tab → reload the page.
3. Click the main document request and inspect the **Response Headers**:
   - **First visit:** `X-Divine-Cache: MISS` (generates the static HTML file)
   - **Second visit:** `X-Divine-Cache: HIT` (served directly by Apache without running PHP)

---

## Frequently Asked Questions

**Does this work on shared hosting (cPanel, Hostinger, SiteGround, etc.)?**  
Yes. It is specifically built for Apache-based shared hosting and VPS servers where CPU, RAM, and entry-process limits cause slowdowns or 503 errors.

**Will my contact forms, popups, or CAPTCHA break?**  
No. All `POST` and AJAX form submissions bypass the cache, dynamic form nonces are hydrated automatically, and pages with server-side CAPTCHA widgets are excluded from caching.

**Does it conflict with Wordfence, redirects, or image optimization rules?**  
No. The plugin backs up your existing `.htaccess` file and only adds its own `# BEGIN Divine Static Cache` block cleanly before `# BEGIN WordPress`.

**Will it fill up my hosting inodes?**  
No. Only eligible public canonical URLs are cached (1 `index.html` per page), plus a single `.htaccess.divine-cache-backup` file.

---

## Requirements

- **WordPress:** 6.0 or higher (tested up to 7.2)
- **PHP:** 8.1 or higher
- **Web Server:** Apache with `mod_rewrite` enabled

---

## Developer & Links

- **Developer:** Aditya Singh — [Diviniket.in](https://diviniket.in)
- **WordPress.org Plugin Page:** [Divine Static Cache](https://wordpress.org/plugins/divine-static-cache-server-load-503-shield/)
- **WordPress.org Profile:** [divineboyaditya](https://profiles.wordpress.org/divineboyaditya/)
- **More Free Plugins:** [Diviniket Forms – Drag & Drop Contact Form Builder](https://wordpress.org/plugins/divine-smart-forms/)
- **LinkedIn:** [Aditya Singh](https://www.linkedin.com/in/devadityadivine)
- **YouTube Tutorials:** [Watch on YouTube](https://www.youtube.com/channel/UCzNLPUtOtWqrg0RpDq9JCMQ)

---

## License

This plugin is free and open-source software licensed under the **GPLv2 or later**. See [GPL-2.0](https://www.gnu.org/licenses/gpl-2.0.html) for details.
