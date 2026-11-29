<?php
/**
 * Plugin Name: Author Export
 * Description: Overview and CSV export of all users, including the number of publications and the date of the most recent publication. Can be found under Tools > Author export.
 * Version: 1.3.0
 * Author: Gyurka Jansen
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Author_Export {

	const SLUG = 'author-export';

	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'admin_post_author_export_csv', [ __CLASS__, 'download_csv' ] );
	}

	public static function menu() {
		add_management_page(
			'Author export',
			'Author export',
			'list_users',
			self::SLUG,
			[ __CLASS__, 'render_page' ]
		);
	}

	/**
	 * Get filters from request.
	 */
	private static function get_args() {
		$post_type = isset( $_REQUEST['post_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['post_type'] ) ) : 'post';
		if ( ! post_type_exists( $post_type ) ) {
			$post_type = 'post';
		}
		$only_authors = ! empty( $_REQUEST['only_authors'] );
		// On by default: only off when the request explicitly says so.
		$empty_years = ! isset( $_REQUEST['empty_years'] ) || ! empty( $_REQUEST['empty_years'] );

		return [ $post_type, $only_authors, $empty_years ];
	}

	/**
	 * The Query.
	 */
	private static function get_rows( $post_type, $only_authors ) {
		global $wpdb;

		$having = $only_authors ? 'HAVING number > 0' : '';

		$sql = $wpdb->prepare(
			"SELECT u.ID, u.display_name AS name,
			        COUNT(p.ID) AS number,
			        MAX(p.post_date) AS last
			 FROM {$wpdb->users} u
			 LEFT JOIN {$wpdb->posts} p
			   ON p.post_author = u.ID
			  AND p.post_type = %s
			  AND p.post_status = 'publish'
			 GROUP BY u.ID, u.display_name
			 {$having}
			 ORDER BY number DESC, name ASC",
			$post_type
		);

		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Publications per user per calendar year.
	 *
	 * Returns the list of years and the counts as
	 * [ user ID ][ year ] => number. With $empty_years the list runs
	 * from first to last year without gaps, otherwise it only holds
	 * years with at least one publication.
	 */
	private static function get_year_counts( $post_type, $empty_years ) {
		global $wpdb;

		$sql = $wpdb->prepare(
			"SELECT p.post_author AS user_id,
			        YEAR(p.post_date) AS year,
			        COUNT(p.ID) AS number
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->users} u
			   ON u.ID = p.post_author
			 WHERE p.post_type = %s
			   AND p.post_status = 'publish'
			   AND YEAR(p.post_date) > 0
			 GROUP BY p.post_author, YEAR(p.post_date)",
			$post_type
		);

		$counts = [];
		$found  = [];
		foreach ( $wpdb->get_results( $sql ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$counts[ (int) $r->user_id ][ (int) $r->year ] = (int) $r->number;
			$found[] = (int) $r->year;
		}

		$years = array_unique( $found );
		sort( $years );

		if ( $empty_years && $years ) {
			$years = range( min( $years ), max( $years ) );
		}

		return [ $years, $counts ];
	}

	private static function format_date( $date ) {
		return $date ? mysql2date( 'Y-m-d H:i', $date ) : '';
	}

	public static function render_page() {
		if ( ! current_user_can( 'list_users' ) ) {
			wp_die( 'No access.' );
		}

		list( $post_type, $only_authors, $empty_years ) = self::get_args();
		$rows       = self::get_rows( $post_type, $only_authors );
		$post_types = get_post_types( [ 'public' => true ], 'objects' );

		list( $years, $year_counts ) = self::get_year_counts( $post_type, $empty_years );

		$csv_url = wp_nonce_url(
			add_query_arg(
				[
					'action'       => 'author_export_csv',
					'post_type'    => $post_type,
					'only_authors' => $only_authors ? 1 : 0,
					'empty_years'  => $empty_years ? 1 : 0,
				],
				admin_url( 'admin-post.php' )
			),
			'author_export_csv'
		);
		?>
		<div class="wrap">
			<h1>Author export</h1>

			<form method="get" style="margin:1em 0;">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label>
					Post type:
					<select name="post_type">
						<?php foreach ( $post_types as $pt ) : ?>
							<option value="<?php echo esc_attr( $pt->name ); ?>" <?php selected( $post_type, $pt->name ); ?>>
								<?php echo esc_html( $pt->labels->name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>
				&nbsp;
				<label>
					<input type="checkbox" name="only_authors" value="1" <?php checked( $only_authors ); ?>>
					Only users with publications
				</label>
				&nbsp;
				<label>
					<?php // An unchecked box sends nothing, so the hidden field supplies the "off" value. ?>
					<input type="hidden" name="empty_years" value="0">
					<input type="checkbox" name="empty_years" value="1" <?php checked( $empty_years ); ?>>
					Show empty years
				</label>
				&nbsp;
				<button class="button">Filter</button>
				<a class="button button-primary" href="<?php echo esc_url( $csv_url ); ?>">Download CSV</a>
			</form>

			<p><?php echo esc_html( count( $rows ) ); ?> users</p>

			<div style="overflow-x:auto;">
				<table class="widefat striped">
					<thead>
						<tr>
							<th>Name</th>
							<th>Number of publications</th>
							<th>Last publication</th>
							<?php foreach ( $years as $year ) : ?>
								<th><?php echo esc_html( $year ); ?></th>
							<?php endforeach; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $r ) : ?>
							<tr>
								<td><a href="<?php echo esc_url( get_edit_user_link( $r->ID ) ); ?>"><?php echo esc_html( $r->name ); ?></a></td>
								<td><?php echo esc_html( $r->number ); ?></td>
								<td><?php echo esc_html( self::format_date( $r->last ) ); ?></td>
								<?php foreach ( $years as $year ) : ?>
									<td><?php echo esc_html( $year_counts[ (int) $r->ID ][ $year ] ?? 0 ); ?></td>
								<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	public static function download_csv() {
		if ( ! current_user_can( 'list_users' ) ) {
			wp_die( 'No Access.' );
		}
		check_admin_referer( 'author_export_csv' );

		list( $post_type, $only_authors, $empty_years ) = self::get_args();
		$rows = self::get_rows( $post_type, $only_authors );

		list( $years, $year_counts ) = self::get_year_counts( $post_type, $empty_years );

		$filename = sprintf( 'author-%s-%s.csv', $post_type, gmdate( 'Y-m-d' ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // To use Excel UTF-8

		fputcsv( $out, array_merge( [ 'Name', 'Number of Publications', 'Last Publication' ], $years ), ',' );
		foreach ( $rows as $r ) {
			$line = [ $r->name, (int) $r->number, self::format_date( $r->last ) ];
			foreach ( $years as $year ) {
				$line[] = $year_counts[ (int) $r->ID ][ $year ] ?? 0;
			}
			fputcsv( $out, $line, ',' );
		}

		fclose( $out );
		exit;
	}
}

Author_Export::init();