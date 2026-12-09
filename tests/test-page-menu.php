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
 * Tests for building a WordPress navigation menu from the imported iMIS pages.
 *
 * @package    wormiss
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * The menu mirrors the imported tree: nested, ordered, deduplicated and pruned; manual items and
 * the off switch are respected.
 *
 * @covers Wormiss_Page_Menu
 */
class Test_Wormiss_Page_Menu extends Wormiss_Test_Case {

	/** The menu name used by the tests. */
	const MENU = 'iMIS site';

	/**
	 * Turn the menu build on.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		update_option(
			Wormiss_Settings::OPTION,
			array_merge(
				Wormiss_Settings::all(),
				[
					'page_import_menu'      => true,
					'page_import_menu_name' => self::MENU,
				]
			)
		);
		// These tests cover the classic-menu path; pin it so the active theme (which may be a block
		// theme) does not switch the build to the block Navigation path.
		add_filter( 'wormiss_page_import_block_nav', '__return_false' );
	}

	/**
	 * Remove the menu between tests.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( Wormiss_Page_Menu::JOB_OPTION );
		wp_clear_scheduled_hook( Wormiss_Page_Menu::HOOK );
		$menu = wp_get_nav_menu_object( self::MENU );
		if ( $menu instanceof WP_Term ) {
			wp_delete_nav_menu( $menu->term_id );
		}
		remove_filter( 'wormiss_page_import_block_nav', '__return_false' );
		remove_filter( 'wormiss_page_import_block_nav', '__return_true' );
		foreach ( get_posts(
			[
				'post_type'        => 'wp_navigation',
				'post_status'      => 'any',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			]
		) as $nav ) {
			wp_delete_post( (int) $nav, true );
		}
		parent::tear_down();
	}

	/**
	 * Queue a build and work it to completion (small trees finish in one batch).
	 *
	 * @param string[] $keys Hierarchy keys in tree order.
	 * @return void
	 */
	private function build( array $keys ): void {
		Wormiss_Page_Menu::schedule( $keys );
		$guard = 0;
		do {
			Wormiss_Page_Menu::run();
			++$guard;
		} while ( null !== Wormiss_Page_Menu::job() && $guard < 50 );
	}

	/**
	 * An imported page: a published page carrying its hierarchy key and parent key.
	 *
	 * @param string $key        Hierarchy key.
	 * @param string $parent_key Parent hierarchy key ('' for the top level).
	 * @param string $title      Title.
	 * @param string $status     Post status.
	 * @return int
	 */
	private function page( string $key, string $parent_key, string $title, string $status = 'publish' ): int {
		$id = (int) self::factory()->post->create(
			[
				'post_type'   => 'page',
				'post_title'  => $title,
				'post_status' => $status,
			]
		);
		update_post_meta( $id, Wormiss_Page_Import::META_KEY, $key );
		update_post_meta( $id, Wormiss_Page_Import::META_PARENT, $parent_key );
		return $id;
	}

	/**
	 * The managed menu's items (those the import made), keyed by the page they point at.
	 *
	 * @return array<int,object> Page ID => menu item.
	 */
	private function managed(): array {
		$menu = wp_get_nav_menu_object( self::MENU );
		$out  = [];
		foreach ( (array) wp_get_nav_menu_items( $menu->term_id ) as $item ) {
			if ( get_post_meta( $item->ID, Wormiss_Page_Menu::ITEM_FLAG, true ) && 'page' === $item->object ) {
				$out[ (int) $item->object_id ] = $item;
			}
		}
		return $out;
	}

	/**
	 * The menu is made with one item per page, nested under its parent and ordered as given.
	 *
	 * @return void
	 */
	public function test_builds_nested_ordered_menu(): void {
		$about   = $this->page( 'a', '', 'About Us' );
		$team    = $this->page( 'b', 'a', 'Our Team' );
		$contact = $this->page( 'c', '', 'Contact' );

		$this->build( [ 'a', 'b', 'c' ] );

		$this->assertInstanceOf( WP_Term::class, wp_get_nav_menu_object( self::MENU ) );
		$items = $this->managed();
		$this->assertCount( 3, $items );

		$about_item = $items[ $about ];
		$team_item  = $items[ $team ];
		$this->assertSame( 0, (int) get_post_meta( $about_item->ID, '_menu_item_menu_item_parent', true ), 'Top-level page has no parent item.' );
		$this->assertSame( $about_item->ID, (int) get_post_meta( $team_item->ID, '_menu_item_menu_item_parent', true ), 'Child nests under its parent.' );
		$this->assertSame( 1, (int) $about_item->menu_order );
		$this->assertSame( 2, (int) $team_item->menu_order );
		$this->assertSame( 3, (int) $items[ $contact ]->menu_order );
	}

	/**
	 * A second build reuses the existing items (no duplicates) and removes items for pages that have
	 * left the tree.
	 *
	 * @return void
	 */
	public function test_reuses_and_prunes(): void {
		$about = $this->page( 'a', '', 'About Us' );
		$team  = $this->page( 'b', 'a', 'Our Team' );
		$this->build( [ 'a', 'b' ] );
		$first      = $this->managed();
		$about_item = $first[ $about ]->ID;

		// The team page leaves the tree.
		wp_delete_post( $team, true );
		$this->build( [ 'a' ] );

		$second = $this->managed();
		$this->assertCount( 1, $second, 'The item for the removed page is pruned.' );
		$this->assertArrayHasKey( $about, $second );
		$this->assertSame( $about_item, $second[ $about ]->ID, 'The surviving item is reused, not duplicated.' );
	}

	/**
	 * Draft (not yet published) pages are left out of the menu.
	 *
	 * @return void
	 */
	public function test_skips_drafts(): void {
		$this->page( 'a', '', 'About Us' );
		$this->page( 'b', '', 'Draft', 'draft' );
		$this->build( [ 'a', 'b' ] );
		$this->assertCount( 1, $this->managed(), 'Only the published page is in the menu.' );
	}

	/**
	 * An item an editor adds to the menu by hand is left in place by a rebuild.
	 *
	 * @return void
	 */
	public function test_leaves_manual_items(): void {
		$this->page( 'a', '', 'About Us' );
		$this->build( [ 'a' ] );

		$menu   = wp_get_nav_menu_object( self::MENU );
		$manual = wp_update_nav_menu_item(
			$menu->term_id,
			0,
			[
				'menu-item-title'  => 'Hand-added',
				'menu-item-url'    => 'https://example.org/',
				'menu-item-status' => 'publish',
			]
		);
		$this->assertIsInt( $manual );

		$this->build( [ 'a' ] );
		$ids = array_map( static fn( $i ) => (int) $i->ID, (array) wp_get_nav_menu_items( $menu->term_id ) );
		$this->assertContains( (int) $manual, $ids, 'The hand-added item survives a rebuild.' );
	}

	/**
	 * A build spanning several batches finishes and nests correctly: it is resumable and does not
	 * depend on placing the whole tree in one request.
	 *
	 * @return void
	 */
	public function test_resumable_across_batches(): void {
		$about = $this->page( 'a', '', 'About Us' );
		$team  = $this->page( 'b', 'a', 'Our Team' );
		$this->page( 'c', '', 'Contact' );

		$one = static fn() => 1;
		add_filter( 'wormiss_page_menu_batch', $one );

		Wormiss_Page_Menu::schedule( [ 'a', 'b', 'c' ] );
		Wormiss_Page_Menu::run();
		$this->assertNotNull( Wormiss_Page_Menu::job(), 'The build is still going after one batch.' );
		$this->assertCount( 1, $this->managed(), 'One item placed per batch.' );

		Wormiss_Page_Menu::run();
		Wormiss_Page_Menu::run();
		remove_filter( 'wormiss_page_menu_batch', $one );

		$this->assertNull( Wormiss_Page_Menu::job(), 'The build finishes after enough batches.' );
		$items = $this->managed();
		$this->assertCount( 3, $items );
		$this->assertSame(
			$items[ $about ]->ID,
			(int) get_post_meta( $items[ $team ]->ID, '_menu_item_menu_item_parent', true ),
			'Nesting is applied once the build finishes.'
		);
	}

	/**
	 * The import's managed block Navigation post, or null.
	 *
	 * @return WP_Post|null
	 */
	private function block_nav(): ?WP_Post {
		// phpcs:disable WordPress.DB.SlowDBQuery -- Test assertion.
		$found = get_posts(
			[
				'post_type'        => 'wp_navigation',
				'post_status'      => 'any',
				'numberposts'      => 1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_key'         => Wormiss_Page_Menu::NAV_FLAG,
				'meta_value'       => 1,
			]
		);
		// phpcs:enable
		return $found ? get_post( (int) $found[0] ) : null;
	}

	/**
	 * On a block theme the build makes a managed wp_navigation post, with the imported pages as
	 * navigation blocks nested under their parent (a parent is a submenu) and in order.
	 *
	 * @return void
	 */
	public function test_builds_block_navigation(): void {
		remove_filter( 'wormiss_page_import_block_nav', '__return_false' );
		add_filter( 'wormiss_page_import_block_nav', '__return_true' );
		$about = $this->page( 'a', '', 'About Us' );
		$this->page( 'b', 'a', 'Our Team' );
		$this->page( 'c', '', 'Contact' );

		$this->build( [ 'a', 'b', 'c' ] );

		$nav = $this->block_nav();
		$this->assertInstanceOf( WP_Post::class, $nav, 'A managed Navigation post is created.' );
		$this->assertSame( self::MENU, $nav->post_title );
		$content = $nav->post_content;
		$this->assertStringContainsString( '<!-- wp:navigation-submenu', $content, 'A page with a child is a submenu.' );
		$this->assertStringContainsString( '"label":"About Us"', $content );
		$this->assertStringContainsString( '"id":' . $about, $content, 'The entry points at the page by ID.' );
		$this->assertStringContainsString( '"label":"Our Team"', $content );
		$this->assertStringContainsString( '"label":"Contact"', $content );

		$submenu_open  = strpos( $content, '<!-- wp:navigation-submenu' );
		$submenu_close = strpos( $content, '<!-- /wp:navigation-submenu -->' );
		$team_at       = strpos( $content, '"label":"Our Team"' );
		$contact_at    = strpos( $content, '"label":"Contact"' );
		$this->assertTrue( $submenu_open < $team_at && $team_at < $submenu_close, 'The child nests inside its parent submenu.' );
		$this->assertTrue( $contact_at > $submenu_close, 'The next top-level item follows the submenu, in order.' );
	}

	/**
	 * The import's managed per-root Navigation for a given root flag, or null.
	 *
	 * @param string $flag The NAV_ROOT_FLAG value.
	 * @return WP_Post|null
	 */
	private function block_nav_for_root( string $flag ): ?WP_Post {
		// phpcs:disable WordPress.DB.SlowDBQuery -- Test assertion.
		$found = get_posts(
			[
				'post_type'        => 'wp_navigation',
				'post_status'      => 'any',
				'numberposts'      => 1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_key'         => Wormiss_Page_Menu::NAV_ROOT_FLAG,
				'meta_value'       => $flag,
			]
		);
		// phpcs:enable
		return $found ? get_post( (int) $found[0] ) : null;
	}

	/**
	 * Turn "a menu per site root" on, and force the block-Navigation path.
	 *
	 * @return void
	 */
	private function enable_per_root(): void {
		remove_filter( 'wormiss_page_import_block_nav', '__return_false' );
		add_filter( 'wormiss_page_import_block_nav', '__return_true' );
		update_option(
			Wormiss_Settings::OPTION,
			array_merge( (array) get_option( Wormiss_Settings::OPTION ), [ 'page_import_menu_per_root' => true ] )
		);
	}

	/**
	 * With a menu per site root, each root becomes its own Navigation holding only its own pages,
	 * named after that root's top page and matched to its root by meta.
	 *
	 * @return void
	 */
	public function test_builds_a_navigation_per_root(): void {
		$this->enable_per_root();
		$scca  = $this->page( 'a', '', 'SCCA Home' );
		$about = $this->page( 'b', 'a', 'About Us' );
		$sys   = $this->page( 'c', '', 'Scan Your Skin' );
		update_post_meta( $scca, Wormiss_Page_Import::META_ROOT, 'root-scca' );
		update_post_meta( $about, Wormiss_Page_Import::META_ROOT, 'root-scca' );
		update_post_meta( $sys, Wormiss_Page_Import::META_ROOT, 'root-sys' );

		$this->build( [ 'a', 'b', 'c' ] );

		$scca_nav = $this->block_nav_for_root( 'root-scca' );
		$sys_nav  = $this->block_nav_for_root( 'root-sys' );
		$this->assertInstanceOf( WP_Post::class, $scca_nav, 'The SCCA root gets its own Navigation.' );
		$this->assertInstanceOf( WP_Post::class, $sys_nav, 'The Scan Your Skin root gets its own Navigation.' );
		$this->assertNotSame( $scca_nav->ID, $sys_nav->ID );

		$this->assertSame( 'SCCA Home', $scca_nav->post_title, 'Named after the root\'s top page.' );
		$this->assertSame( 'Scan Your Skin', $sys_nav->post_title );

		$this->assertStringContainsString( '"id":' . $scca, $scca_nav->post_content );
		$this->assertStringContainsString( '"id":' . $about, $scca_nav->post_content );
		$this->assertStringNotContainsString( '"id":' . $sys, $scca_nav->post_content, 'A root\'s menu holds only its own pages.' );
		$this->assertStringContainsString( '"id":' . $sys, $sys_nav->post_content );
		$this->assertStringNotContainsString( '"id":' . $scca, $sys_nav->post_content );
	}

	/**
	 * A rebuild updates the same per-root Navigation and keeps a name an editor gave it.
	 *
	 * @return void
	 */
	public function test_per_root_navigation_reused_and_keeps_rename(): void {
		$this->enable_per_root();
		$scca = $this->page( 'a', '', 'SCCA Home' );
		update_post_meta( $scca, Wormiss_Page_Import::META_ROOT, 'root-scca' );
		$this->build( [ 'a' ] );

		$nav = $this->block_nav_for_root( 'root-scca' );
		$this->assertInstanceOf( WP_Post::class, $nav );
		wp_update_post(
			[
				'ID'         => $nav->ID,
				'post_title' => 'SCCA',
			]
		);

		$this->build( [ 'a' ] );
		$again = $this->block_nav_for_root( 'root-scca' );
		$this->assertSame( $nav->ID, $again->ID, 'The same Navigation is updated, not duplicated.' );
		$this->assertSame( 'SCCA', get_post( $again->ID )->post_title, 'An editor\'s rename is kept.' );
	}

	/**
	 * With the option on but no root metadata (e.g. the query has no RootHierarchyKey column), the
	 * single combined menu is built as before and no per-root Navigation is made.
	 *
	 * @return void
	 */
	public function test_per_root_without_root_meta_falls_back_to_combined(): void {
		$this->enable_per_root();
		$this->page( 'a', '', 'About Us' );
		$this->page( 'b', 'a', 'Our Team' );
		$this->build( [ 'a', 'b' ] );

		$this->assertNull( $this->block_nav_for_root( 'none' ), 'No per-root Navigation is made for rootless pages.' );
		$combined = $this->block_nav();
		$this->assertInstanceOf( WP_Post::class, $combined, 'The combined menu is built as before.' );
		$this->assertStringContainsString( '"label":"About Us"', (string) $combined->post_content );
	}

	/**
	 * A root that loses its last published page has its Navigation removed (trashed, so recoverable), so
	 * it no longer clutters the site's Navigation list, while the surviving root's menu is untouched.
	 *
	 * @return void
	 */
	public function test_per_root_clears_a_vanished_root(): void {
		$this->enable_per_root();
		$scca = $this->page( 'a', '', 'SCCA Home' );
		$sys  = $this->page( 'c', '', 'Scan Your Skin' );
		update_post_meta( $scca, Wormiss_Page_Import::META_ROOT, 'root-scca' );
		update_post_meta( $sys, Wormiss_Page_Import::META_ROOT, 'root-sys' );
		$this->build( [ 'a', 'c' ] );
		$sys_nav = $this->block_nav_for_root( 'root-sys' );
		$this->assertInstanceOf( WP_Post::class, $sys_nav );
		$sys_nav_id = $sys_nav->ID;
		$this->assertStringContainsString( '"id":' . $sys, (string) $sys_nav->post_content );

		wp_delete_post( $sys, true );
		$this->build( [ 'a' ] );

		$this->assertNull( $this->block_nav_for_root( 'root-sys' ), 'The vanished root\'s menu is removed from the Navigation list.' );
		$this->assertSame( 'trash', get_post_status( $sys_nav_id ), 'It is trashed (recoverable), not permanently deleted.' );
		$this->assertStringContainsString( '"id":' . $scca, (string) $this->block_nav_for_root( 'root-scca' )->post_content );
	}

	/**
	 * A root whose first top-level page is an iMIS placeholder (titled "~") is named after the next real
	 * top-level page, never "~".
	 *
	 * @return void
	 */
	public function test_per_root_name_skips_placeholder(): void {
		$this->enable_per_root();
		$ph   = $this->page( 'a', '', '~' );
		$real = $this->page( 'b', '', 'About Us' );
		update_post_meta( $ph, Wormiss_Page_Import::META_ROOT, 'root-x' );
		update_post_meta( $real, Wormiss_Page_Import::META_ROOT, 'root-x' );
		$this->build( [ 'a', 'b' ] );

		$nav = $this->block_nav_for_root( 'root-x' );
		$this->assertInstanceOf( WP_Post::class, $nav );
		$this->assertSame( 'About Us', $nav->post_title, 'A "~" placeholder never names the menu; the first real title does.' );
	}

	/**
	 * When a root has only placeholder pages, the menu takes the configured fallback name, not "~".
	 *
	 * @return void
	 */
	public function test_per_root_name_falls_back_when_all_placeholders(): void {
		$this->enable_per_root();
		$ph = $this->page( 'a', '', '~' );
		update_post_meta( $ph, Wormiss_Page_Import::META_ROOT, 'root-y' );
		$this->build( [ 'a' ] );

		$nav = $this->block_nav_for_root( 'root-y' );
		$this->assertInstanceOf( WP_Post::class, $nav );
		$this->assertStringNotContainsString( '~', $nav->post_title, 'The fallback name carries no placeholder.' );
		$this->assertNotSame( '', trim( $nav->post_title ), 'The fallback name is not empty.' );
	}

	/**
	 * An existing per-root Navigation left with a placeholder name by an earlier run has its name healed
	 * on the next build (while a genuine editor rename, tested elsewhere, is kept).
	 *
	 * @return void
	 */
	public function test_per_root_refreshes_a_placeholder_name(): void {
		$this->enable_per_root();
		$scca = $this->page( 'a', '', 'SCCA Home' );
		update_post_meta( $scca, Wormiss_Page_Import::META_ROOT, 'root-scca' );
		$this->build( [ 'a' ] );

		$nav = $this->block_nav_for_root( 'root-scca' );
		$this->assertInstanceOf( WP_Post::class, $nav );
		wp_update_post(
			[
				'ID'         => $nav->ID,
				'post_title' => '~',
			]
		);

		$this->build( [ 'a' ] );
		$again = $this->block_nav_for_root( 'root-scca' );
		$this->assertSame( $nav->ID, $again->ID, 'The same Navigation is updated, not duplicated.' );
		$this->assertSame( 'SCCA Home', get_post( $again->ID )->post_title, 'A placeholder name is healed.' );
	}

	/**
	 * Two managed Navigations that share one root flag (from an earlier glitch) are folded into a single
	 * one on the next build, so the site is not left with duplicate menus for one section.
	 *
	 * @return void
	 */
	public function test_per_root_collapses_duplicate_navs(): void {
		$this->enable_per_root();
		$scca = $this->page( 'a', '', 'SCCA Home' );
		update_post_meta( $scca, Wormiss_Page_Import::META_ROOT, 'root-scca' );
		foreach ( [ 'dupe one', 'dupe two' ] as $title ) {
			$dupe = wp_insert_post(
				[
					'post_type'    => 'wp_navigation',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => '',
				]
			);
			update_post_meta( (int) $dupe, Wormiss_Page_Menu::NAV_ROOT_FLAG, 'root-scca' );
		}

		$this->build( [ 'a' ] );

		// phpcs:disable WordPress.DB.SlowDBQuery -- Test assertion.
		$live = get_posts(
			[
				'post_type'        => 'wp_navigation',
				'post_status'      => [ 'publish', 'draft', 'pending', 'private' ],
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_key'         => Wormiss_Page_Menu::NAV_ROOT_FLAG,
				'meta_value'       => 'root-scca',
			]
		);
		// phpcs:enable
		$this->assertCount( 1, $live, 'Duplicate per-root menus are folded into one.' );
	}

	/**
	 * With the trash opt-out on, folding duplicates keeps the surplus menus (emptied) rather than
	 * trashing them, so a header still referencing one resolves to an empty menu, not a dead reference.
	 *
	 * @return void
	 */
	public function test_per_root_collapse_honours_trash_opt_out(): void {
		$this->enable_per_root();
		add_filter( 'wormiss_page_menu_trash_stale', '__return_false' );
		$scca = $this->page( 'a', '', 'SCCA Home' );
		update_post_meta( $scca, Wormiss_Page_Import::META_ROOT, 'root-scca' );
		$ids = [];
		foreach ( [ 'dupe one', 'dupe two' ] as $title ) {
			$dupe = wp_insert_post(
				[
					'post_type'    => 'wp_navigation',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => '<!-- wp:navigation-link {"label":"old"} /-->',
				]
			);
			update_post_meta( (int) $dupe, Wormiss_Page_Menu::NAV_ROOT_FLAG, 'root-scca' );
			$ids[] = (int) $dupe;
		}

		$this->build( [ 'a' ] );
		remove_filter( 'wormiss_page_menu_trash_stale', '__return_false' );

		$surplus = get_post( $ids[1] );
		$this->assertInstanceOf( WP_Post::class, $surplus );
		$this->assertNotSame( 'trash', $surplus->post_status, 'With the opt-out, a surplus duplicate is kept, not trashed.' );
		$this->assertSame( '', (string) $surplus->post_content, 'The kept duplicate is emptied so it shows no stale links.' );
	}

	/**
	 * A page whose stored parent belongs to another root still appears (as a top-level entry) in its
	 * own root's Navigation, rather than vanishing.
	 *
	 * @return void
	 */
	public function test_per_root_keeps_a_page_whose_parent_is_another_root(): void {
		$this->enable_per_root();
		$scca = $this->page( 'a', '', 'SCCA Home' );
		$sys  = $this->page( 'c', 'a', 'Scan Your Skin' );
		update_post_meta( $scca, Wormiss_Page_Import::META_ROOT, 'root-scca' );
		update_post_meta( $sys, Wormiss_Page_Import::META_ROOT, 'root-sys' );
		$this->build( [ 'a', 'c' ] );

		$sys_nav = $this->block_nav_for_root( 'root-sys' );
		$this->assertInstanceOf( WP_Post::class, $sys_nav );
		$this->assertStringContainsString( '"id":' . $sys, (string) $sys_nav->post_content, 'The page appears in its own root though its parent is in another root.' );
	}

	/**
	 * A second block-theme build updates the same Navigation post rather than making another.
	 *
	 * @return void
	 */
	public function test_block_navigation_reused_not_duplicated(): void {
		remove_filter( 'wormiss_page_import_block_nav', '__return_false' );
		add_filter( 'wormiss_page_import_block_nav', '__return_true' );
		$this->page( 'a', '', 'About Us' );
		$this->build( [ 'a' ] );
		$first = $this->block_nav();
		$this->assertInstanceOf( WP_Post::class, $first );

		$this->page( 'b', '', 'Contact' );
		$this->build( [ 'a', 'b' ] );

		// phpcs:disable WordPress.DB.SlowDBQuery -- Test assertion.
		$all = get_posts(
			[
				'post_type'        => 'wp_navigation',
				'post_status'      => 'any',
				'numberposts'      => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'meta_key'         => Wormiss_Page_Menu::NAV_FLAG,
				'meta_value'       => 1,
			]
		);
		// phpcs:enable
		$this->assertCount( 1, $all, 'The Navigation post is reused, not duplicated.' );
		$this->assertSame( $first->ID, (int) $all[0] );
		$this->assertStringContainsString( '"label":"Contact"', (string) get_post( (int) $all[0] )->post_content, 'The new page is added to the same Navigation.' );
	}

	/**
	 * When the imported pages are all unpublished, a rebuild clears the managed Navigation rather than
	 * leaving stale links to pages visitors can no longer reach.
	 *
	 * @return void
	 */
	public function test_block_navigation_cleared_when_nothing_published(): void {
		remove_filter( 'wormiss_page_import_block_nav', '__return_false' );
		add_filter( 'wormiss_page_import_block_nav', '__return_true' );
		$about = $this->page( 'a', '', 'About Us' );
		$this->build( [ 'a' ] );
		$this->assertStringContainsString( '"label":"About Us"', (string) $this->block_nav()->post_content );

		// The page leaves the tree (unpublished); the item list still has its key.
		wp_update_post(
			[
				'ID'          => $about,
				'post_status' => 'draft',
			]
		);
		$this->build( [ 'a' ] );

		$nav = $this->block_nav();
		$this->assertInstanceOf( WP_Post::class, $nav, 'The Navigation post is kept.' );
		$this->assertSame( '', trim( (string) $nav->post_content ), 'Its stale links are cleared when nothing is published.' );
	}

	/**
	 * With the feature off, no menu is made.
	 *
	 * @return void
	 */
	public function test_off(): void {
		update_option( Wormiss_Settings::OPTION, array_merge( Wormiss_Settings::all(), [ 'page_import_menu' => false ] ) );
		$this->page( 'a', '', 'About Us' );
		$this->build( [ 'a' ] );
		$this->assertFalse( wp_get_nav_menu_object( self::MENU ), 'No menu is created when the feature is off.' );
	}
}
