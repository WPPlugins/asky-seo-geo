=== Asky SEO & GEO ===
Contributors: askylabs
Tags: seo, geo, aeo, ai seo, ai search
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

SEO and GEO fixes from Asky, applied with one click: titles, descriptions, alt text, structured data, and server logs for AI crawler visits.

== Description ==

Asky SEO & GEO is the WordPress side of [Asky](https://askylabs.com), the AI search visibility platform. SEO is how your site shows up in search engines; GEO, generative engine optimization, is how it shows up in the answers of ChatGPT, Perplexity, Gemini and Google's AI Mode. Asky measures both, finds what to fix, and this plugin applies the fixes you approve: technical SEO fields, structured data and the server logs that show which AI crawlers visit your site. It adds a small REST API under `/wp-json/asky/v1` that your Asky account calls with the Application Password you already connected. It does nothing on its own: every change starts with a person approving it in Asky.

What it does:

* **Technical SEO fixes.** Writes page titles, meta descriptions and Open Graph text into the fields of your SEO plugin (Yoast SEO, Rank Math or SEOPress) on posts, pages and custom post types, and image alt text where your pages store it (the editor content, Thrive Architect, Elementor, the featured image, the media library, synced patterns). Without an SEO plugin it keeps the values itself and prints the tags. The page cache is cleared after each change (LiteSpeed Cache, WP Rocket, SiteGround Optimizer, W3 Total Cache, WP Super Cache).
* **Structured data.** Registers the `asky_json_ld` post field and prints the JSON-LD block Asky attaches when it publishes a post.
* **Server logs.** On hosts that keep daily access log archives beside the WordPress install (SiteGround), lets Asky read them so AI crawler visits show up in your Asky crawler log reports. Reading is off until Asky switches it on for a connected site, and off again when you disconnect.

How connecting works:

There is no key to paste into the plugin. Asky connects with a WordPress Application Password (WordPress 5.6 or later, HTTPS required), created for an administrator or editor in one of two ways:

* **Approve on your site.** In Asky, under Connections, WordPress, enter your site address. Asky sends you to your own WordPress admin, which asks you to approve Asky, creates the Application Password itself and returns you to Asky. Nothing is copied by hand.
* **Paste an Application Password.** In your WordPress profile, under Application Passwords, create one named for Asky and paste it into the same dialog.

Asky tests the connection before saving it. Either way, the password appears in your WordPress profile and you can revoke it there at any time, which cuts Asky off immediately. The full guide is at https://docs.askylabs.com/connections/wordpress.

How access works:

* Every route needs a signed-in WordPress user, except `install`, which shows only a random id this site made for itself. Reading or writing a post needs edit rights on that exact post. Server logs need an administrator.
* The plugin sends nothing anywhere. It makes no outbound request of its own: Asky calls your site, your site never calls Asky.
* Every part of the plugin can be switched off for a site with a constant in `wp-config.php`: `ASKY_DISABLE_SEO_FIELDS` (titles, descriptions, Open Graph), `ASKY_DISABLE_IMAGE_ALT`, `ASKY_DISABLE_IMAGE_ALT_PATTERNS`, `ASKY_DISABLE_JSON_LD`, `ASKY_DISABLE_LOGS`, or with the `asky_modules` filter. Asky then offers that fix by hand instead.

== External services ==

This plugin is made for use with Asky (https://askylabs.com), a paid service by Asky Labs AB. It only works together with an Asky account that has connected this site with an Application Password. All traffic is inbound: Asky's servers call the plugin's REST routes under `/wp-json/asky/v1`, authenticated by WordPress with that Application Password. What moves, per feature:

* **Connection check** (`status`, `resolve`, `install`). Asky reads the plugin version, which SEO plugin is active, which page caches are present, each language's home address when every language has its own domain (WPML or Polylang), and the post behind a URL. `install` answers anyone with only a random id the plugin made for this site, so Asky can tell that each language domain is the same WordPress without sending your Application Password to it. No content is sent.
* **Technical SEO fixes** (`posts/<id>/seo`, `posts/<id>/images/locate`, `posts/<id>/images/alt`). When a person approves a fix in Asky, Asky sends the new title, description, Open Graph text or alt text for that post, and the plugin answers with the values as stored so Asky can confirm the change. Before writing alt text, the plugin reports where in the post each image is stored and what its alt text is now. Nothing is written without an approval in Asky.
* **Structured data** (the `asky_json_ld` post field over the standard WordPress REST API). When Asky publishes a post it sends the JSON-LD block with it; the plugin prints that block on the post's page. Nothing is sent out.
* **Server logs** (`logs/manifest`, `logs/sources/<id>`, `logs/sources/<id>/page`), only when you enable server logs for this site in Asky. Asky then reads your host's daily access log archives in pages: for each request line, the timestamp, path, query string, method, status, user agent, referrer, client IP address and cache status. Asky uses them to show which AI crawlers visit your site. Nothing is read while the feature is off, and disconnecting the site in Asky switches it off.

By using these features you send the data described above to Asky. Terms: https://askylabs.com/terms-of-service. Privacy policy: https://askylabs.com/privacy-policy.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install the zip through Plugins, Add New, Upload Plugin.
2. Activate it.
3. In Asky, connect this site under Connections, WordPress: enter the site address and approve Asky in your WordPress admin, or paste an Application Password (guide: https://docs.askylabs.com/connections/wordpress). Asky detects the plugin and shows which fixes apply in one click.

== Frequently Asked Questions ==

= Does the plugin change anything by itself? =

No. It only answers requests from Asky, and Asky only sends a change a person approved there.

= Which SEO plugins are supported? =

Yoast SEO, Rank Math and SEOPress for titles, descriptions and Open Graph text. All in One SEO and The SEO Framework are detected but their fields are not written yet; Asky shows those fixes by hand. Without an SEO plugin the plugin keeps the values itself.

= Why not use the SEO plugin's own REST API? =

Yoast exposes its fields on posts only, not on pages or custom post types, and Rank Math's write route is blocked by common firewalls. This plugin writes the same fields server side, after the same capability check WordPress applies in the editor.

= Which hosts support server logs? =

Hosts that keep daily rotated access log archives beside the WordPress install, which today means SiteGround. Elsewhere the plugin reports that no logs are available and Asky offers its other crawler log options.

= Can I turn part of it off? =

Yes. Every part is a module with its own constant for `wp-config.php` (for example `define( 'ASKY_DISABLE_LOGS', true );` or `define( 'ASKY_DISABLE_SEO_FIELDS', true );`), or use the `asky_modules` filter. Asky sees what is off and offers those fixes by hand.

== Changelog ==

= 1.4.2 =
* Sites that serve each language on its own domain (WPML with a domain per language, or Polylang with the language set from different domains): the connection status lists each language's home address, an address on a language's domain finds its post in that language, and a post's canonical may be on its own language's domain (never on another language's). Redirects stay on the main domain.
* A new public route, `install`, answers only a random id the plugin makes once for this site, so Asky can confirm that a language domain is this same site without credentials.

= 1.4.1 =
* A heading level changed in content without block editor markup (a classic post or a Thrive Architect layout) now changes only the heading tag. 1.4.0 also wrote the block editor's level setting there as visible text.

= 1.4.0 =
* Heading levels, link addresses, link words and new section headings in a page's content are changed byte for byte where they are stored (the editor content or Thrive Architect), so the rest of the page stays exactly as it was, for Editors and Authors too. Every change is checked against the page as Asky read it, saved with a revision, and can be undone.
* The connection status says whether the connected account may save any HTML, and an address now finds a post only when it is that post's own address.

= 1.3.1 =
* Rank Math installed but never set up (no account connected and the setup not skipped) prints no titles or descriptions. Asky's changes on such a site now go to the plugin's own fields, which it prints, instead of Rank Math's, which nothing printed. Once Rank Math is set up, Asky writes to Rank Math again; a change made while it was not set up stays in the plugin's own fields, so apply it again then.

= 1.3.0 =
* Site defaults: one setting for every page that lacks the same thing. A self-referencing canonical, a default share image (og:image) and the site's structured data (Organization and WebSite) are added only to pages that print none of their own, so your SEO plugin and theme always win. Needs an Administrator.

= 1.2.0 =
* Viewport: when the theme prints no viewport tag, Asky can add the standard one (width=device-width, initial-scale=1) so pages fit phone screens, and take it out again. Needs an Administrator; block themes, which get the tag from WordPress, are left alone.

= 1.1.0 =
* Canonical address, indexing settings (noindex, nofollow, nosnippet, noimageindex, noarchive) and Open Graph image of a post, written to Yoast SEO, Rank Math or SEOPress, or printed by the plugin when no SEO plugin is active. A canonical can only name an address on the site itself.
* Redirects: a permanent redirect from an address that no longer exists to the page that replaced it. It answers only where WordPress would show a 404, so it never takes over a live page.
* robots.txt: Asky can replace the robots.txt WordPress serves, and hand it back. Needs an Administrator; a robots.txt file in the site root is left alone.

= 1.0.0 =
* First public release in the WordPress plugin directory. Everything below, verified on Yoast SEO, Rank Math and SEOPress.

= 0.5.0 =
* Server logs: read the host's daily access log archives for Asky's crawler log reports.
* Structured data: register the `asky_json_ld` field and print the JSON-LD block on singular pages.
* Modules can be switched off per site.

= 0.4.0 =
* Image alt text in synced patterns, once for every page using them.

= 0.3.0 =
* Image alt text where the page stores the image: editor content, Thrive Architect, Elementor, featured image, media library.

= 0.2.0 =
* Open Graph title and description. Titles and descriptions on sites without an SEO plugin.

= 0.1.0 =
* Titles and meta descriptions in Yoast SEO, Rank Math and SEOPress on every post type.
