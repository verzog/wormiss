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
 * Tests for the Media Library list-view filter, sort and per-page controls.
 *
 * @package    wormiss
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * List-view filter / sort / per-page.
 *
 * @covers Wormiss_Media_List_View
 */
class Test_Wormiss_Media_List_View extends Wormiss_Test_Case {

	/**
	 * Register the taxonomy and act as an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Wormiss_Media_Categories::register();
		wp_set_current_user( (int) self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Leave the admin screen, pagenow and request vars as we found them.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_GET[ Wormiss_Media_List_View::CAT_VAR ], $_GET[ Wormiss_Media_List_View::PER_PAGE_VAR ] );
		$GLOBALS['pagenow'] = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test set-up.
		parent::tear_down();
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
	 * Pretend we are on the Media Library list screen.
	 *
	 * @return void
	 */
	private function on_upload_screen(): void {
		set_current_screen( 'upload' );
		$GLOBALS['pagenow'] = 'upload.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test set-up.
	}

	/**
	 * The per-page choices are sorted, de-duplicated and filterable.
	 *
	 * @return void
	 */
	public function test_per_page_choices(): void {
		$this->assertSame( [ 20, 50, 100, 200, 500 ], Wormiss_Media_List_View::per_page_choices() );

		$filter = static fn() => [ 500, 10, 10, 50 ];
		add_filter( 'wormiss_media_per_page_choices', $filter );
		$this->assertSame( [ 10, 50, 500 ], Wormiss_Media_List_View::per_page_choices() );
		remove_filter( 'wormiss_media_per_page_choices', $filter );
	}

	/**
	 * The requested category is read only for a real term.
	 *
	 * @return void
	 */
	public function test_requested_category(): void {
		$logos = $this->category( 'Logos' );

		$this->assertSame( 0, Wormiss_Media_List_View::requested_category() );

		$_GET[ Wormiss_Media_List_View::CAT_VAR ] = (string) $logos;
		$this->assertSame( $logos, Wormiss_Media_List_View::requested_category() );

		$_GET[ Wormiss_Media_List_View::CAT_VAR ] = '999999';
		$this->assertSame( 0, Wormiss_Media_List_View::requested_category() );
	}

	/**
	 * Only an offered per-page choice is honoured.
	 *
	 * @return void
	 */
	public function test_requested_per_page(): void {
		$this->assertSame( 0, Wormiss_Media_List_View::requested_per_page() );

		$_GET[ Wormiss_Media_List_View::PER_PAGE_VAR ] = '50';
		$this->assertSame( 50, Wormiss_Media_List_View::requested_per_page() );

		$_GET[ Wormiss_Media_List_View::PER_PAGE_VAR ] = '7';
		$this->assertSame( 0, Wormiss_Media_List_View::requested_per_page(), 'An un-offered count is ignored.' );
	}

	/**
	 * The media-category column is registered sortable.
	 *
	 * @return void
	 */
	public function test_sortable_columns(): void {
		$columns = Wormiss_Media_List_View::sortable_columns( [ 'title' => 'title' ] );
		$key     = 'taxonomy-' . Wormiss_Media_Categories::TAXONOMY;
		$this->assertArrayHasKey( $key, $columns );
		$this->assertSame( Wormiss_Media_List_View::ORDERBY, $columns[ $key ] );
	}

	/**
	 * On the list screen, the chosen category and per-page count are applied to the query.
	 *
	 * @return void
	 */
	public function test_apply_query_filters_and_pages(): void {
		$logos = $this->category( 'Logos' );
		$this->on_upload_screen();
		$_GET[ Wormiss_Media_List_View::CAT_VAR ]      = (string) $logos;
		$_GET[ Wormiss_Media_List_View::PER_PAGE_VAR ] = '100';

		$query = new WP_Query();
		$query->set( 'post_type', 'attachment' );
		Wormiss_Media_List_View::apply_query( $query );

		$tax_query = $query->get( 'tax_query' );
		$this->assertIsArray( $tax_query );
		$this->assertSame( Wormiss_Media_Categories::TAXONOMY, $tax_query[0]['taxonomy'] );
		$this->assertSame( [ $logos ], $tax_query[0]['terms'] );
		$this->assertSame( 100, $query->get( 'posts_per_page' ) );
	}

	/**
	 * Off the list screen, the query is left alone.
	 *
	 * @return void
	 */
	public function test_apply_query_ignores_other_screens(): void {
		$logos                                    = $this->category( 'Logos' );
		$_GET[ Wormiss_Media_List_View::CAT_VAR ] = (string) $logos;
		// pagenow is not upload.php (see tear_down default / no on_upload_screen call).
		$GLOBALS['pagenow'] = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test set-up.

		$query = new WP_Query();
		$query->set( 'post_type', 'attachment' );
		Wormiss_Media_List_View::apply_query( $query );

		$this->assertEmpty( $query->get( 'tax_query' ) );
	}

	/**
	 * Sorting by the category column joins the term tables and orders by category name.
	 *
	 * @return void
	 */
	public function test_order_clauses_sorts_by_category(): void {
		$this->on_upload_screen();
		$query = new WP_Query();
		$query->set( 'post_type', 'attachment' );
		$query->set( 'orderby', Wormiss_Media_List_View::ORDERBY );
		$query->set( 'order', 'ASC' );

		$clauses = Wormiss_Media_List_View::order_clauses(
			[
				'join'    => '',
				'orderby' => 'post_date DESC',
				'groupby' => '',
			],
			$query
		);

		$this->assertStringContainsString( 'term_relationships', $clauses['join'] );
		$this->assertStringContainsString( 'ID', $clauses['groupby'] );
		$this->assertStringContainsString( 'ISNULL', $clauses['orderby'] );
	}

	/**
	 * A different orderby leaves the clauses untouched.
	 *
	 * @return void
	 */
	public function test_order_clauses_passes_through_other_sorts(): void {
		$this->on_upload_screen();
		$query = new WP_Query();
		$query->set( 'post_type', 'attachment' );
		$query->set( 'orderby', 'title' );

		$input   = [
			'join'    => '',
			'orderby' => 'post_title ASC',
			'groupby' => '',
		];
		$clauses = Wormiss_Media_List_View::order_clauses( $input, $query );
		$this->assertSame( $input, $clauses );
	}

	/**
	 * The filter bar renders the category and per-page dropdowns on the attachment "bar".
	 *
	 * @return void
	 */
	public function test_filter_controls_render(): void {
		$this->category( 'Logos' );
		ob_start();
		Wormiss_Media_List_View::filter_controls( 'attachment', 'bar' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="' . Wormiss_Media_List_View::CAT_VAR . '"', $html );
		$this->assertStringContainsString( 'name="' . Wormiss_Media_List_View::PER_PAGE_VAR . '"', $html );
		$this->assertStringContainsString( 'Logos', $html );
	}

	/**
	 * Nothing renders for another post type.
	 *
	 * @return void
	 */
	public function test_filter_controls_skip_other_post_types(): void {
		ob_start();
		Wormiss_Media_List_View::filter_controls( 'post', 'bar' );
		$this->assertSame( '', (string) ob_get_clean() );
	}
}
