# JCORE Taika Yoast

Lets Taika's AI assistants read and edit Yoast SEO titles, descriptions and social previews on posts and pages.

This file covers the repository and the development workflow. What the plugin does, and how to use it, is in [readme.txt](readme.txt).

## Requirements

- PHP 8.2+
- WordPress 6.9+
- [jcore-taika](https://github.com/JCO-Digital/jcore-taika) 0.6.0+ (declared with `Requires Plugins`)
- Yoast SEO (declared with `Requires Plugins`, and checked again at runtime: the module still reports itself without it, but registers no abilities)
- Node 22+ and [pnpm](https://pnpm.io/)
- [Composer](https://getcomposer.org/) and [WP-CLI](https://wp-cli.org/) (WP-CLI is only needed for the translation targets)

## Getting started

```sh
pnpm install
composer install
```

Then run a throwaway WordPress with the plugin mounted. It expects jcore-taika checked out next to this repository (`../jcore-taika`):

```sh
pnpm playground
```

That serves [WordPress Playground](https://wordpress.org/playground/) on <http://localhost:8840> from `.wp/blueprint.json`, logged in as `admin` / `password`, with jcore-taika, Yoast SEO and Plugin Check installed alongside it.

## Abilities

Registered through jcore-taika's `Registrar` on the `jcore_taika_register` action, under the `jcore-taika-yoast` module, so they get core's guard rails (no MCP Adapter, annotations, `/status` reporting). The module is always reported; its abilities only while Yoast SEO is active. The gateway offers them only after staff enable them for a site.

| Ability | Tool | Kind | Capability |
| --- | --- | --- | --- |
| `jcore-taika-yoast/get-seo` | `get_seo` | read | `edit_post` |
| `jcore-taika-yoast/update-seo` | `update_seo` | write, refuses live posts | `edit_post` |
| `jcore-taika-yoast/publish-seo` | `publish_seo` | destructive, live posts only | `edit_post` + `publish_posts` |

They work on the post types jcore-taika works on (`jcore_taika_post_types`). describe-site gains a `seo` entry per post type (via `jcore_taika_post_type_description`): whether the Yoast metabox is on for it, its title and description templates, whether it is noindex by default and the taxonomies with a primary term.

Settings, and the Yoast meta (`_yoast_wpseo_*`) each maps to:

| Setting | Meta | Value |
| --- | --- | --- |
| `title`, `description` | `title`, `metadesc` | string; Yoast variables allowed; empty = template |
| `focus_keyphrase` | `focuskw` | string |
| `cornerstone` | `is_cornerstone` | boolean |
| `canonical` | `canonical` | URL or empty (advanced) |
| `noindex` | `meta-robots-noindex` | `default` / `noindex` / `index` (advanced) |
| `nofollow` | `meta-robots-nofollow` | boolean (advanced) |
| `robots_advanced` | `meta-robots-adv` | array of `noimageindex`, `noarchive`, `nosnippet` (advanced) |
| `breadcrumb_title` | `bctitle` | string (advanced) |
| `og_title`, `og_description`, `og_image` | `opengraph-*` | strings; image is an attachment ID, 0 = none |
| `twitter_title`, `twitter_description`, `twitter_image` | `twitter-*` | as above |
| `primary_terms` | `primary_<taxonomy>` | taxonomy => term ID the post already has, 0 = none |

Values go through `WPSEO_Meta::set_value()`, so Yoast's own sanitising applies. The advanced settings follow the same gate as the metabox's advanced tab (`disableadvanced_meta` off, or the `wpseo_edit_advanced_metadata` or `wpseo_manage_options` capability, as Yoast checks it). The social settings exist only while Yoast's Open Graph or X card feature is on. get-seo lists what the current user may change under `editable`. Writes to a post type with the Yoast metabox turned off are refused.

get-seo also returns `defaults` (the post type's templates), `resolved` (what Yoast's meta surface outputs: title, description, canonical, robots; missing until Yoast has indexed the post) and `scores` (`linkdex` and `content_score` as good / ok / bad / not analysed). Yoast scores in the editor, so the scores are as of the last save there and Taika's writes don't update them.

Writes need `expected_version` from get-seo: a hash of the post's own version and its SEO settings. Every value is checked before anything is saved. A write then saves the post, which bumps its modified time (so a stale update-post is refused too) and makes Yoast rebuild the indexable and primary terms, and tags the post with the gateway's request ID like core writes do.

Yoast SEO 28.x and later register their own abilities (`yoast-seo/*`). This add-on doesn't use them: it works with older Yoast versions too, and gives the gateway the same draft/live split, version check and editor lock as the other Taika tools.

Each release attaches `taika-tools.json`, generated in Playground with Yoast SEO active by jcore-taika's shared `taika-manifest.yml` workflow (the `manifest` job in `release.yml`), and the gateway reads its tools from there. Locally, `wp jcore-taika manifest jcore-taika-yoast` in Playground prints the same.

Names and schemas are a public contract with the gateway: add fields and bump the ability's schema version, never rename or remove one.

## Scripts

| Command                                  | What it does                                                 |
| ---------------------------------------- | ------------------------------------------------------------ |
| `pnpm check`                             | Everything CI lints: ESLint, Stylelint and PHPCS.            |
| `pnpm lint:js` / `lint:css` / `lint:php` | One linter at a time.                                        |
| `pnpm format`                            | Format `src/` with `wp-scripts format`.                      |
| `composer lint:fix`                      | Fix what PHPCBF can fix.                                     |
| `pnpm i18n`                              | Regenerate the POT, the MO files and the JS translation JSON. |
| `pnpm playground`                        | Serve the plugin in WordPress Playground.                    |

A `Makefile` wraps the same scripts (`make ci` is the entry point the shared publish workflow calls); it is a shim, not a second build system.

## Layout

```
jcore-taika-yoast.php    Plugin header, constants, autoloader, bootstrap
uninstall.php   Nothing to remove: the plugin stores no data of its own
includes/       Classes; Jcore\TaikaYoast\Foo_Bar lives in includes/class-foo-bar.php
languages/      .po sources; .pot, .mo and .json are generated
```

## Releasing

Pushing to `main` runs `.github/workflows/release.yml`:

1. **check** – lint, build, then run Plugin Check against the tree minus `.distignore`. Also runs on pull requests.
2. **release** – [foonver](https://github.com/foonly/foonver) reads the conventional commits since the last tag, bumps the version, syncs it into `jcore-taika-yoast.php`, `readme.txt` and `package.json`, writes the `== Changelog ==` section of `readme.txt` and pushes the tag.
3. **publish** – the reusable workflow in [jcore-update](https://github.com/JCO-Digital/jcore-update) builds the zip, attaches it to a GitHub release, registers the version with `update.jcore.fi`, pushes to the dist repository when `dist_deploy` is `true` and posts to Slack.

Every commit that reaches `main` produces a release, so work on branches and merge through pull requests. Commit messages must follow [Conventional Commits](https://www.conventionalcommits.org/).

`.distignore` is the single list of what does not ship.

Plugin Check installs whatever `Requires Plugins` names with `wp plugin install`, which looks on wordpress.org. JCORE plugins aren't there, so `.wp-env.override.json` maps in `.wp/mu-plugins/jcore-plugin-sources.php`. It answers that lookup for every `jcore-*` slug with the plugin's latest GitHub release (`JCO-Digital/<slug>/releases/latest/download/<slug>.zip`), so `jcore-taika` is installed from its real release zip. That only works while the dependency's repository is public. Neither file ships. It's the override file because the action (v1.1.9) overwrites `.wp-env.json`, while wp-env always layers `.wp-env.override.json` on top and merges its `mappings`.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
