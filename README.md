# UiCore Updates

Shows UiCore Pro theme updates as regular WordPress updates, so they appear in
**Dashboard > Updates** and in site management tools like **Modular DS**, and can
be launched from there. White-label themes are supported.

Out of the box, UiCore Pro updates only show up in the theme's own Updates tab,
so with several sites you have to log into each one and click Update by hand.
This plugin bridges that gap.

> Not an official UiCore plugin. Keep a backup handy, as with any update.

## Features

- Adds the UiCore Pro update to the standard WordPress theme update list, so any
  tool that reads that list can see it and run it.
- Works with white-label themes: the theme keeps its folder and its name.
- After the theme updates, finishes the job within seconds, without waiting for
  WP-Cron or a visitor: installs the UiCore Framework bundled in the new version
  (plus Element Pack and MetForm Pro if they are active), rebuilds the theme
  CSS/JS with a new `settings_version` and clears the caches. It works the same
  whether the update is launched from the WordPress dashboard, a site management
  tool such as Modular DS, WP-CLI or WordPress auto-updates.
- Never writes `http://` URLs of your own domain into the theme CSS. When UiCore
  regenerates it outside HTTPS, it writes the icon font URL with `http://`, the
  browser blocks it and the theme icons show up as empty squares.
- Keeps UiCore Animate and UiCore Blocks working: if UiCore rebuilds its combined
  CSS/JS files from wp-admin or WP-Cron, where those plugins do not load their
  frontend hooks, the entrance script, keyframes and block styles would be left
  out and animated sections would stay invisible. The plugin adds them in any
  context, without duplicates.
- Deletes `uicore-theme-update.zip`, the package that UiCore's updater leaves in
  `wp-content/uploads`.
- Hard-purges the WP Compress cache (including its Cloudflare HTML cache) and the
  LiteSpeed Cache after the update.
- Only acts when UiCore Pro is the active theme, so it is safe to leave installed
  on sites that switch themes.
- Keeps UiCore's internal templates (Theme Builder headers, footers and popups,
  and the brand kit) out of the sitemap and adds `noindex` to them, so Google
  doesn't index them as standalone pages. Works with the WordPress sitemap,
  Yoast SEO and Rank Math.
- Your license token never leaves your site: the update list only holds a
  placeholder, and the real download link is built on your server when the
  update runs.
- Updates itself from this repository's releases.

## Requirements

- UiCore Pro (or a white-label version of it), connected to its license.
- WordPress 6.5 or newer, PHP 7.4 or newer.

## Installation

1. Download `uicore-updates.zip` from the
   [latest release](https://github.com/davidzoque/uicore-updates/releases/latest).
2. In WordPress go to **Plugins > Add New > Upload Plugin**, upload the zip and
   activate it.

That's all: there are no settings. The plugin's row on the Plugins screen shows
the installed theme version, the latest published version and when the last
update ran.

## How it works

1. Every 6 hours it checks the latest UiCore Pro version at
   `https://api.uicore.co/v1/uicore-pro/updates`. If the theme is behind, it adds
   the update to WordPress's theme update list.
2. When the update runs, it downloads the package from UiCore with your site's
   license connection. UiCore delivers the zip already named after your theme,
   white label included.
3. **Safety check:** if the package comes with a different folder name than your
   installed theme, the update is cancelled before WordPress removes the old theme
   folder, so the site is never left without its parent theme.
4. After the update, the plugin keeps a pending marker and, when the request
   that ran the update finishes, calls the site itself with a single-use token
   (a POST to the home page, sent straight to the server so it does not go
   through the CDN). That request installs the plugins bundled in the new theme
   version. When it is done it calls the site once more, now with the new
   framework loaded, to rebuild the theme CSS/JS (`settings_version` changes, so
   browsers fetch the new files), remove the leftover zip and purge the caches.
   Tokens are stored hashed, expire after 10 minutes and work once; anything
   else on that endpoint gets a 403 and does nothing.
5. If the self-call fails, a WP-Cron event 3 minutes later (and the next
   administrator visit to wp-admin) finishes the work in place. It tries at most
   three times and never loops.
6. If the update was launched from UiCore's own Update button, UiCore installs
   the framework and rebuilds by itself, so the plugin only deletes the zip and
   purges the caches about 90 seconds later.
7. Whenever UiCore builds its combined CSS/JS files, in any context, the plugin
   adds the UiCore Animate and UiCore Blocks files if those plugins are active and
   the files are missing, and forces `https://` for your own domain.
8. Every 12 hours, on a regular front-end visit (never on wp-admin, WP-Cron, REST
   or AJAX), it checks that the CSS has no `http://` URLs for your domain, that
   `uicore-global.js` still has the UiCore Animate entrance script and that
   `uicore-global.css` has the UiCore Blocks styles. If not, it rebuilds once
   after the response has been sent, so the visitor never waits. Each problem
   is fixed only once until the file is healthy again.

## Compatibility

Tested with Modular DS, including its safe updates with visual comparison. Since
the plugin uses the standard WordPress update list, other managers such as
MainWP, ManageWP or WP Umbrella should also see the updates, but they have not
been tested yet. Reports are welcome in
[Issues](https://github.com/davidzoque/uicore-updates/issues).

UiCore's own Updates tab keeps working as before.

## Uninstall

Deactivate and delete the plugin. UiCore updates go back to showing only in the
theme's Updates tab.

## For maintainers

To publish a new version, bump `Version:` in the plugin header and
`DOX_UU_VERSION`, commit to `main` and push a `vX.Y.Z` tag. The GitHub workflow
builds `uicore-updates.zip` and `info.json` (the metadata that installed sites
read to find the new version) and attaches both to the release. Releases have no notes on
purpose: some plugins bundle a copy of Plugin Update Checker without Parsedown,
and it crashes when a release has notes.

## Changelog

### 1.1.1

- Improvement: the plugin now updates itself from a static `info.json` file
  attached to each release instead of the GitHub API. Sites read it as a plain
  download from github.com, so on-demand update checks from many sites on one
  server no longer run into GitHub's API rate limit.

### 1.1.0

- New: the whole post-update flow now runs within seconds and in any context
  (dashboard, Modular DS, WP-CLI, auto-updates), through a secured self-call with
  a WP-Cron and wp-admin fallback. The CSS/JS are rebuilt by UiCore itself, so
  `settings_version` changes and browsers load the new files.
- New: UiCore Blocks styles are always included in the global CSS.
- New: `http://` URLs of your own domain are never written into the theme CSS.
- New: hard purge of WP Compress (and its Cloudflare HTML cache) and LiteSpeed
  Cache after the update. The old purge was a soft one.
- New: 12-hour health check also covers UiCore Blocks, runs only on regular
  front-end visits and never makes a visitor wait.
- Fix: UiCore Animate's entrance script and keyframes could be missing from
  `uicore-global.js` / `uicore-global.css` when UiCore rebuilt them from wp-admin
  or WP-Cron, leaving animated sections invisible. They are now always added.
- Fix: the plugin no longer interferes with theme updates when another theme is
  active.
- Fix: a stale update notice no longer lingers after the theme was updated by
  another route.
- Improvement: installation lock is atomic, and Parsedown is loaded only when
  needed.
- The plugin row now shows the result of the last update.

## License

GPL-2.0-or-later.
