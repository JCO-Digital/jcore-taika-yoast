=== JCORE Taika Yoast ===
Contributors: jcodigital
Tags: jcore
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.2.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lets Taika's AI assistants read and edit Yoast SEO titles, descriptions and social previews on posts and pages.

== Description ==

An add-on for JCORE Taika. It lets the people who edit this site read and change the Yoast SEO settings of posts and pages from an AI assistant, as their own WordPress user and within what their role allows.

Needs JCORE Taika and Yoast SEO. J&Co Digital turns the SEO tools on for your site.

= Features =

* **Read** the SEO title, meta description, focus keyphrase, robots settings, canonical URL, social previews and primary category of posts, pages and other content types Taika works on, along with what search engines actually get and Yoast's SEO and readability ratings.
* **Edit** those settings in drafts. Images for social previews come from the media library.
* **Publish** SEO changes on live content as a separate step that the assistant asks you to confirm.
* **Respects Yoast's settings** – social fields only while Open Graph or X cards are on, and advanced settings (robots, canonical) only for users Yoast allows them for.
* **Safe edits** – a change is refused if someone else changed the post or its SEO settings in the meantime, or has it open in the editor.
* **Automatic updates** – through the J&Co Digital update service.

= External services =

The plugin checks for updates against `https://update.jcore.fi`, operated by J&Co Digital Oy. It sends the plugin slug and the installed version, and the site URL as the request's origin. No visitor or content data is involved.

= Source code =

The readable source of the built assets is published at https://github.com/JCO-Digital/jcore-taika-yoast.

== Installation ==

1. Upload the `jcore-taika-yoast` folder to `/wp-content/plugins/`, or install the zip from the Plugins screen.
2. Activate the plugin.

== Changelog ==

= 0.2.1 (2026-12-17) =

* Fix: plugin - require Yoast SEO to be active

= 0.2.0 =

* Feature: abilities - read and edit Yoast SEO settings through Taika
* Fix: ci - pass Plugin Check's Tested up to and trademark checks
