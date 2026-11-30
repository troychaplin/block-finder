=== Block Finder ===

Contributors: areziaal
Tags: blocks, gutenberg, search, site editor, patterns
Requires at least: 6.7
Requires PHP: 8.0
Tested up to: 7.2
Stable tag: 2.0.1
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Find any block, anywhere on your site — posts, patterns, templates, template parts, and widgets.

== Description ==

**Ever needed to track down where a specific block is being used?** Block Finder adds a dashboard widget that searches your entire site for any core or custom block. Pick a block, choose where to look, and see every place it appears — along with a count of how many times it's used, how many of those uses are nested inside another block, and a direct link to edit that content.

No more manually opening posts one by one hoping to find the right block. Block Finder does the searching so you don't have to.

= Who is this for? =

**Content editors and site managers** — need to update every post that uses a specific call-to-action block? Wondering which pages are still using a block you're about to change? Block Finder gives you the answer in seconds, with one-click access to edit each result.

**Developers and theme builders** — auditing block usage across templates and template parts in the Site Editor, checking registered patterns, running automated checks from the command line, or letting an AI agent answer "where is this block used?". Block Finder has you covered.

= Features =

**Search your way:**

* Type-ahead block picker, including blocks hidden from the inserter (synced patterns, footnotes, deprecated blocks)
* Type any block name to find blocks from deactivated plugins, or use a wildcard such as `my-plugin/*` to find every block from one plugin
* Search Posts, Patterns, Templates, Template parts, and Widgets at once, or tick just the sources you need
* Filter by post type and post status — include drafts, pending, scheduled, and private content alongside published
* Include indirect uses: when a block sits inside a synced pattern or template part, also list the posts and templates that use it
* Narrow a search to one block style (such as outline buttons) or block variation

**Understand what you find:**

* Results appear in a compact table (or list) built with the same DataViews component as the Site Editor, with a result count, sorting, and paging
* See how many times a block appears in each piece of content, and how many of those uses are nested inside another block
* Turn on the Location column to see where the block sits, such as "Group › Columns › Column"

**Find blocks from the editor:**

* Select any block and choose "Find other uses of this block" from its More menu, or use the command palette
* Selecting a variation, such as a YouTube embed, finds other YouTube embeds rather than every embed
* Results open in place, and links open in a new tab so you keep your spot

**Act on results quickly:**

* Edit and View actions open any result straight in the block editor or Site Editor
* Export all results to CSV for audits and reports
* Results only include content you are allowed to edit

= For Developers and Theme Builders =

**WP-CLI** — run `wp block-finder search <block>` from the command line. Accepts a block name or a namespace wildcard (`my-plugin/*`), and supports `--post-type`, `--post-status`, `--sources`, `--style`, `--variation`, `--attr`, `--follow-references`, and `--format=table|json|csv|count|ids`. Use `--format=count` in CI pipelines or `--format=csv` for export and audit reports.

**Template and template part search** — find blocks inside Site Editor templates on any block theme. Both file-based and database-stored templates are included.

**Pattern search** — covers user-saved synced patterns and every pattern registered by your theme or plugins via `WP_Block_Patterns_Registry`, not just the ones saved to the database.

**Abilities API** — on WordPress 6.9 and later, Block Finder registers a read-only `block-finder/find-block-usage` ability. AI agents connected through the WordPress MCP adapter, and any plugin using the Abilities API, can ask where a block is used and get the same results as the dashboard, limited to content the user can edit.

**Developer hooks** — extend or modify search behaviour without touching plugin code:

* `block_finder_sources` — add or remove sources before the search runs
* `block_finder_results` — modify the assembled result set before it is returned

**REST API** — `GET /wp-json/block-finder/v2/usage?block=core/heading` returns JSON results with standard `X-WP-Total` / `X-WP-TotalPages` headers, and supports `sources`, `post_type`, `post_status`, `style`, `variation`, `attributes`, `follow_references`, `nested`, `search`, `orderby`, `order`, `page`, `per_page`, and `_fields`. Requires the `edit_posts` capability; results only include content the current user can edit.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install directly from the WordPress plugin directory.
2. Activate the plugin from the **Plugins** page.
3. Visit your WordPress **Dashboard** and find the **Block Finder** widget.

== Frequently Asked Questions ==

= How do I search for a block? =

From the editor, select a block and choose "Find other uses of this block" from its More menu. From anywhere in wp-admin, open the command palette and run "Find block usage". Or open the WordPress dashboard and find the Block Finder widget. Start typing the name of a block and pick it from the list, choose where to search and which post statuses to include, then select Find Block. If the block has styles or variations, Block style and Block variation menus appear under the block picker.

= Can I find blocks from a plugin I've deactivated? =

Yes. Type the block's full name, such as `my-plugin/testimonial`, and choose "Search for". To find every block from one plugin, type `my-plugin/*`.

= Does it find blocks inside synced patterns? =

Tick "Include indirect uses" under "Search in" to also find posts and templates that show the block through a synced pattern or template part. Results say where the block came from, such as "in synced pattern “Footer CTA”". Blocks inside theme or plugin patterns are always found. Synced patterns themselves can also be searched directly with the Patterns source.

= Can I find a specific kind of block, like outline buttons or YouTube embeds? =

Yes. When the block you pick has styles or server-registered variations, Block style and Block variation menus appear under the block picker. Many core variations, such as embed providers, only exist in the editor: select one in the editor and choose "Find other uses of this block" to search for that variation. You can also use the REST API (`attributes[providerNameSlug]=youtube`) or WP-CLI (`--attr=providerNameSlug=youtube`).

= Which sources can I search? =

* **Posts** — all public post types that support the block editor
* **Patterns** — user-saved synced patterns plus any registered by your theme or plugins
* **Templates** and **Template parts** — Site Editor content; only available on block themes, to users who can edit the theme
* **Widgets** — block widgets in your widget areas; only available on classic themes, to users who can edit the theme

By default the widget searches published posts. Tick more sources and statuses to search more.

= What does "nested" mean? =

A nested block sits inside another block — a Paragraph inside a Group, or a Button inside a Cover. Block Finder shows you the total usage count and how many are nested, so you know whether a block appears standalone or embedded inside another.

= Can I search from the command line? =

Yes. With WP-CLI installed, run `wp block-finder search <block-name>` for a quick table output. Use `--format=count` for CI checks or `--format=csv` for audit exports. Run `wp block-finder search --help` for all available options.

= Does it work with custom post types? =

Yes. Any public post type that supports the block editor is automatically included.

= Does it work with classic themes? =

Yes. Post, pattern, and custom post type searches work on any theme, and classic themes can also search block widgets. Template and template part search requires a block theme because those only exist in the Site Editor.

= How do I uninstall? =

Deactivate and delete the plugin from the Plugins page. All cached search data is removed from the database automatically on uninstall.

== Screenshots ==

1. Block Finder dashboard widget ready to search various content types.
2. Type ahead helps you easily find blocks in a list.
3. Search results for published posts containing the Paragraph block.
4. Search results for the Group block in templates and template parts.

== Changelog ==

View the full [changelog](https://github.com/troychaplin/block-finder/blob/main/CHANGELOG.md) on GitHub.

== Upgrade Notice ==

= 2.0.1 =
Fixes a fatal error after updating to 2.0.0. Update immediately if you installed 2.0.0.

= 2.0.0 =
Requires WordPress 6.7 or later. The v1 REST endpoint (`block-finder/v1/search`) has been removed; integrations should use `block-finder/v2/usage`.
