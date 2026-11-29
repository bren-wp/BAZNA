<?php
/**
 * BAZNA uninstall: remove only transient execution state.
 *
 * Preserve merchant configuration, catalog, outlets, price history, regulatory
 * evidence, publication records and all generated files for recovery/reinstall.
 * Explicit, separately authorized data erasure is not part of uninstall.
 *
 * @package Brendigo_Sidrena_Cijena
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array(
    'sidrena_cijena_snapshot_pending',
    'sidrena_cijena_snapshot_page',
    'sidrena_cijena_snapshot_offset',
    'sidrena_cijena_snapshot_child',
    'sidrena_cijena_fill_prompt',
    'brendigo_sidrena_history_seed_page',
    'brendigo_sidrena_history_manual_seed_offset',
    'sidrena_cijena_rebuild_lock',
) as $runtime_option ) {
    delete_option( $runtime_option );
}

foreach ( array(
    'sidrena_cijena_rebuild_cooldown',
    'sidrena_cijena_rebuild_retry_count',
    'sidrena_cijena_automation_health_throttle',
    'sidrena_cijena_rebuild_reasons',
    'brendigo_sidrena_overview_metrics',
) as $runtime_transient ) {
    delete_transient( $runtime_transient );
}

foreach ( array(
    'brendigo_sidrena_history_seed_batch',
    'brendigo_sidrena_manual_history_seed_batch',
    'sidrena_cijena_snapshot_batch',
    'sidrena_cijena_daily_xml',
    'sidrena_cijena_generate_xml',
    'sidrena_cijena_automation_health',
) as $scheduled_hook ) {
    wp_clear_scheduled_hook( $scheduled_hook );
}
