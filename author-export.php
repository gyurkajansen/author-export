<?php
/**
 * Plugin Name: Author Export
 * Description: Overview and CSV export of all users, including the number of publications and the date of the most recent publication. Can be found under Tools > Author export.
 * Version: 2.0.1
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

	// Heatmap steps from low to high: [ background, text ].
	const HEAT_COLORS = [
		[ '#e6f1fb', '#042c53' ],
		[ '#b5d4f4', '#042c53' ],
		[ '#85b7eb', '#042c53' ],
		[ '#185fa5', '#ffffff' ],
		[ '#0c447c', '#ffffff' ],
	];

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
		// Not named "post_type": wp-admin reserves that and then cannot find this page.
		$post_type = isset( $_REQUEST['ae_post_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['ae_post_type'] ) ) : 'post';
		if ( ! post_type_exists( $post_type ) ) {
			$post_type = 'post';
		}
		$only_authors = ! empty( $_REQUEST['only_authors'] );
		// On by default: only off when the request explicitly says so.
		$empty_years = ! isset( $_REQUEST['empty_years'] ) || ! empty( $_REQUEST['empty_years'] );

		return [ $post_type, $only_authors, $empty_years ];
	}

	/**
	 * Get the active tab and the heatmap color scale from the request.
	 */
	private static function get_view() {
		$tab   = isset( $_REQUEST['tab'] ) ? sanitize_key( wp_unslash( $_REQUEST['tab'] ) ) : 'overview';
		$scale = isset( $_REQUEST['scale'] ) ? sanitize_key( wp_unslash( $_REQUEST['scale'] ) ) : 'table';

		return [
			'heatmap' === $tab ? 'heatmap' : 'overview',
			'author' === $scale ? 'author' : 'table',
		];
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
		list( $tab, $scale )         = self::get_view();

		// Settings that are kept when switching tabs.
		$tab_args = [
			'page'         => self::SLUG,
			'ae_post_type' => $post_type,
			'only_authors' => $only_authors ? 1 : 0,
			'empty_years'  => $empty_years ? 1 : 0,
			'scale'        => $scale,
		];
		$tabs     = [
			'overview' => 'Overview',
			'heatmap'  => 'Heatmap',
		];

		$csv_url = wp_nonce_url(
			add_query_arg(
				[
					'action'       => 'author_export_csv',
					'ae_post_type' => $post_type,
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

			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $key => $label ) : ?>
					<a class="nav-tab<?php echo $tab === $key ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( $tab_args + [ 'tab' => $key ], admin_url( 'tools.php' ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<form method="get" style="margin:1em 0;">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
				<label>
					Post type:
					<select name="ae_post_type">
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
				<?php if ( 'heatmap' === $tab ) : ?>
					<label>
						Color scale:
						<select name="scale">
							<option value="table" <?php selected( $scale, 'table' ); ?>>Whole table</option>
							<option value="author" <?php selected( $scale, 'author' ); ?>>Per author</option>
						</select>
					</label>
					&nbsp;
				<?php else : ?>
					<input type="hidden" name="scale" value="<?php echo esc_attr( $scale ); ?>">
				<?php endif; ?>
				<button class="button">Filter</button>
				<a class="button button-primary" href="<?php echo esc_url( $csv_url ); ?>">Download CSV</a>
			</form>

			<p><?php echo esc_html( count( $rows ) ); ?> users</p>

			<?php
			if ( 'heatmap' === $tab ) {
				self::render_heatmap( $rows, $years, $year_counts, $scale );
			} else {
				self::render_overview( $rows, $years, $year_counts );
			}
			?>
		</div>
		<?php
	}

	private static function render_overview( $rows, $years, $year_counts ) {
		?>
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
		<?php
	}

	/**
	 * Background and text color for a heatmap cell.
	 *
	 * The count is placed in one of five steps, relative to $max.
	 */
	private static function cell_style( $number, $max ) {
		if ( ! $number ) {
			return 'background:#f0f0f1;color:#646970;';
		}

		$level = (int) ceil( $number / $max * count( self::HEAT_COLORS ) ) - 1;
		list( $background, $text ) = self::HEAT_COLORS[ $level ];

		return "background:{$background};color:{$text};";
	}

	private static function render_heatmap( $rows, $years, $year_counts, $scale ) {
		if ( ! $years ) {
			echo '<p>No publications found for this post type.</p>';
			return;
		}

		// Highest count of one author in one year, among the listed users.
		$table_max = 0;
		foreach ( $rows as $r ) {
			$table_max = max( $table_max, max( $year_counts[ (int) $r->ID ] ?? [ 0 ] ) );
		}
		?>
		<div style="overflow-x:auto;">
			<table class="widefat" style="border-collapse:separate;border-spacing:2px;">
				<thead>
					<tr>
						<th>Name</th>
						<?php foreach ( $years as $year ) : ?>
							<th style="text-align:center;"><?php echo esc_html( $year ); ?></th>
						<?php endforeach; ?>
						<th style="text-align:right;">Total</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $r ) : ?>
						<?php
						$counts = $year_counts[ (int) $r->ID ] ?? [];
						$max    = 'author' === $scale ? max( $counts ?: [ 0 ] ) : $table_max;
						?>
						<tr>
							<td><a href="<?php echo esc_url( get_edit_user_link( $r->ID ) ); ?>"><?php echo esc_html( $r->name ); ?></a></td>
							<?php foreach ( $years as $year ) : ?>
								<?php $number = $counts[ $year ] ?? 0; ?>
								<td style="text-align:center;<?php echo esc_attr( self::cell_style( $number, $max ) ); ?>"><?php echo esc_html( $number ); ?></td>
							<?php endforeach; ?>
							<td style="text-align:right;"><strong><?php echo esc_html( $r->number ); ?></strong></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<p style="display:flex;align-items:center;gap:3px;">
			<span style="margin-right:4px;">Fewer</span>
			<?php foreach ( self::HEAT_COLORS as $color ) : ?>
				<span style="display:inline-block;width:18px;height:12px;background:<?php echo esc_attr( $color[0] ); ?>;"></span>
			<?php endforeach; ?>
			<span style="margin-left:4px;">More</span>
		</p>
		<p class="description">
			<?php if ( 'author' === $scale ) : ?>
				Colors are relative to each author's own best year, so they cannot be compared between authors.
			<?php else : ?>
				Colors are relative to the highest count in the whole table.
			<?php endif; ?>
			<?php if ( in_array( (int) current_time( 'Y' ), $years, true ) ) : ?>
				The current year is not over yet.
			<?php endif; ?>
		</p>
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