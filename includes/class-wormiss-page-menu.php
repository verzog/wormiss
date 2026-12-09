<?php
// This file is part of Wormiss, an iMIS bridge for WordPress.
//
// Wormiss is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Wormiss is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Wormiss.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Build a WordPress navigation menu from the imported iMIS pages.
 *
 * @package    wormiss
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a WordPress navigation menu in step with the imported iMIS site tree.
 *
 * When the page import finishes a run it is given the navigation items in tree order and, if the
 * feature is on, builds a menu with one entry per imported, published page, nested under its parent
 * as in iMIS and in the same order.
 *
 * Which kind of menu depends on the active theme. A classic theme gets a classic navigation menu
 * (named in the settings): items pointing at imported pages are kept in step and stale ones removed,
 * while any item an editor adds by hand is left alone; an editor assigns it to a theme location once
 * under Appearance > Menus. A block theme has no menu locations, so instead a Navigation (a
 * wp_navigation post, named the same) is built and fully managed; an editor points the theme's
 * Navigation block at it once in the Site Editor, and it then stays in step on its own. Nothing is
 * built or removed when the feature is off.
 */
class Wormiss_Page_Menu {

	/** On a nav menu item: marks it as one this import manages. */
	const ITEM_FLAG = '_wormiss_page_menu';

	/** On a wp_navigation post: marks the block-theme Navigation this import manages. */
	const NAV_FLAG = '_wormiss_page_nav';

	/** On a per-root Navigation: the site RootHierarchyKey it is built from ("none" for ungrouped pages). */
	const NAV_ROOT_FLAG = '_wormiss_page_nav_root';

	/** The default menu name, used when the setting is blank. */
	const DEFAULT_NAME = 'iMIS site';

	/** Cron hook that works a batch of the menu build. */
	const HOOK = 'wormiss_page_menu';

	/** Option holding the running build (its keys, how far it has got, and the items so far). */
	const JOB_OPTION = 'wormiss_page_menu_job';

	/** Menu items placed per batch. */
	const BATCH = 50;

	/** Seconds a batch works for. */
	const SECONDS = 15;

	/** Seconds between batches. */
	const BATCH_GAP = MINUTE_IN_SECONDS;

	/**
	 * Hook in (the cron batch and a resume check).
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::HOOK, [ __CLASS__, 'run' ] );
		add_action( 'init', [ __CLASS__, 'maybe_resume' ] );
	}

	/**
	 * Whether building the menu is turned on.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return (bool) Wormiss_Settings::get( 'page_import_menu' );
	}

	/**
	 * The menu's name (the setting, or the default when blank).
	 *
	 * @return string
	 */
	public static function menu_name(): string {
		$name = trim( (string) Wormiss_Settings::get( 'page_import_menu_name' ) );
		return '' !== $name ? $name : self::DEFAULT_NAME;
	}

	/**
	 * Whether to build a separate Navigation for each iMIS site root rather than one combined menu.
	 * Only on a block theme (classic themes keep the single combined menu).
	 *
	 * @return bool
	 */
	public static function per_root(): bool {
		return self::enabled()
			&& (bool) Wormiss_Settings::get( 'page_import_menu_per_root' )
			&& self::is_block_theme();
	}

	/**
	 * Menu items placed per batch (filterable, chiefly for tests).
	 *
	 * @return int
	 */
	public static function batch(): int {
		return max( 1, (int) apply_filters( 'wormiss_page_menu_batch', self::BATCH ) );
	}

	/**
	 * Queue a build of the menu from the imported pages, in tree order. The build then runs in the
	 * background, in batches, so a large tree cannot exhaust one request (and cannot hold up the
	 * import that queued it). Nothing is queued when the feature is off or there is nothing to build.
	 *
	 * @param string[] $ordered_keys Imported navigation items' hierarchy keys, in tree order.
	 * @return void
	 */
	public static function schedule( array $ordered_keys ): void {
		if ( ! self::enabled() ) {
			return;
		}
		$keys = array_values( array_unique( array_map( 'strval', $ordered_keys ) ) );
		if ( ! $keys ) {
			// Never wipe the menu from an empty list (e.g. a query that returned nothing this run).
			return;
		}
		update_option(
			self::JOB_OPTION,
			[
				'keys'  => $keys,
				'pos'   => 0,
				'items' => [],
			],
			false
		);
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::HOOK );
		}
	}

	/**
	 * Reschedule a build whose continuation was lost (e.g. the plugin was deactivated between batches).
	 *
	 * @return void
	 */
	public static function maybe_resume(): void {
		if ( self::enabled() && is_array( get_option( self::JOB_OPTION ) ) && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + self::BATCH_GAP, self::HOOK );
		}
	}

	/**
	 * The running build, or null.
	 *
	 * @return array|null
	 */
	public static function job(): ?array {
		$job = get_option( self::JOB_OPTION );
		return is_array( $job ) ? $job : null;
	}

	/**
	 * Work through a batch of the queued build: place or update each page's menu item in tree order,
	 * then reschedule. When the last item is placed, nest them and remove items for pages that have
	 * left the tree. Safe to resume: items placed in an earlier batch are reused, not duplicated.
	 *
	 * @return void
	 */
	public static function run(): void {
		$job = self::job();
		if ( ! $job ) {
			return;
		}
		if ( ! self::enabled() ) {
			self::finish();
			return;
		}
		if ( self::is_block_theme() ) {
			// A block theme has no classic menu locations: build a Navigation (wp_navigation) post the
			// theme's Navigation block can use. Block markup is cheap to build, so it is done in one pass.
			self::build_block_nav( array_map( 'strval', (array) ( $job['keys'] ?? [] ) ) );
			self::finish();
			return;
		}
		$menu = self::menu();
		if ( ! $menu instanceof WP_Term ) {
			self::finish();
			return;
		}
		// wp_update_nav_menu_item() lives in the admin includes; the build runs in the background.
		require_once ABSPATH . 'wp-admin/includes/nav-menu.php';

		Wormiss_Batch::start( self::SECONDS );
		$managed   = self::managed_items( $menu->term_id );
		$keys      = array_map( 'strval', (array) ( $job['keys'] ?? [] ) );
		$pos       = (int) ( $job['pos'] ?? 0 );
		$items     = is_array( $job['items'] ?? null ) ? $job['items'] : [];
		$total     = count( $keys );
		$batch     = self::batch();
		$processed = 0;
		while ( $pos < $total && $processed < $batch && ! Wormiss_Batch::out_of_time() ) {
			$hkey = $keys[ $pos ];
			++$pos;
			++$processed;
			$page = Wormiss_Page_Import::post_for( $hkey );
			// Only published pages go in the menu; a draft (not yet published) would 404 for visitors.
			if ( ! $page || 'publish' !== get_post_status( $page ) ) {
				continue;
			}
			$existing = (int) ( $items[ $hkey ] ?? ( $managed['by_page'][ $page ] ?? 0 ) );
			$item_id  = wp_update_nav_menu_item(
				$menu->term_id,
				$existing,
				[
					'menu-item-object-id' => $page,
					'menu-item-object'    => 'page',
					'menu-item-type'      => 'post_type',
					'menu-item-status'    => 'publish',
					'menu-item-title'     => get_the_title( $page ),
					'menu-item-position'  => $pos,
				]
			);
			if ( is_wp_error( $item_id ) || ! $item_id ) {
				continue;
			}
			$item_id = (int) $item_id;
			update_post_meta( $item_id, self::ITEM_FLAG, 1 );
			$items[ $hkey ] = $item_id;
		}
		$job['pos']   = $pos;
		$job['items'] = $items;
		if ( $pos < $total ) {
			update_option( self::JOB_OPTION, $job, false );
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_single_event( time() + self::BATCH_GAP, self::HOOK );
			}
			return;
		}
		self::nest_and_prune( $menu->term_id, $items );
		self::finish();
	}

	/**
	 * Clear the running build.
	 *
	 * @return void
	 */
	private static function finish(): void {
		delete_option( self::JOB_OPTION );
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Nest each placed item under its parent's item (from the page's stored parent key), then remove
	 * items this import made for pages no longer in the tree.
	 *
	 * @param int   $menu_id Menu term ID.
	 * @param array $items   Hierarchy key => menu item ID (placed this build).
	 * @return void
	 */
	private static function nest_and_prune( int $menu_id, array $items ): void {
		foreach ( $items as $hkey => $item_id ) {
			$page        = Wormiss_Page_Import::post_for( (string) $hkey );
			$parent_key  = $page ? (string) get_post_meta( $page, Wormiss_Page_Import::META_PARENT, true ) : '';
			$parent_item = ( '' !== $parent_key && isset( $items[ $parent_key ] ) ) ? (int) $items[ $parent_key ] : 0;
			// This is the field wp_update_nav_menu_item() itself writes for the parent item.
			update_post_meta( (int) $item_id, '_menu_item_menu_item_parent', (string) $parent_item );
		}
		$kept = array_map( 'intval', array_values( $items ) );
		foreach ( self::managed_items( $menu_id )['ids'] as $item_id ) {
			if ( ! in_array( (int) $item_id, $kept, true ) ) {
				wp_delete_post( (int) $item_id, true );
			}
		}
	}

	/**
	 * The menu items this import manages: their IDs, and a page ID => item ID map for reuse.
	 *
	 * @param int $menu_id Menu term ID.
	 * @return array {ids: int[], by_page: array<int,int>}
	 */
	private static function managed_items( int $menu_id ): array {
		$ids     = [];
		$by_page = [];
		$items   = wp_get_nav_menu_items( $menu_id );
		foreach ( is_array( $items ) ? $items : [] as $item ) {
			if ( ! get_post_meta( $item->ID, self::ITEM_FLAG, true ) ) {
				continue; // Left alone: added to this menu by hand, not by the import.
			}
			$ids[] = (int) $item->ID;
			if ( 'page' === $item->object ) {
				$by_page[ (int) $item->object_id ] = (int) $item->ID;
			}
		}
		return [
			'ids'     => $ids,
			'by_page' => $by_page,
		];
	}

	/**
	 * Whether a block Navigation (wp_navigation post) is built rather than a classic menu: true for a
	 * block theme. Filterable, so a site (or a test) can force either kind.
	 *
	 * @return bool
	 */
	public static function is_block_theme(): bool {
		$block = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
		/**
		 * Whether the imported-pages menu is built as a block Navigation (a wp_navigation post) instead
		 * of a classic navigation menu. Defaults to whether the active theme is a block theme.
		 *
		 * @param bool $block Build a block Navigation.
		 */
		return (bool) apply_filters( 'wormiss_page_import_block_nav', $block );
	}

	/**
	 * Build (or update) the block-theme Navigation from the imported pages: a wp_navigation post whose
	 * content is navigation-link and navigation-submenu blocks for each published imported page, nested
	 * under its parent and in the given order.
	 *
	 * @param string[] $keys Imported navigation items' hierarchy keys, in tree order.
	 * @return void
	 */
	private static function build_block_nav( array $keys ): void {
		if ( ! $keys ) {
			// No navigation items at all (schedule() already guards this); leave any Navigation alone.
			return;
		}
		$pages = [];
		$order = [];
		foreach ( $keys as $hkey ) {
			$page = Wormiss_Page_Import::post_for( $hkey );
			// Only published pages go in the menu; a draft would 404 for visitors.
			if ( $page && 'publish' === get_post_status( $page ) ) {
				$pages[ $hkey ] = (int) $page;
				$order[]        = $hkey;
			}
		}
		if ( self::per_root() ) {
			self::build_per_root_navs( $order, $pages );
			return;
		}
		$markup = self::render_tree( $order, $pages );
		// When the items were read but none are published, clear the managed Navigation so it never
		// shows links to pages that have left the tree (as the classic path prunes them); but do not
		// create an empty Navigation where none exists.
		if ( '' === $markup && ! self::block_nav_post() ) {
			return;
		}
		self::save_block_nav( $markup );
	}

	/**
	 * Render a flat, ordered list of pages as nested navigation block markup, using each page's stored
	 * parent to nest it (only within the given set).
	 *
	 * @param string[]          $order Hierarchy keys in tree order (published pages only).
	 * @param array<string,int> $pages Hierarchy key => page ID.
	 * @return string
	 */
	private static function render_tree( array $order, array $pages ): string {
		$children = [];
		$roots    = [];
		foreach ( $order as $hkey ) {
			$parent_key = (string) get_post_meta( $pages[ $hkey ], Wormiss_Page_Import::META_PARENT, true );
			if ( '' !== $parent_key && isset( $pages[ $parent_key ] ) && $parent_key !== $hkey ) {
				$children[ $parent_key ][] = $hkey;
			} else {
				$roots[] = $hkey;
			}
		}
		return self::render_block_items( $roots, $children, $pages );
	}

	/**
	 * Build (or update) one Navigation per iMIS site root: group the published pages by their stored
	 * RootHierarchyKey and render each group as its own wp_navigation, nested within that group. Each
	 * Navigation is matched to its root by meta, so renaming it in the editor does not break the sync.
	 *
	 * @param string[]          $order Hierarchy keys in tree order (published pages only).
	 * @param array<string,int> $pages Hierarchy key => page ID.
	 * @return void
	 */
	private static function build_per_root_navs( array $order, array $pages ): void {
		$groups = [];
		foreach ( $order as $hkey ) {
			$root              = (string) get_post_meta( $pages[ $hkey ], Wormiss_Page_Import::META_ROOT, true );
			$groups[ $root ][] = $hkey;
		}
		$built = [];
		foreach ( $groups as $root => $group_keys ) {
			if ( '' === (string) $root ) {
				continue; // Pages with no root fall back to the single combined menu, handled below.
			}
			// Render within a page map limited to this root's pages, so a parent that belongs to another
			// root is treated as absent (the page becomes a top-level entry here rather than vanishing).
			$group_pages = array_intersect_key( $pages, array_flip( $group_keys ) );
			$markup      = self::render_tree( $group_keys, $group_pages );
			self::save_root_nav( (string) $root, $markup, $group_keys, $group_pages );
			$built[] = (string) $root;
		}
		// Pages with no site root (e.g. the query has no RootHierarchyKey column) keep the single
		// combined menu, exactly as without the per-root option; clear it when there are none this run.
		if ( ! empty( $groups[''] ) ) {
			$combined_pages = array_intersect_key( $pages, array_flip( $groups[''] ) );
			$markup         = self::render_tree( $groups[''], $combined_pages );
			if ( '' !== $markup || self::block_nav_post() ) {
				self::save_block_nav( $markup );
			}
		} elseif ( self::block_nav_post() ) {
			self::save_block_nav( '' );
		}
		// A root that lost its last published page drops out of the groups above, so empty its managed
		// Navigation here rather than leaving stale links (including links to pages that now 404).
		self::clear_absent_root_navs( $built );
	}

	/**
	 * Reconcile each per-root Navigation this import manages whose root got no published pages this run
	 * (its root key is not in the built list). By default such a stale menu is trashed, so it leaves the
	 * site's Navigation list; the wormiss_page_menu_trash_stale filter can instead keep it but empty it,
	 * for a site whose header still references it. Trashing is recoverable from Trash.
	 *
	 * @param string[] $built The root keys built this run.
	 * @return void
	 */
	private static function clear_absent_root_navs( array $built ): void {
		// phpcs:disable WordPress.DB.SlowDBQuery -- One reconcile, once per completed import.
		$navs = get_posts(
			[
				'post_type'        => 'wp_navigation',
				'post_status'      => [ 'publish', 'draft', 'pending', 'private' ],
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_key'         => self::NAV_ROOT_FLAG,
			]
		);
		// phpcs:enable
		/**
		 * Whether a per-root Navigation whose root got no published pages this run is trashed (true, the
		 * default) or kept but emptied (false). Keep it if a header links to the menu by its ID.
		 *
		 * @param bool $trash Trash a stale per-root Navigation.
		 */
		$trash = (bool) apply_filters( 'wormiss_page_menu_trash_stale', true );
		foreach ( $navs as $id ) {
			$id   = (int) $id;
			$flag = (string) get_post_meta( $id, self::NAV_ROOT_FLAG, true );
			if ( '' === $flag || in_array( $flag, $built, true ) ) {
				continue;
			}
			if ( $trash ) {
				wp_trash_post( $id );
			} elseif ( '' !== (string) get_post( $id )->post_content ) {
				wp_update_post(
					wp_slash(
						[
							'ID'           => $id,
							'post_content' => '',
						]
					)
				);
			}
		}
	}

	/**
	 * Store one site root's Navigation: update the existing one for this root (folding in any accidental
	 * duplicate, keeping a real name but healing a placeholder one) or make it, named after the root's
	 * first real top-level page. Never creates an empty one. The root is always non-empty here (ungrouped
	 * pages keep the combined menu, handled by the caller).
	 *
	 * @param string            $root       The site RootHierarchyKey (non-empty).
	 * @param string            $markup     Navigation block markup for this root.
	 * @param string[]          $group_keys The root's hierarchy keys, in order.
	 * @param array<string,int> $pages      Hierarchy key => page ID.
	 * @return void
	 */
	private static function save_root_nav( string $root, string $markup, array $group_keys, array $pages ): void {
		$flag     = $root;
		$managed  = self::block_navs_for_root( $flag );
		$existing = $managed ? (int) array_shift( $managed ) : 0;
		// Fold any accidental duplicates for this root (e.g. made before a match was recorded) into the
		// one we keep, so a re-run never leaves two menus for the same section. Honour the same opt-out
		// as a stale menu (wormiss_page_menu_trash_stale): when trashing is off, empty the duplicate but
		// keep the post, so a header still referencing it resolves to an empty menu, not a dead reference.
		if ( $managed ) {
			$trash = (bool) apply_filters( 'wormiss_page_menu_trash_stale', true );
			foreach ( $managed as $dupe ) {
				if ( $trash ) {
					wp_trash_post( (int) $dupe );
				} else {
					wp_update_post(
						wp_slash(
							[
								'ID'           => (int) $dupe,
								'post_content' => '',
							]
						)
					);
				}
			}
		}
		if ( '' === trim( $markup ) && ! $existing ) {
			return;
		}
		$data = [
			'post_type'    => 'wp_navigation',
			'post_status'  => 'publish',
			'post_content' => trim( $markup ),
		];
		if ( $existing ) {
			$data['ID'] = $existing;
			// Refresh a placeholder name ("~") an earlier run left behind, but keep a real name (an
			// editor's rename, or a good name set before).
			if ( self::is_blank_name( (string) get_the_title( $existing ) ) ) {
				$data['post_title'] = self::root_menu_name( $root, $group_keys, $pages );
			}
			wp_update_post( wp_slash( $data ) );
			return;
		}
		$data['post_title'] = self::root_menu_name( $root, $group_keys, $pages );
		$id                 = wp_insert_post( wp_slash( $data ), true );
		if ( ! is_wp_error( $id ) && $id ) {
			update_post_meta( (int) $id, self::NAV_ROOT_FLAG, $flag );
		}
	}

	/**
	 * The name for a site root's Navigation: the title of its first top-level page, falling back to the
	 * configured menu name plus a short key. Filterable so a site can set its own names.
	 *
	 * @param string            $root       The site RootHierarchyKey.
	 * @param string[]          $group_keys The root's hierarchy keys, in order.
	 * @param array<string,int> $pages      Hierarchy key => page ID.
	 * @return string
	 */
	private static function root_menu_name( string $root, array $group_keys, array $pages ): string {
		// Name the menu after the root's first top-level page that has a real title, skipping iMIS root
		// placeholders (a node titled "~", or punctuation only) that would otherwise name a menu "~".
		$top = 0;
		foreach ( $group_keys as $hkey ) {
			$parent_key = (string) get_post_meta( $pages[ $hkey ], Wormiss_Page_Import::META_PARENT, true );
			if ( '' !== $parent_key && isset( $pages[ $parent_key ] ) ) {
				continue;
			}
			if ( ! self::is_blank_name( (string) get_the_title( (int) $pages[ $hkey ] ) ) ) {
				$top = (int) $pages[ $hkey ];
				break;
			}
		}
		$name = $top ? trim( wp_strip_all_tags( (string) get_the_title( $top ) ) ) : '';
		if ( self::is_blank_name( $name ) ) {
			$name = self::menu_name() . ( '' !== $root ? ' ' . substr( $root, 0, 8 ) : '' );
		}
		/**
		 * The name of the Navigation built for one iMIS site root.
		 *
		 * @param string $name    The derived name.
		 * @param string $root    The site RootHierarchyKey.
		 * @param int    $top_page The root's first top-level page ID (0 if none).
		 */
		return (string) apply_filters( 'wormiss_page_menu_root_name', $name, $root, $top );
	}

	/**
	 * Whether a candidate menu name is blank or only an iMIS placeholder: empty, or carrying no letter
	 * or digit at all (so "~", "~/", "-" and "" all count as blank, while "SCCA Home" does not).
	 *
	 * @param string $name A candidate name.
	 * @return bool
	 */
	private static function is_blank_name( string $name ): bool {
		$name = trim( wp_strip_all_tags( $name ) );
		return '' === $name || 1 !== preg_match( '/[\p{L}\p{N}]/u', $name );
	}

	/**
	 * Every wp_navigation this import manages for a given site root flag, oldest first, so the caller
	 * can keep the first and fold any accidental duplicates into it.
	 *
	 * @param string $flag The NAV_ROOT_FLAG value (a RootHierarchyKey, or "none").
	 * @return int[]
	 */
	private static function block_navs_for_root( string $flag ): array {
		// phpcs:disable WordPress.DB.SlowDBQuery -- One lookup per root, once per completed import.
		$found = get_posts(
			[
				'post_type'        => 'wp_navigation',
				'post_status'      => [ 'publish', 'draft', 'pending', 'private' ],
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_key'         => self::NAV_ROOT_FLAG,
				'meta_value'       => $flag,
			]
		);
		// phpcs:enable
		return array_map( 'intval', $found );
	}

	/**
	 * Render a list of pages (and their descendants) as navigation block markup: a page with children
	 * becomes a navigation-submenu wrapping them, a page without becomes a navigation-link.
	 *
	 * @param string[]            $keys     Hierarchy keys to render, in order.
	 * @param array<string,array> $children Parent key => child keys.
	 * @param array<string,int>   $pages    Hierarchy key => page ID.
	 * @return string
	 */
	private static function render_block_items( array $keys, array $children, array $pages ): string {
		$out = '';
		foreach ( $keys as $hkey ) {
			$page  = $pages[ $hkey ];
			$attrs = [
				'label' => wp_strip_all_tags( (string) get_the_title( $page ) ),
				'type'  => 'page',
				'id'    => $page,
				'url'   => (string) get_permalink( $page ),
				'kind'  => 'post-type',
			];
			$json  = (string) wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( ! empty( $children[ $hkey ] ) ) {
				$out .= "<!-- wp:navigation-submenu $json -->\n"
					. self::render_block_items( $children[ $hkey ], $children, $pages )
					. "<!-- /wp:navigation-submenu -->\n";
			} else {
				$out .= "<!-- wp:navigation-link $json /-->\n";
			}
		}
		return $out;
	}

	/**
	 * Store the navigation block markup in the import's own wp_navigation post (made if missing),
	 * leaving any other Navigation the site has alone.
	 *
	 * @param string $markup Navigation block markup.
	 * @return void
	 */
	private static function save_block_nav( string $markup ): void {
		$data     = [
			'post_type'    => 'wp_navigation',
			'post_title'   => self::menu_name(),
			'post_status'  => 'publish',
			'post_content' => trim( $markup ),
		];
		$existing = self::block_nav_post();
		if ( $existing ) {
			$data['ID'] = $existing;
			wp_update_post( wp_slash( $data ) );
			return;
		}
		$id = wp_insert_post( wp_slash( $data ), true );
		if ( ! is_wp_error( $id ) && $id ) {
			update_post_meta( (int) $id, self::NAV_FLAG, 1 );
		}
	}

	/**
	 * The wp_navigation post this import manages (marked with NAV_FLAG), or 0.
	 *
	 * @return int
	 */
	private static function block_nav_post(): int {
		// phpcs:disable WordPress.DB.SlowDBQuery -- One lookup, once per completed import.
		$found = get_posts(
			[
				'post_type'        => 'wp_navigation',
				'post_status'      => [ 'publish', 'draft', 'pending', 'private' ],
				'numberposts'      => 1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_key'         => self::NAV_FLAG,
				'meta_value'       => 1,
			]
		);
		// phpcs:enable
		return $found ? (int) $found[0] : 0;
	}

	/**
	 * The menu to manage, found by its name or made if missing.
	 *
	 * @return WP_Term|null
	 */
	public static function menu(): ?WP_Term {
		$menu = wp_get_nav_menu_object( self::menu_name() );
		if ( $menu instanceof WP_Term ) {
			return $menu;
		}
		$made = wp_create_nav_menu( self::menu_name() );
		if ( is_wp_error( $made ) ) {
			return null;
		}
		$menu = wp_get_nav_menu_object( (int) $made );
		return $menu instanceof WP_Term ? $menu : null;
	}
}
