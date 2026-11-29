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
 * Tests for the Media Library list-view "Add to category" bulk actions.
 *
 * @package    wormiss
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * List-view bulk categorise.
 *
 * @covers Wormiss_Media_List_Bulk
 */
class Test_Wormiss_Media_List_Bulk extends Wormiss_Test_Case {

	/**
	 * Register the taxonomy and act as an administrator (who may assign and edit).
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Wormiss_Media_Categories::register();
		wp_set_current_user( (int) self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * A media category.
	 *
	 * @param string $name Name.
	 * @return int
	 */
	private function category( string $name ): int {
		return (int) self::factory()->term->create(
			[
				'taxonomy' => Wormiss_Media_Categories::TAXONOMY,
				'name'     => $name,
			]
		);
	}

	/**
	 * An attachment, optionally in categories.
	 *
	 * @param int[] $term_ids Category term IDs.
	 * @return int
	 */
	private function attachment( array $term_ids = [] ): int {
		$id = (int) self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			]
		);
		if ( $term_ids ) {
			wp_set_object_terms( $id, $term_ids, Wormiss_Media_Categories::TAXONOMY );
		}
		return $id;
	}

	/**
	 * The category term IDs on an attachment.
	 *
	 * @param int $id Attachment ID.
	 * @return int[]
	 */
	private function terms_on( int $id ): array {
		$terms = wp_get_object_terms( $id, Wormiss_Media_Categories::TAXONOMY, [ 'fields' => 'ids' ] );
		$terms = is_wp_error( $terms ) ? [] : array_map( 'intval', $terms );
		sort( $terms );
		return $terms;
	}

	/**
	 * The action key decodes to its category only for a real category term.
	 *
	 * @return void
	 */
	public function test_term_from_action(): void {
		$logos = $this->category( 'Logos' );
		$this->assertSame( $logos, Wormiss_Media_List_Bulk::term_from_action( 'wormiss_cat_' . $logos ) );
		$this->assertSame( 0, Wormiss_Media_List_Bulk::term_from_action( 'trash' ) );
		$this->assertSame( 0, Wormiss_Media_List_Bulk::term_from_action( 'wormiss_cat_0' ) );
		$this->assertSame( 0, Wormiss_Media_List_Bulk::term_from_action( 'wormiss_cat_999999' ) );
	}

	/**
	 * One "Add to: <category>" action is offered per category, keyed by term ID.
	 *
	 * @return void
	 */
	public function test_actions_listed_per_category(): void {
		$logos   = $this->category( 'Logos' );
		$banners = $this->category( 'Banners' );
		$actions = Wormiss_Media_List_Bulk::actions( [ 'trash' => 'Delete permanently' ] );

		$this->assertArrayHasKey( 'trash', $actions, 'Existing actions are kept.' );
		$this->assertArrayHasKey( 'wormiss_cat_' . $logos, $actions );
		$this->assertArrayHasKey( 'wormiss_cat_' . $banners, $actions );
		$this->assertStringContainsString( 'Logos', $actions[ 'wormiss_cat_' . $logos ] );
	}

	/**
	 * Applying adds the category to the selected attachments, keeps existing categories, and counts
	 * only the attachments it changed.
	 *
	 * @return void
	 */
	public function test_apply_appends_to_selection(): void {
		$logos   = $this->category( 'Logos' );
		$banners = $this->category( 'Banners' );
		$a       = $this->attachment();
		$b       = $this->attachment( [ $banners ] );
		$page    = (int) self::factory()->post->create( [ 'post_type' => 'page' ] );

		$done = Wormiss_Media_List_Bulk::apply( 'wormiss_cat_' . $logos, [ $a, $b, $page ] );

		$this->assertSame( 2, $done, 'Only the two attachments count; the page is skipped.' );
		$this->assertSame( [ $logos ], $this->terms_on( $a ) );
		$expected = [ $logos, $banners ];
		sort( $expected );
		$this->assertSame( $expected, $this->terms_on( $b ), 'The existing Banners category is kept.' );
	}

	/**
	 * An unknown action changes nothing.
	 *
	 * @return void
	 */
	public function test_apply_ignores_unknown_action(): void {
		$logos = $this->category( 'Logos' );
		$a     = $this->attachment();

		$this->assertSame( 0, Wormiss_Media_List_Bulk::apply( 'trash', [ $a ] ) );
		$this->assertSame( [], $this->terms_on( $a ) );
		unset( $logos );
	}

	/**
	 * The handler records the count and category in the redirect URL for the result notice.
	 *
	 * @return void
	 */
	public function test_handle_adds_notice_args(): void {
		$logos = $this->category( 'Logos' );
		$a     = $this->attachment();

		$url = Wormiss_Media_List_Bulk::handle( 'https://example.test/wp-admin/upload.php', 'wormiss_cat_' . $logos, [ $a ] );

		$this->assertStringContainsString( 'wormiss_cat_added=1', $url );
		$this->assertStringContainsString( 'wormiss_cat_term=' . $logos, $url );
		$this->assertSame( [ $logos ], $this->terms_on( $a ) );
	}

	/**
	 * The handler leaves a non-Wormiss action's redirect untouched.
	 *
	 * @return void
	 */
	public function test_handle_passes_through_other_actions(): void {
		$url = Wormiss_Media_List_Bulk::handle( 'https://example.test/wp-admin/upload.php', 'trash', [ 1 ] );
		$this->assertSame( 'https://example.test/wp-admin/upload.php', $url );
	}
}
