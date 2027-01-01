# WordPress Plugins

Small, single-purpose WordPress plugins. Each folder is one plugin.

| Plugin | What it does |
|---|---|
| [Hide Restricted Forums for bbPress](hide-restricted-forums/) | Hides bbPress forums that a person may not open, along with their topics and replies |

## Hide Restricted Forums for bbPress

The [Members](https://wordpress.org/plugins/members/) plugin can limit a [bbPress](https://wordpress.org/plugins/bbpress/) forum to certain roles. It blocks the content, but the forum's name and topic titles can still appear in forum lists, widgets and search. This plugin hides those too.

**Requires:** WordPress 6.5, PHP 8.1, bbPress and Members.

**Install:** copy the `hide-restricted-forums` folder to `wp-content/plugins/`, then activate it on the Plugins page.

**Use:** edit a forum and choose the allowed roles in the Members "Content Permissions" box. There are no settings.

- A forum inside a restricted forum is hidden too, unless it has roles of its own.
- Opening a hidden forum's link without the right role shows a "page not found" error.
- bbPress Keymasters always see every forum.
- The plugin only hides forums. Members does the blocking, so keep it active.

## License

[GPL-2.0-or-later](LICENSE)
