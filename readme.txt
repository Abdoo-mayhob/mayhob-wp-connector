=== Mayhob WP Connector ===
Contributors: abdoomayhob
Tags: ai, rest api, developer tools, site management, automation
Requires at least: 5.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.0
License: MIT
License URI: https://opensource.org/license/mit

Token-protected, audited REST API that lets your AI agent read and manage a self-hosted WordPress site.

== Description ==

Mayhob WP Connector gives an AI coding agent a controlled way to work on your site over HTTPS: files, options, plugins and themes, cron, cache and diagnostics.

It is built for experienced WordPress developers. Anyone holding the access token has root-level control of the site.

= Features =

* One settings screen under **Tools > Mayhob Connector**: token, permissions, IP allowlist and update status.
* English and Arabic, with right-to-left support.
* A ready-to-copy starter prompt that teaches your agent the API and how to ask for the token safely.
* File read, list, write, copy, move and delete, limited to `themes`, `plugins`, `uploads` and `mu-plugins`.
* Database tables and options, with optional raw SQL.
* Plugin and theme lists, update checks, debug log, core file verification.
* WP-Cron, cache and maintenance tools.
* Per-file backups and an audit log.

= Security =

* The API is off until you generate a token. Only a hash of the token is stored.
* HTTPS is required. Plain HTTP works only on `localhost`, `*.test` and `*.local`.
* Ten bad tokens from one IP address lock it out for 15 minutes.
* Raw SQL and `mu-plugins` PHP writes are off by default.
* The API cannot read or change the connector's own settings through its option and SQL endpoints.
* The permission switches limit mistakes. They are **not a sandbox**: file access includes writing PHP into plugins and themes, so treat the token as full control of the site.
* The audit log and backups are protected from the web with `.htaccess` (Apache and LiteSpeed). On nginx, deny access to `wp-content/mayhob-logs/` and `wp-content/mayhob-backups/` in the server config.

= External services =

To check for new versions, the plugin contacts the GitHub API (api.github.com) from wp-admin, WP-Cron and WP-CLI, and downloads updates from GitHub. GitHub receives the usual request data, such as your server's IP address and a user agent containing your WordPress version and site URL. See the [GitHub Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) and [Privacy Statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

= Credits =

By [Abdullatif Al-Mayhob](https://mayhob.com). A security rewrite of the MIT-licensed [wordpress-mcp-server](https://github.com/RaheesAhmed/wordpress-mcp-server) by Rahees Ahmed. Includes [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) by Yahnis Elsts (MIT).

== Installation ==

1. Download `mayhob-wp-connector.zip` from the latest GitHub release.
2. In wp-admin go to **Plugins > Add New > Upload Plugin**, upload the zip and activate it.
3. Go to **Tools > Mayhob Connector** and click **Generate token**. Copy it: it is shown only once.
4. Copy the **Starter prompt** from the same screen into your AI agent and follow what it asks.

= Pinning settings in wp-config.php =

Optional. A constant defined in `wp-config.php` overrides the admin screen and locks that setting.

* `MAYHOB_API_TOKEN`: your own token, 24 characters or more.
* `MAYHOB_ALLOW_RAW_SQL_READ`: raw SQL reads (default off).
* `MAYHOB_ALLOW_RAW_SQL_WRITE`: raw SQL writes (default off).
* `MAYHOB_ALLOW_MUPLUGINS_WRITE`: PHP writes into mu-plugins (default off).
* `MAYHOB_ALLOW_CRON_WRITE`: cron scheduling (default on).
* `MAYHOB_ALLOW_SHORTCODE_EXEC`: shortcode execution (default on).
* `MAYHOB_FULL_ACCESS`: everything above, without the raw SQL WHERE requirement and row cap.
* `MAYHOB_API_ALLOW_IPS`: comma-separated IP allowlist.
* `MAYHOB_UPDATE_TOKEN`: GitHub token used for updates.

== Frequently Asked Questions ==

= Where is the API? =

Under `/wp-json/mayhob/v1/`, or `?rest_route=/mayhob/v1/` on plain permalinks. Send the token in the `X-MAYHOB-Token` header. The starter prompt shows the exact URLs and all endpoints.

= I lost my token. =

Generate a new one. The old one stops working immediately.

= What do the error codes mean? =

* `401`: wrong or missing token.
* `403`: a feature is off, a path is blocked, or HTTPS is required.
* `404`: wrong URL or request method.
* `429`: too many bad tokens. Wait 15 minutes.
* `503`: no token has been generated.

= Are my files backed up? =

Writes and deletes keep a per-file backup in `wp-content/mayhob-backups/` unless the request turns it off. This is not a site backup.

= What happens when I delete the plugin? =

Its settings are removed. Audit logs and file backups stay in `wp-content`.

== Changelog ==

= 1.3.0 =
* New: Arabic translation.
* Simpler permissions: full access ticks and locks every switch.
* Removed the update settings section. A GitHub token can still be set with `MAYHOB_UPDATE_TOKEN` in wp-config.php.

= 1.2.0 =
* New: settings screen under Tools for the token, permissions, IP allowlist and update token.
* New: copiable starter prompt for AI agents.
* New: updates from GitHub releases.
* Security: the token is stored as a hash, and the API cannot read or change the connector settings through its option and SQL endpoints.
* Fix: form values such as `confirm=false` or `createBackup=false` are now treated as false.

= 1.1.2 =
* Allow AVIF, MP4, WebM and web font files.

= 1.1.0 =
* Feature flags, full access switch and status endpoint.
* Separate switches for raw SQL reads and writes.

= 1.0.0 =
* First version.

== Upgrade Notice ==

= 1.3.0 =
Arabic translation and a simpler permissions panel.

= 1.2.0 =
Adds a settings screen. Constants already in wp-config.php keep working and take priority.
