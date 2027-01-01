# AGENTS.md

Repository guidance for AI coding agents working in `wordpress-plugins`: small, single-purpose WordPress plugins, one per folder in `plugins/`.

## Verification

The `Plugins` GitHub workflow lints, tests and packages every plugin on pull requests and pushes to `main`. It finds plugins by their headers, so a new plugin needs no workflow changes. Its `All checks passed` job fails if any plugin fails. Before committing, run the same checks:

1. Lint (requires PHP 8.1 or later with the XML extensions, Composer and `jq`):

   ```bash
   composer install
   bin/lint.sh <plugin>
   ```

2. Test on the oldest supported and the latest WordPress (also requires the `mbstring` and `mysqli` extensions, `curl`, `unzip` and a MySQL or MariaDB server):

   ```bash
   bin/test.sh <plugin> min
   bin/test.sh <plugin> latest
   ```

   This deletes the `wptests_` tables in the test database, so never point it at a live one. `bin/test.sh` lists the `DB_*` settings.

3. Package (also requires `zip`). This writes `dist/<plugin>-<version>.zip` without the plugin's `tests` folder or hidden files:

   ```bash
   bin/package.sh <plugin>
   ```

   Zips downloaded from a workflow run are wrapped in a second zip by GitHub. Unzip once before uploading to WordPress.

4. If you changed `bin/`, run `tests/scripts-test.sh`.

5. Check staged changes for whitespace errors, then read the diff for secrets and personal data:

   ```bash
   git diff --cached --check
   git diff --cached
   ```

If you could not run a check, say so.

Never commit tokens, credentials, private keys, personal domains, or public IPs. Use `example.com` in examples.

## Conventions

- The main file is `plugins/<plugin-name>/<plugin-name>.php`, with a standard plugin header and an `ABSPATH` guard. The `Version`, `Requires at least` and `Requires PHP` headers are required.
- Put PHPUnit tests in `plugins/<plugin-name>/tests/*Test.php`. They run in a real WordPress with the plugin and its required plugins active, and are left out of the zip. Every plugin is also tested for clean activation.
- Prefix global functions with the plugin name in snake case, such as `hide_restricted_forums_`.
- Pass values in SQL through `$wpdb->prepare()`. Sanitize input and escape output.
- Check that functions from other plugins exist before calling them, as those plugins may be inactive.
- Keep `README.md` in sync with each plugin's behavior and requirements. When adding a plugin, add it to the table there.
- To release, update `Version` in the plugin header, then push a tag named `<plugin-name>-v<version>`. The workflow publishes the zip as a GitHub release, or as a pre-release if the version has a hyphen, such as `1.2.0-beta`.
