<?php
/**
 * Legacy reference-price audit and safe cancellation of obsolete snapshot jobs.
 *
 * @package Brendigo_Sidrena_Cijena
 */

defined( 'ABSPATH' ) || exit;

/**
 * Activation snapshot runner.
 */
class Brendigo_Sidrena_Cijena_Activator {

	const PENDING_OPTION     = 'sidrena_cijena_snapshot_pending';
	const PAGE_OPTION        = 'sidrena_cijena_snapshot_page';
	const OFFSET_OPTION      = 'sidrena_cijena_snapshot_offset';
	const CHILD_OPTION       = 'sidrena_cijena_snapshot_child';
	const FILL_PROMPT_OPTION = 'sidrena_cijena_fill_prompt';
	const BATCH_SIZE         = 40;
	const WORK_BUDGET        = 25;

	/**
	 * Ask an admin to fill empty sidrena fields. Activation does not write prices.
	 */
	public static function queue_fill_prompt() {
		update_option( self::FILL_PROMPT_OPTION, 'yes', false );
	}


	/**
	 * Deprecated cron entry point. Kept only so existing scheduled events can
	 * run safely after plugin updates: remove legacy cursors and never infer
	 * historical prices from current prices or today's date.
	 *
	 * @return array<string,int|bool> Blocked status for legacy consumers.
	 */
	public static function process_batch( $page = 0, $stamp_today = false, $offset = 0, $child = 0 ) {
		// Stop legacy scheduled snapshot work: current prices are not historical evidence.
		self::clear_pending_state();
		return array( 'done' => true, 'processed' => 0, 'written' => 0,
			'page' => 0, 'next_page' => 0, 'next_offset' => 0,
			'next_child' => 0, 'total' => 0, 'seen' => 0,
			'blocked' => true );
 	}

	/**
	 * Whether a snapshot is still running.
	 *
	 * @return bool
	 */
	public static function is_pending() {
		return 'yes' === get_option( self::PENDING_OPTION );
	}

	/**
	 * Product types whose parent row must not receive a sidrena price.
	 *
	 * @return array<int,string>
	 */
	public static function skip_parent_types() {
		return array( 'variable', 'grouped', 'variable-subscription' );
	}

	/**
	 * Catalog counts for CLI/status: eligible rows, already filled, still empty.
	 *
	 * Eligible = product or variation with a non-empty regular price, excluding
	 * variable / grouped / variable-subscription parents.
	 *
	 * @return array{eligible:int,filled:int,missing:int}
	 */
	public static function catalog_stats() {
		global $wpdb;

		$sql = self::eligible_from_sql();
		// SQL is fully prepared by eligible_from_sql(); this read-only aggregate has no Core API equivalent.
		$row = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'eligible' => isset( $row['eligible'] ) ? (int) $row['eligible'] : 0,
			'filled'   => isset( $row['filled'] ) ? (int) $row['filled'] : 0,
			'missing'  => isset( $row['missing'] ) ? (int) $row['missing'] : 0,
		);
	}

	/**
	 * Legacy audit entrypoint. All historic-price write requests are blocked.
	 *
	 * @param array<string,mixed> $args {
	 *     @type bool     $dry_run    Count only.
	 *     @type bool     $fast       SQL bulk (default true).
	 *     @type int      $batch_size PHP path page size.
	 *     @type string   $stamp_date Optional reference date for newly filled rows.
	 *     @type callable $on_page    Optional progress callback( array $page_result ).
	 * }
	 * @return array{written:int,processed:int,updated:int,inserted:int,missing_before:int,dry_run:bool,fast:bool}
	 */
	public static function fill_catalog( $args = array() ) {
		$dry_run    = ! empty( $args['dry_run'] );
		$fast       = ! array_key_exists( 'fast', $args ) || ! empty( $args['fast'] );
		$batch_size = isset( $args['batch_size'] ) ? max( 1, absint( $args['batch_size'] ) ) : 250;
		$stamp_date = isset( $args['stamp_date'] ) ? sanitize_text_field( (string) $args['stamp_date'] ) : '';
		$on_page    = isset( $args['on_page'] ) && is_callable( $args['on_page'] ) ? $args['on_page'] : null;

		$stats_before = self::catalog_stats();

		if ( ! $dry_run ) {
			// Read-only audit is allowed, but bulk historic values cannot be guessed.
			return array( 'written' => 0, 'processed' => 0, 'updated' => 0,
				'inserted' => 0, 'missing_before' => (int) $stats_before['missing'],
				'dry_run' => false, 'fast' => $fast, 'blocked' => true );
		}

		if ( $fast ) {
			$result = self::fast_fill( true );
			self::clear_pending_state();

			return array(
				'written'        => (int) $result['written'],
				'processed'      => (int) $stats_before['eligible'],
				'updated'        => (int) $result['updated'],
				'inserted'       => (int) $result['inserted'],
				'missing_before' => (int) $stats_before['missing'],
				'dry_run'        => $dry_run,
				'fast'           => true,
			);
		}

		$page      = 1;
		$processed = 0;
		$written   = 0;

		do {
			$batch = self::fill_page( $page, $batch_size, $dry_run, $stamp_date );
			$processed += (int) $batch['processed'];
			$written   += (int) $batch['written'];

			if ( $on_page ) {
				call_user_func( $on_page, $batch );
			}

			++$page;
		} while ( empty( $batch['done'] ) );

		self::clear_pending_state();

		return array(
			'written'        => $written,
			'processed'      => $processed,
			'updated'        => 0,
			'inserted'       => $written,
			'missing_before' => (int) $stats_before['missing'],
			'dry_run'        => $dry_run,
			'fast'           => false,
		);
	}

	/**
	 * One page of the legacy read-only evidence audit.
	 *
	 * @param int    $page       1-based page.
	 * @param int    $batch_size Products per page.
	 * @param bool   $dry_run    Do not write.
	 * @param string $stamp_date Optional reference date for newly filled rows.
	 * @return array{done:bool,processed:int,written:int,page:int}
	 */
	public static function fill_page( $page, $batch_size = 250, $dry_run = false, $stamp_date = '' ) {
		if ( ! $dry_run ) {
			return array( 'done' => true, 'processed' => 0, 'written' => 0, 'page' => $page, 'blocked' => true );
		}
		$page       = max( 1, absint( $page ) );
		$batch_size = max( 1, absint( $batch_size ) );

		$ids = wc_get_products(
			array(
				'status'  => array( 'publish', 'private', 'draft', 'pending' ),
				'type'    => array( 'simple', 'variable', 'external', 'subscription', 'variable-subscription' ),
				'limit'   => $batch_size,
				'page'    => $page,
				'return'  => 'ids',
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);

		$meta       = Brendigo_Sidrena_Cijena_Product_Meta::instance();
		$processed  = 0;
		$written    = 0;

		foreach ( $ids as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}

			++$processed;

			if ( $product->is_type( 'variable' ) || $product->is_type( 'variable-subscription' ) ) {
				foreach ( $product->get_children() as $variation_id ) {
					$variation = wc_get_product( $variation_id );
					if ( ! $variation ) {
						continue;
					}
					if ( $meta->can_snapshot( $variation ) ) {
						++$written;
					}
				}
				continue;
			}

			if ( $meta->can_snapshot( $product ) ) {
				++$written;
			}
		}

		return array(
			'done'      => count( $ids ) < $batch_size,
			'processed' => $processed,
			'written'   => $written,
			'page'      => $page,
		);
	}

	/**
	 * Read-only count of missing documented reference prices.
	 *
	 * @param bool $dry_run Count only.
	 * @return array{written:int,updated:int,inserted:int}
	 */
	public static function fast_fill( $dry_run = false ) {
		if ( ! $dry_run ) {
			return array( 'written' => 0, 'updated' => 0, 'inserted' => 0, 'blocked' => true );
		}
		return array(
			'written'  => count( self::missing_product_ids() ),
			'updated'  => 0,
			'inserted' => 0,
		);
	}

	/**
	 * Product IDs (and variation IDs) that still need a sidrena price.
	 *
	 * @return array<int,int>
	 */
	public static function missing_product_ids() {
		global $wpdb;

		$price_key = BRENDIGO_SIDRENA_CIJENA_META_PRICE;
		$skip      = self::skip_parent_types();
		$sql       = $wpdb->prepare(
			"SELECT p.ID
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} rp
				ON rp.post_id = p.ID AND rp.meta_key = '_regular_price' AND rp.meta_value <> ''
			LEFT JOIN {$wpdb->postmeta} sc
				ON sc.post_id = p.ID AND sc.meta_key = %s
			LEFT JOIN (
				SELECT tr.object_id, t.slug
				FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt
					ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type'
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
			) pt ON pt.object_id = p.ID
			WHERE p.post_type IN ('product', 'product_variation')
			AND p.post_status IN ('publish', 'private', 'draft', 'pending', 'inherit')
			AND (pt.slug IS NULL OR pt.slug NOT IN (%s, %s, %s))
			GROUP BY p.ID
			HAVING MAX(CASE WHEN sc.meta_value IS NOT NULL AND sc.meta_value <> '' THEN 1 ELSE 0 END) = 0",
			$price_key,
			$skip[0],
			$skip[1],
			$skip[2]
		);

		$ids = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( ! is_array( $ids ) ) {
			return array();
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * Drop activation/admin snapshot cursor so the admin notice does not linger.
	 */
	public static function clear_pending_state() {
		delete_option( self::PENDING_OPTION );
		delete_option( self::PAGE_OPTION );
		delete_option( self::OFFSET_OPTION );
		delete_option( self::CHILD_OPTION );
		delete_option( self::FILL_PROMPT_OPTION );
		wp_clear_scheduled_hook( 'sidrena_cijena_snapshot_batch' );
	}

	/**
	 * Prepared aggregate SQL for catalog stats.
	 *
	 * @return string
	 */
	private static function eligible_from_sql() {
		global $wpdb;

		$price_key = BRENDIGO_SIDRENA_CIJENA_META_PRICE;
		$skip      = self::skip_parent_types();

		return $wpdb->prepare(
			"SELECT
				COUNT(*) AS eligible,
				SUM(has_sidrena) AS filled,
				SUM(1 - has_sidrena) AS missing
			FROM (
				SELECT p.ID,
					CASE WHEN MAX(CASE WHEN sc.meta_value IS NOT NULL AND sc.meta_value <> '' THEN 1 ELSE 0 END) = 1 THEN 1 ELSE 0 END AS has_sidrena
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} rp
					ON rp.post_id = p.ID AND rp.meta_key = '_regular_price' AND rp.meta_value <> ''
				LEFT JOIN {$wpdb->postmeta} sc
					ON sc.post_id = p.ID AND sc.meta_key = %s
				LEFT JOIN (
					SELECT tr.object_id, t.slug
					FROM {$wpdb->term_relationships} tr
					INNER JOIN {$wpdb->term_taxonomy} tt
						ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_type'
					INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				) pt ON pt.object_id = p.ID
				WHERE p.post_type IN ('product', 'product_variation')
				AND p.post_status IN ('publish', 'private', 'draft', 'pending', 'inherit')
				AND (pt.slug IS NULL OR pt.slug NOT IN (%s, %s, %s))
				GROUP BY p.ID
			) sidrena_rows",
			$price_key,
			$skip[0],
			$skip[1],
			$skip[2]
		);
	}

}
