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
 * Media Library list-view browsing: filter by media category, sort by media category, and choose
 * how many attachments show per page.
 *
 * These add to the list view (upload.php?mode=list), where WordPress fires the hooks they need:
 *
 * - A "media category" dropdown in the filter bar (restrict_manage_posts), narrowing the list to a
 *   chosen category and its sub-categories.
 * - A per-page dropdown in the same bar, so a large library can be shown 20, 50, 100, 200 or 500 at
 *   a time.
 * - The "Media categories" column made sortable. WP_Query cannot order by a taxonomy on its own, so
 *   a posts_clauses join orders by the (first, alphabetically) category name, with uncategorised
 *   attachments sorted to the end.
 *
 * The grid/modal already has its own category filter (Wormiss_Media_Categories::enqueue_filter);
 * this is the list-view counterpart.
 *
 * @package    wormiss
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined( 'ABSPATH' ) || exit;

/**
 * List-view filter, sort and per-page controls for media categories.
 */
class Wormiss_Media_List_View {

	/**
	 * Request var carrying the chosen media category (a term ID) in the list-view filter.
	 *
	 * Deliberately NOT the taxonomy name: that is the taxonomy's own query var, and WordPress would
	 * read the value as a term slug and add a second, conflicting clause to the query.
	 */
	const CAT_VAR = 'wormiss_media_category';

	/**
	 * Request var carrying the chosen attachments-per-page count.
	 */
	const PER_PAGE_VAR = 'wormiss_per_page';

	/**
	 * The orderby key for the sortable "Media categories" column.
	 */
	const ORDERBY = 'wormiss_media_cat';

	/**
	 * The per-page choices offered in the dropdown.
	 */
	const PER_PAGE_CHOICES = [ 20, 50, 100, 200, 500 ];

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'restrict_manage_posts', [ __CLASS__, 'filter_controls' ], 10, 2 );
		add_filter( 'manage_upload_sortable_columns', [ __CLASS__, 'sortable_columns' ] );
		add_action( 'pre_get_posts', [ __CLASS__, 'apply_query' ] );
		add_filter( 'posts_clauses', [ __CLASS__, 'order_clauses' ], 10, 2 );
	}

	/**
	 * The per-page choices (filterable).
	 *
	 * @return int[]
	 */
	public static function per_page_choices(): array {
		/**
		 * The attachments-per-page choices in the list-view dropdown.
		 *
		 * @param int[] $choices Choices.
		 */
		$choices = (array) apply_filters( 'wormiss_media_per_page_choices', self::PER_PAGE_CHOICES );
		$choices = array_values( array_unique( array_filter( array_map( 'intval', $choices ), static fn( $n ) => $n > 0 ) ) );
		sort( $choices );
		return $choices ? $choices : self::PER_PAGE_CHOICES;
	}

	/**
	 * The media category chosen in the filter (a valid term ID), or 0.
	 *
	 * @return int
	 */
	public static function requested_category(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filtering, like core's own filter bar (a GET with no nonce).
		$term_id = isset( $_GET[ self::CAT_VAR ] ) ? absint( wp_unslash( $_GET[ self::CAT_VAR ] ) ) : 0;
		if ( $term_id < 1 || ! get_term( $term_id, Wormiss_Media_Categories::TAXONOMY ) instanceof WP_Term ) {
			return 0;
		}
		return $term_id;
	}

	/**
	 * The attachments-per-page count chosen in the dropdown (only an offered choice is honoured), or
	 * 0 when none is chosen.
	 *
	 * @return int
	 */
	public static function requested_per_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list paging, like core's own filter bar (a GET with no nonce).
		$value = isset( $_GET[ self::PER_PAGE_VAR ] ) ? absint( wp_unslash( $_GET[ self::PER_PAGE_VAR ] ) ) : 0;
		return in_array( $value, self::per_page_choices(), true ) ? $value : 0;
	}

	/**
	 * Render the media-category and per-page dropdowns in the list-view filter bar.
	 *
	 * @param string $post_type The list table's post type.
	 * @param string $which     Which bar ("bar" is the media list table's filter row).
	 * @return void
	 */
	public static function filter_controls( $post_type, $which ): void {
		if ( 'attachment' !== $post_type || 'bar' !== $which || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		self::category_dropdown();
		self::per_page_dropdown();
	}

	/**
	 * The media-category filter dropdown.
	 *
	 * @return void
	 */
	private static function category_dropdown(): void {
		$choices = Wormiss_Media_Categories::term_choices();
		if ( ! $choices ) {
			return;
		}
		$current = self::requested_category();
		echo '<label class="screen-reader-text" for="' . esc_attr( self::CAT_VAR ) . '">'
			. esc_html__( 'Filter by media category', 'wormiss' ) . '</label>';
		echo '<select name="' . esc_attr( self::CAT_VAR ) . '" id="' . esc_attr( self::CAT_VAR ) . '">';
		echo '<option value="0">' . esc_html__( 'All media categories', 'wormiss' ) . '</option>';
		foreach ( $choices as $choice ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $choice['id'],
				selected( $current, (int) $choice['id'], false ),
				esc_html( (string) $choice['name'] )
			);
		}
		echo '</select>';
	}

	/**
	 * The attachments-per-page dropdown.
	 *
	 * @return void
	 */
	private static function per_page_dropdown(): void {
		$current = self::requested_per_page();
		echo '<label class="screen-reader-text" for="' . esc_attr( self::PER_PAGE_VAR ) . '">'
			. esc_html__( 'Attachments per page', 'wormiss' ) . '</label>';
		echo '<select name="' . esc_attr( self::PER_PAGE_VAR ) . '" id="' . esc_attr( self::PER_PAGE_VAR ) . '">';
		echo '<option value="0">' . esc_html__( 'Per page', 'wormiss' ) . '</option>';
		foreach ( self::per_page_choices() as $choice ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $choice,
				selected( $current, (int) $choice, false ),
				esc_html( sprintf( /* translators: %s: a number of items. */ __( '%s per page', 'wormiss' ), number_format_i18n( $choice ) ) )
			);
		}
		echo '</select>';
	}

	/**
	 * Make the media-category column sortable.
	 *
	 * @param array $columns Sortable columns (column key => orderby).
	 * @return array
	 */
	public static function sortable_columns( $columns ) {
		$columns = is_array( $columns ) ? $columns : [];
		$columns[ 'taxonomy-' . Wormiss_Media_Categories::TAXONOMY ] = self::ORDERBY;
		return $columns;
	}

	/**
	 * Narrow and page the list-view query by the chosen media category and per-page count.
	 *
	 * @param WP_Query $query The query.
	 * @return void
	 */
	public static function apply_query( $query ): void {
		if ( ! self::is_list_query( $query ) ) {
			return;
		}
		$term_id = self::requested_category();
		if ( $term_id > 0 ) {
			// Keep an existing tax_query array; a fresh WP_Query returns '' here, so start clean otherwise
			// (casting '' to an array would leave a junk empty-string clause that breaks the query).
			$existing    = $query->get( 'tax_query' );
			$tax_query   = is_array( $existing ) ? $existing : [];
			$tax_query[] = [
				'taxonomy'         => Wormiss_Media_Categories::TAXONOMY,
				'field'            => 'term_id',
				'terms'            => [ $term_id ],
				// A parent category also shows its sub-categories.
				'include_children' => true,
			];
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- The list view's own category filter, chosen by the viewer.
			$query->set( 'tax_query', $tax_query );
		}
		$per_page = self::requested_per_page();
		if ( $per_page > 0 ) {
			$query->set( 'posts_per_page', $per_page );
		}
	}

	/**
	 * Order the list-view query by media category name when its column is sorted. WP_Query cannot
	 * order by a taxonomy, so join the term tables and order by the attachment's first category name,
	 * with uncategorised attachments last whichever direction is chosen.
	 *
	 * @param array    $clauses The SQL clauses.
	 * @param WP_Query $query   The query.
	 * @return array
	 */
	public static function order_clauses( $clauses, $query ) {
		if ( ! is_array( $clauses ) || ! self::is_list_query( $query ) || self::ORDERBY !== $query->get( 'orderby' ) ) {
			return $clauses;
		}
		global $wpdb;
		$clauses['join']    = ( $clauses['join'] ?? '' ) . $wpdb->prepare(
			" LEFT JOIN {$wpdb->term_relationships} AS wmc_tr ON ( {$wpdb->posts}.ID = wmc_tr.object_id )"
			. " LEFT JOIN {$wpdb->term_taxonomy} AS wmc_tt ON ( wmc_tr.term_taxonomy_id = wmc_tt.term_taxonomy_id AND wmc_tt.taxonomy = %s )"
			. " LEFT JOIN {$wpdb->terms} AS wmc_t ON ( wmc_tt.term_id = wmc_t.term_id )",
			Wormiss_Media_Categories::TAXONOMY
		);
		$clauses['groupby'] = "{$wpdb->posts}.ID";
		// MIN() picks one name per attachment; ISNULL(...) ASC keeps uncategorised images last either way.
		// The post ID is a unique final key so category ties have stable, non-repeating page boundaries.
		$order              = ( 'ASC' === strtoupper( (string) $query->get( 'order' ) ) )
			? "ISNULL( MIN( wmc_t.name ) ) ASC, MIN( wmc_t.name ) ASC, {$wpdb->posts}.ID ASC"
			: "ISNULL( MIN( wmc_t.name ) ) ASC, MIN( wmc_t.name ) DESC, {$wpdb->posts}.ID DESC";
		$clauses['orderby'] = $order;
		return $clauses;
	}

	/**
	 * Whether this query is the Media Library list-table query (admin, upload.php, attachments).
	 *
	 * @param mixed $query The query.
	 * @return bool
	 */
	private static function is_list_query( $query ): bool {
		if ( ! is_admin() || ! $query instanceof WP_Query ) {
			return false;
		}
		global $pagenow;
		return 'upload.php' === $pagenow && 'attachment' === $query->get( 'post_type' );
	}
}
