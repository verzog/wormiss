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
 * Add selected attachments to a media category from the Media Library list view.
 *
 * Where Wormiss_Media_Bulk categorises by a whole scope (every uncategorised image, or every
 * attachment) as a background job, this adds a hand-picked selection to one category in a single,
 * synchronous action: it registers one "Add to: <category>" entry per category in the Media
 * Library list table's Bulk actions menu (upload.php?mode=list). WordPress only offers custom bulk
 * actions in the list view, not the grid, so the feature lives there.
 *
 * The action is append-only (existing categories are kept), gated on the taxonomy's assign-terms
 * capability and on edit_post for each attachment, and bounded to the items the user selected.
 *
 * @package    wormiss
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Media Library list-view "Add to: <category>" bulk actions.
 */
class Wormiss_Media_List_Bulk {

	/**
	 * Prefix for the bulk-action keys. The category's term ID is appended (e.g. "wormiss_cat_42").
	 */
	const ACTION_PREFIX = 'wormiss_cat_';

	/**
	 * Query arg carrying the number of attachments categorised, for the result notice.
	 */
	const DONE_ARG = 'wormiss_cat_added';

	/**
	 * Query arg carrying the category term ID, for the result notice.
	 */
	const TERM_ARG = 'wormiss_cat_term';

	/**
	 * Hook in.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'bulk_actions-upload', [ __CLASS__, 'actions' ] );
		add_filter( 'handle_bulk_actions-upload', [ __CLASS__, 'handle' ], 10, 3 );
		add_action( 'admin_notices', [ __CLASS__, 'notice' ] );
	}

	/**
	 * Whether the tool is available (a config kill-switch, mirroring Wormiss_Media_Bulk).
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		$off = defined( 'WORMISS_MEDIA_BULK_DISABLED' ) && WORMISS_MEDIA_BULK_DISABLED;
		/**
		 * Whether the list-view "Add to category" bulk actions are available.
		 *
		 * @param bool $enabled Enabled.
		 */
		return (bool) apply_filters( 'wormiss_media_list_bulk_enabled', ! $off );
	}

	/**
	 * Add one "Add to: <category>" entry per media category to the list table's Bulk actions menu.
	 *
	 * @param array $actions Existing bulk actions (action key => label).
	 * @return array
	 */
	public static function actions( $actions ) {
		$actions = is_array( $actions ) ? $actions : [];
		if ( ! self::enabled() ) {
			return $actions;
		}
		$taxonomy = get_taxonomy( Wormiss_Media_Categories::TAXONOMY );
		// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- The taxonomy's own "assign terms" capability.
		if ( ! $taxonomy instanceof WP_Taxonomy || ! current_user_can( $taxonomy->cap->assign_terms ) ) {
			return $actions;
		}
		foreach ( Wormiss_Media_Categories::term_choices() as $choice ) {
			$key = self::ACTION_PREFIX . (int) $choice['id'];
			/* translators: %s: media category name (indented for sub-categories). */
			$actions[ $key ] = sprintf( __( 'Add to: %s', 'wormiss' ), $choice['name'] );
		}
		return $actions;
	}

	/**
	 * The category term ID encoded in a bulk-action key, or 0 if the key is not one of ours or names
	 * no real category.
	 *
	 * @param string $action The bulk-action key.
	 * @return int
	 */
	public static function term_from_action( string $action ): int {
		if ( 1 !== preg_match( '/^' . preg_quote( self::ACTION_PREFIX, '/' ) . '([1-9][0-9]*)$/', $action, $m ) ) {
			return 0;
		}
		$term_id = (int) $m[1];
		return get_term( $term_id, Wormiss_Media_Categories::TAXONOMY ) instanceof WP_Term ? $term_id : 0;
	}

	/**
	 * Add one category to every selected attachment the user may edit, keeping existing categories.
	 *
	 * @param string $action The bulk-action key.
	 * @param int[]  $ids     Selected attachment IDs.
	 * @return int How many attachments were categorised.
	 */
	public static function apply( string $action, array $ids ): int {
		if ( ! self::enabled() ) {
			return 0;
		}
		$term_id = self::term_from_action( $action );
		if ( $term_id < 1 ) {
			return 0;
		}
		$taxonomy = get_taxonomy( Wormiss_Media_Categories::TAXONOMY );
		// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- The taxonomy's own "assign terms" capability.
		if ( ! $taxonomy instanceof WP_Taxonomy || ! current_user_can( $taxonomy->cap->assign_terms ) ) {
			return 0;
		}
		$done = 0;
		foreach ( array_map( 'intval', $ids ) as $id ) {
			if ( $id < 1 || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			// Append, so categories already on the attachment are kept.
			$result = wp_set_object_terms( $id, [ $term_id ], Wormiss_Media_Categories::TAXONOMY, true );
			if ( ! is_wp_error( $result ) ) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Handle a selected "Add to: <category>" bulk action, then send back to the list with the result.
	 * Core verifies the bulk-action nonce before this filter runs.
	 *
	 * @param string $sendback The redirect URL.
	 * @param string $action   The bulk-action key.
	 * @param array  $ids       Selected attachment IDs.
	 * @return string
	 */
	public static function handle( $sendback, $action, $ids ) {
		$term_id = self::term_from_action( (string) $action );
		if ( $term_id < 1 ) {
			return $sendback;
		}
		$done     = self::apply( (string) $action, (array) $ids );
		$sendback = remove_query_arg( [ self::DONE_ARG, self::TERM_ARG ], (string) $sendback );
		return add_query_arg(
			[
				self::DONE_ARG => $done,
				self::TERM_ARG => $term_id,
			],
			$sendback
		);
	}

	/**
	 * Show the result of a bulk "Add to category" action.
	 *
	 * @return void
	 */
	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'upload' !== $screen->id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only; the action that set these args was nonce-verified by core's bulk handler.
		if ( ! isset( $_GET[ self::DONE_ARG ], $_GET[ self::TERM_ARG ] ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- As above; read-only notice.
		$done    = absint( $_GET[ self::DONE_ARG ] );
		$term_id = absint( $_GET[ self::TERM_ARG ] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$term = get_term( $term_id, Wormiss_Media_Categories::TAXONOMY );
		if ( ! $term instanceof WP_Term ) {
			return;
		}
		if ( $done > 0 ) {
			$message = sprintf(
				/* translators: 1: number of images, 2: media category name. */
				_n( 'Added %1$s image to "%2$s".', 'Added %1$s images to "%2$s".', $done, 'wormiss' ),
				number_format_i18n( $done ),
				$term->name
			);
			$class = 'notice-success';
		} else {
			$message = sprintf(
				/* translators: %s: media category name. */
				__( 'No images were added to "%s".', 'wormiss' ),
				$term->name
			);
			$class = 'notice-warning';
		}
		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $message )
		);
	}
}
