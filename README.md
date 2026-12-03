# Mayhob WP Connector

Token-protected, audited REST API that lets your AI agent read and manage a self-hosted WordPress site.

> For experienced WordPress developers. The access token gives full control of the site.

- **Install:** download `mayhob-wp-connector.zip` from the [latest release](https://github.com/Abdoo-mayhob/mayhob-wp-connector/releases/latest) and upload it in wp-admin.
- **Set up:** go to **Tools → Mayhob Connector**, generate a token, then copy the starter prompt into your agent.
- **Docs:** features, security notes, configuration and changelog are in [readme.txt](readme.txt).

## Releasing

1. Bump the version in `mayhob-wp-connector.php` (header and `MAYHOB_VERSION`).
2. In `readme.txt`, bump `Stable tag` and add a changelog entry.
3. Push to `main`. GitHub Actions lints, builds the zip and publishes the release.

A site running from a git checkout of this folder detects updates but will not install them.

## License

[MIT](LICENSE)
