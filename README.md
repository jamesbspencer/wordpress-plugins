# WordPress Plugins

Small, single-purpose WordPress plugins. Each folder in `plugins/` is one plugin.

| Plugin | What it does |
|---|---|
| [Hide Restricted Forums for bbPress](plugins/hide-restricted-forums/) | Hides bbPress forums that a person may not open, along with their topics and replies |
| [Members Document Library](plugins/members-document-library/) | A searchable document library whose folders and files follow Members roles |

## Hide Restricted Forums for bbPress

The [Members](https://wordpress.org/plugins/members/) plugin can limit a [bbPress](https://wordpress.org/plugins/bbpress/) forum to certain roles. It blocks the content, but the forum's name and topic titles can still appear in forum lists, widgets and search. This plugin hides those too.

**Requires:** WordPress 6.5, PHP 8.1, bbPress and Members.

**Install:** download the zip from [Releases](https://github.com/jamesbspencer/wordpress-plugins/releases), then upload it under Plugins > Add New Plugin and activate it. If there is no release yet, copy the `plugins/hide-restricted-forums` folder to `wp-content/plugins/` instead.

**Use:** edit a forum and choose the allowed roles in the Members "Content Permissions" box. There are no settings.

- A forum inside a restricted forum is hidden too, unless it has roles of its own. People with one of those roles can find it in search and open its link, but its breadcrumbs still name the forum it is inside. bbPress's main forum list shows only top-level forums.
- Opening a hidden forum's link without the right role shows a "page not found" error.
- bbPress Keymasters always see every forum.
- The plugin only hides forums. Members does the blocking, so keep it active.

## Members Document Library

Administrators add documents. Everyone else can browse, search, preview and download the ones their role allows. Roles come from the [Members](https://wordpress.org/plugins/members/) plugin, and every download is checked.

**Requires:** WordPress 6.5, PHP 8.1 and Members.

**Install:** download the zip from [Releases](https://github.com/jamesbspencer/wordpress-plugins/releases), then upload it under Plugins > Add New Plugin and activate it. If there is no release yet, copy the `plugins/members-document-library` folder to `wp-content/plugins/` instead.

**Use:**

1. Under Documents > Folders, add folders and choose the roles that can see each one. The `folders` layout shows a folder's description, if it has one, under its name.
2. Add documents one at a time, or drop in several files under Documents > Add Many.
3. Put the Document Library block on a page, or use the shortcode:

   ```
   [members_document_library layout="table" folder="board" per_page="20"]
   ```

   | Option | Values | Default |
   |---|---|---|
   | `layout` | `table`, `grid` or `folders` | `table` |
   | `folder` | ID or slug of the folder to start from. A number is read as an ID if a folder has it | all folders |
   | `per_page` | 1 to 100. In `folders`, this is how many each folder shows | 20 |

### Who can see a document

- Roles chosen for the document in the Members "Content Permissions" box are used first. Without any, the roles of its folder are used, then those of the folder above, and so on. With no roles at all, the document is public.
- People without access do not see the document in the library, search, feeds or sitemaps, and its links show a "page not found" error.
- Administrators see every document, and so does any role with the `restrict_content` capability. To let another role manage documents, give it the `manage_document_library` capability in Members. To choose roles for single documents, it also needs `restrict_content`.
- The saved roles still apply if Members is turned off.
- People who may see something inside a folder, but not the folder itself, still see its name. This happens when a document, or a folder inside another, has roles of its own. They do not see the folder's description.
- A document's featured image is an ordinary, public Media Library file. Do not use one that shows anything private.

### Where files are kept

By default, files are kept under random names in `wp-content/uploads/members-document-library/`. Apache blocks direct access to that folder automatically, as long as the site allows `.htaccess` files. **nginx does not**, so use one of these:

- **Keep files outside the public web folder (recommended).** This needs no web server rules. Add this to `wp-config.php`, with a folder that PHP can write to:

  ```php
  define( 'MEMBERS_DOCUMENT_LIBRARY_DIR', '/var/www/private-documents' );
  ```

  If you already have documents, move the files there from the old folder. On a multisite network, each site uses its own folder inside it, such as `site-1`.

- **Or block the default folder.** Add this to the site's `server` block, then reload nginx:

  ```nginx
  location ^~ /wp-content/uploads/members-document-library/ {
      return 404;
  }
  ```

The plugin tests this and shows a warning on the Documents screens if files can be opened directly. An administrator can check again under Tools > Site Health. Otherwise it is checked every 12 hours.

Deleting a document permanently deletes its file. Removing the plugin keeps all documents and files.

## License

[GPL-2.0-or-later](LICENSE)
