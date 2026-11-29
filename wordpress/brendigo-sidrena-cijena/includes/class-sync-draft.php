<?php
/**
 * Authenticated, optimistic standalone-draft sync. Never publishes prices.
 * @package Brendigo_Sidrena_Cijena
 */
defined( 'ABSPATH' ) || exit;

final class Brendigo_Sidrena_Cijena_Sync_Draft {
    const LOCK_KEY = 'bazna_sync_draft_lock_v1';
    const MAX_BODY = 262144;
    const MAX_ROWS = 5000;

    public static function register() {
        register_rest_route( 'brendigo-bazna/v1', '/sync/woo-intent/(?P<id>[1-9][0-9]{0,11})/(?P<intent>[a-f0-9]{32})', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array( __CLASS__, 'read_woo_intent' ),
                'permission_callback' => array( __CLASS__, 'authorize_woo' ),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array( __CLASS__, 'stage_woo_intent' ),
                'permission_callback' => array( __CLASS__, 'authorize_woo' ),
            ),
        ) );
        register_rest_route( 'brendigo-bazna/v1', '/sync/woo-source/(?P<id>[1-9][0-9]{0,11})', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array( __CLASS__, 'read_woo_source' ),
            'permission_callback' => array( __CLASS__, 'authorize_woo' ),
        ) );
        register_rest_route( 'brendigo-bazna/v1', '/sync/draft', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array( __CLASS__, 'read' ),
                'permission_callback' => array( __CLASS__, 'authorize' ),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array( __CLASS__, 'write' ),
                'permission_callback' => array( __CLASS__, 'authorize' ),
            ),
        ) );
    }


    /**
     * Read-only WooCommerce source snapshot for a future staged price change.
     * Raw source prices are NOT certified consumer retail prices. No live write.
     */
    public static function authorize_woo( $request = null ) {
        if ( ! is_ssl() || ! Brendigo_Sidrena_Cijena_Plugin::current_user_can_manage() ) {
            return new WP_Error( 'bazna_woo_forbidden', 'Potrebna je ovlaštena HTTPS prijava.', array( 'status' => 403 ) );
        }
        if ( ! Brendigo_Sidrena_Cijena_Plugin::woocommerce_active() || ! function_exists( 'wc_get_product' ) ) {
            return new WP_Error( 'bazna_woo_unavailable', 'WooCommerce nije dostupan.', array( 'status' => 409 ) );
        }
        $id = $request ? $request->get_param( 'id' ) : null;
        if ( ! is_scalar( $id ) || ! preg_match( '/^[1-9][0-9]{0,11}$/D', (string) $id ) ||
            ! current_user_can( 'edit_post', (int) $id ) ) {
            return new WP_Error( 'bazna_woo_forbidden', 'Stavka nije dostupna za pregled.', array( 'status' => 403 ) );
        }
        return true;
    }

    public static function read_woo_source( $request ) {
        $permission = self::authorize_woo( $request );
        if ( true !== $permission ) return $permission;
        $product = wc_get_product( (int) $request->get_param( 'id' ) );
        if ( ! $product instanceof WC_Product ||
            ! $product->is_type( array( 'simple', 'variation' ) ) ||
            'trash' === $product->get_status( 'edit' ) ) {
            return new WP_Error( 'bazna_woo_unsupported', 'Stavka nije podržana za pripremu izmjene cijene.', array( 'status' => 409 ) );
        }
        $parent = (int) $product->get_parent_id( 'edit' );
        if ( $parent > 0 && ! current_user_can( 'edit_post', $parent ) ) {
            return new WP_Error( 'bazna_woo_forbidden', 'Stavka nije dostupna za pregled.', array( 'status' => 403 ) );
        }
        $source = array(
            'id' => (string) $product->get_id(),
            'parent_id' => (string) $parent,
            'type' => $product->get_type(),
            'name' => (string) $product->get_name( 'edit' ),
            'currency' => (string) get_woocommerce_currency(),
            'regular' => (string) $product->get_regular_price( 'edit' ),
            'sale' => (string) $product->get_sale_price( 'edit' ),
            'current' => (string) $product->get_price( 'edit' ),
            'tax_class' => (string) $product->get_tax_class( 'edit' ),
            'tax_status' => (string) $product->get_tax_status( 'edit' ),
            'prices_include_tax' => (bool) wc_prices_include_tax(),
            'status' => (string) $product->get_status( 'edit' ),
        );
        foreach ( array( 'sale_from' => $product->get_date_on_sale_from( 'edit' ),
            'sale_to' => $product->get_date_on_sale_to( 'edit' ) ) as $key => $date ) {
            $source[$key] = $date ? (string) $date->getTimestamp() : '';
        }
        return self::no_store( array( 'schema' => 1, 'mode' => 'woo_source_readonly',
            'revision' => hash( 'sha256', wp_json_encode( $source, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ),
            'source' => $source, 'legal_compliance_certified' => false, 'writable' => false ) );
    }


    /**
     * Durable staging only. One immutable intent per client-generated ID.
     * No WooCommerce price setters, publication or historical attestation here.
     * Authenticated operator can recover the same intent after lost response.
     */
    private static function woo_intent_key( $request ) {
        $id = (string) $request->get_param( 'id' );
        $intent = $request->get_param( 'intent' );
        if ( ! is_string( $intent ) || ! preg_match( '/^[a-f0-9]{32}$/D', $intent ) ) {
            return '';
        }
        return 'bazna_woo_intent_v1_' . $id . '_' . $intent;
    }

    private static function woo_intent_response( $record, $source ) {
        if ( ! is_array( $record ) || ( $record['schema'] ?? null ) !== 1 ||
            ! is_string( $record['expected_revision'] ?? null ) ||
            ! is_array( $record['before'] ?? null ) ||
            ! hash_equals( $record['expected_revision'], hash( 'sha256', wp_json_encode(
                $record['before'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) ) ) {
            return new WP_Error( 'bazna_woo_intent_corrupt', 'Integritet spremljenog nacrta nije potvrđen.', array( 'status' => 503 ) );
        }
        $unsigned = $record;
        $checksum = $unsigned['checksum'] ?? '';
        unset( $unsigned['checksum'] );
        if ( ! is_string( $checksum ) || ! hash_equals( $checksum,
            hash( 'sha256', wp_json_encode( $unsigned, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) ) ||
            ( $record['product_id'] ?? null ) !== $source['source']['id'] ) {
            return new WP_Error( 'bazna_woo_intent_corrupt', 'Integritet spremljenog nacrta nije potvrđen.', array( 'status' => 503 ) );
        }
        return self::no_store( array(
            'schema' => 1,
            'mode' => 'woo_price_intent',
            'intent' => $record,
            'status' => hash_equals( $record['expected_revision'], $source['revision'] ) ? 'staged' : 'source_changed',
            'current_revision' => $source['revision'],
            'applied' => false,
            'published' => false,
            'legal_compliance_certified' => false,
        ) );
    }

    public static function read_woo_intent( $request ) {
        $permission = self::authorize_woo( $request );
        if ( true !== $permission ) return $permission;
        $key = self::woo_intent_key( $request );
        if ( '' === $key ) return new WP_Error( 'bazna_woo_intent_id', 'Neispravna oznaka nacrta.', array( 'status' => 400 ) );
        $record = get_option( $key, null );
        if ( null === $record ) return new WP_Error( 'bazna_woo_intent_missing', 'Nacrt nije pronađen.', array( 'status' => 404 ) );
        $response = self::read_woo_source( $request );
        if ( is_wp_error( $response ) ) return $response;
        return self::woo_intent_response( $record, $response->get_data() );
    }

    public static function stage_woo_intent( $request ) {
        $permission = self::authorize_woo( $request );
        if ( true !== $permission ) return $permission;
        $key = self::woo_intent_key( $request );
        $body = $request->get_body();
        if ( '' === $key || ! is_string( $body ) || strlen( $body ) > 4096 ) {
            return new WP_Error( 'bazna_woo_intent_input', 'Neispravan zahtjev za nacrt.', array( 'status' => 400 ) );
        }
        $input = json_decode( $body, true );
        // Production clients put route IDs in the URL, not in the JSON body.
        if ( ! is_array( $input ) || count( $input ) !== 2 ||
            ! is_string( $input['expected_revision'] ?? null ) ||
            ! preg_match( '/^[a-f0-9]{64}$/D', $input['expected_revision'] ) ||
            ! is_string( $input['regular_price'] ?? null ) ||
            ! preg_match( '/^(?:0|[1-9][0-9]{0,8})\.[0-9]{2}$/D', $input['regular_price'] ) ) {
            return new WP_Error( 'bazna_woo_intent_fields', 'Potrebni su revizija i redovna cijena s dvije decimale.', array( 'status' => 400 ) );
        }
        $response = self::read_woo_source( $request );
        if ( is_wp_error( $response ) ) return $response;
        $snapshot = $response->get_data();
        $source = $snapshot['source'];
        $existing = get_option( $key, null );
        if ( null === $existing ) {
            if ( ! hash_equals( $snapshot['revision'], $input['expected_revision'] ) ) {
                return new WP_Error( 'bazna_woo_intent_conflict', 'Izvorna cijena je izmijenjena. Ponovno preuzmite stavku.', array( 'status' => 409 ) );
            }
            // Only straightforward EUR regular-price cases in this protocol.
            // Sales, scheduled promotions, dynamic pricing and tax changes
            // need separate reviewed contracts before live application.
            if ( 'EUR' !== $source['currency'] || '' !== $source['sale'] ||
                '' !== $source['sale_from'] || '' !== $source['sale_to'] ||
                $source['regular'] !== $source['current'] ) {
                return new WP_Error( 'bazna_woo_intent_unsupported', 'Stavka zahtijeva zaseban pregled cijene ili posebne prodaje.', array( 'status' => 409 ) );
            }
            $record = array(
                'schema' => 1,
                'product_id' => $source['id'],
                'intent_id' => (string) $request->get_param( 'intent' ),
                'operator_id' => get_current_user_id(),
                'created_at' => gmdate( 'c' ),
                'expected_revision' => $input['expected_revision'],
                'regular_price' => $input['regular_price'],
                'before' => $source,
            );
            $record['checksum'] = hash( 'sha256', wp_json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
            // add_option can use an upsert internally. A plain INSERT IGNORE
            // against the unique option_name index cannot replace a winner.
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert-only journal; invalidate caches below.
            $inserted = $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
                $key, maybe_serialize( $record ), 'no'
            ) );
            wp_cache_delete( $key, 'options' );
            wp_cache_delete( 'notoptions', 'options' );
            wp_cache_delete( 'alloptions', 'options' );
            if ( 1 === $inserted ) {
                return self::woo_intent_response( $record, $snapshot );
            }
            // Recover only the actual persisted winner, never assume success.
            $existing = get_option( $key, null );
        }
        if ( ! is_array( $existing ) ||
            ( $existing['product_id'] ?? null ) !== $source['id'] ||
            ( $existing['intent_id'] ?? null ) !== $request->get_param( 'intent' ) ||
            ( $existing['expected_revision'] ?? null ) !== $input['expected_revision'] ||
            ( $existing['regular_price'] ?? null ) !== $input['regular_price'] ) {
            return new WP_Error( 'bazna_woo_intent_reuse', 'Oznaka nacrta već pripada drugom zahtjevu ili spremanje nije potvrđeno.', array( 'status' => 409 ) );
        }
        return self::woo_intent_response( $existing, $snapshot );
    }

    /** WP Application Passwords or nonce-authenticated sessions; always HTTPS. */
    public static function authorize( $request = null ) {
        if ( ! is_ssl() ) {
            return new WP_Error( 'bazna_sync_https', 'BAZNA sinkronizacija zahtijeva HTTPS.', array( 'status' => 403 ) );
        }
        if ( ! Brendigo_Sidrena_Cijena_Plugin::current_user_can_manage() ) {
            return new WP_Error( 'bazna_sync_forbidden', 'Nedovoljne ovlasti za sinkronizaciju.', array( 'status' => 403 ) );
        }
        if ( Brendigo_Sidrena_Cijena_Plugin::woocommerce_active() ) {
            // WooCommerce needs per-product conflict control; never overwrite
            // its source-of-truth catalog using the standalone option.
            return new WP_Error( 'bazna_sync_woo_unsupported', 'Ova sinkronizacija vrijedi samo za samostalni BAZNA katalog.', array( 'status' => 409 ) );
        }
        return true;
    }

    public static function revision( $rows ) {
        return hash( 'sha256', wp_json_encode( array_values( $rows ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
    }

    private static function snapshot() {
        $rows = Brendigo_Sidrena_Cijena_Catalog::instance()->all();
        return array( 'schema' => 1, 'mode' => 'standalone_draft', 'revision' => self::revision( $rows ), 'rows' => $rows );
    }

    private static function no_store( $data ) {
        $response = rest_ensure_response( $data );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        $response->header( 'X-Content-Type-Options', 'nosniff' );
        return $response;
    }

    public static function read( $request = null ) {
        $permission = self::authorize( $request );
        return true === $permission ? self::no_store( self::snapshot() ) : $permission;
    }

    /** add_option is atomic by unique name. Conditional SQL prevents removing another owner's lock. */
    private static function acquire_lock() {
        $raw = wp_json_encode( array( 'token' => bin2hex( random_bytes( 16 ) ), 'until' => time() + 120 ) );
        if ( add_option( self::LOCK_KEY, $raw, '', false ) ) {
            return $raw;
        }
        $previous = get_option( self::LOCK_KEY, '' );
        $data = is_string( $previous ) ? json_decode( $previous, true ) : null;
        if ( is_array( $data ) && isset( $data['until'] ) && (int) $data['until'] < time() ) {
            self::release_lock( $previous );
            if ( add_option( self::LOCK_KEY, $raw, '', false ) ) {
                return $raw;
            }
        }
        return '';
    }

    private static function release_lock( $raw ) {
        global $wpdb;
        if ( ! is_string( $raw ) || '' === $raw ) {
            return;
        }
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            self::LOCK_KEY, $raw
        ) );
        wp_cache_delete( self::LOCK_KEY, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }

    /** Exactly one row per write: no bulk replacement, no public publication. */
    public static function write( $request ) {
        $permission = self::authorize( $request );
        if ( true !== $permission ) {
            return $permission;
        }
        if ( (int) $request->get_header( 'content-length' ) > self::MAX_BODY ) {
            return new WP_Error( 'bazna_sync_size', 'Prevelik zahtjev.', array( 'status' => 413 ) );
        }
        $raw = $request->get_body();
        if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_BODY ) {
            return new WP_Error( 'bazna_sync_body', 'Prevelik ili neispravan zahtjev.', array( 'status' => 413 ) );
        }
        $input = json_decode( $raw, true );
        if ( ! is_array( $input ) || ! isset( $input['expected_revision'], $input['operation'] ) ||
            ! is_string( $input['expected_revision'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $input['expected_revision'] ) ||
            ! in_array( $input['operation'], array( 'upsert', 'delete' ), true ) ) {
            return new WP_Error( 'bazna_sync_format', 'Neispravan ugovor sinkronizacije.', array( 'status' => 400 ) );
        }
        $lock = self::acquire_lock();
        if ( '' === $lock ) {
            return new WP_Error( 'bazna_sync_locked', 'Sinkronizacija je zauzeta.', array( 'status' => 423 ) );
        }
        try {
            wp_cache_delete( Brendigo_Sidrena_Cijena_Catalog::OPTION_KEY, 'options' );
            wp_cache_delete( 'alloptions', 'options' );
            Brendigo_Sidrena_Cijena_Catalog::instance()->refresh_for_sync();
            $state = self::snapshot();
            if ( ! hash_equals( $state['revision'], $input['expected_revision'] ) ) {
                return new WP_Error( 'bazna_sync_conflict', 'Nacrt je izmijenjen; preuzmite novu verziju.',
                    array( 'status' => 409, 'revision' => $state['revision'] ) );
            }
            $rows = $state['rows'];
            if ( count( $rows ) > self::MAX_ROWS ) {
                return new WP_Error( 'bazna_sync_catalog_size', 'Prevelik katalog.', array( 'status' => 413 ) );
            }
            $id = isset( $input['id'] ) && is_string( $input['id'] ) ? $input['id'] : '';
            if ( '' !== $id && ! preg_match( '/^[1-9][0-9]{0,11}$/D', $id ) ) {
                return new WP_Error( 'bazna_sync_id', 'Neispravna oznaka retka.', array( 'status' => 400 ) );
            }
            $index = null;
            foreach ( $rows as $i => $entry ) {
                if ( '' !== $id && (string) $entry['id'] === $id ) {
                    $index = $i;
                    break;
                }
            }
            if ( '' !== $id && null === $index ) {
                return new WP_Error( 'bazna_sync_missing', 'Stavka više ne postoji.', array( 'status' => 409 ) );
            }
            if ( 'delete' === $input['operation'] ) {
                if ( null === $index || true !== ( $input['confirm_delete'] ?? false ) ) {
                    return new WP_Error( 'bazna_sync_delete', 'Brisanje zahtijeva postojeći ID i potvrdu.', array( 'status' => 400 ) );
                }
                array_splice( $rows, $index, 1 );
            } else {
                $row = $input['row'] ?? null;
                if ( ! is_array( $row ) || count( $row ) > 40 || ! isset( $row['naziv'], $row['cijena_redovna'] ) ||
                    ! is_string( $row['naziv'] ) || '' === trim( $row['naziv'] ) || ! is_scalar( $row['cijena_redovna'] ) ) {
                    return new WP_Error( 'bazna_sync_row', 'Nedostaju obvezni podaci retka.', array( 'status' => 400 ) );
                }
                $fields = array( 'id', 'naziv', 'sku', 'barkod', 'neto_kolicina', 'ean_barkod',
                    'marka', 'url', 'cijena_redovna', 'cijena_akcijska', 'sidrena_cijena', 'dostupnost',
                    'cjm', 'cjm_suffix', 'naziv_posebnog_oblika', 'jedinica_mjere',
                    'cijena_jedinice_mjere', 'vrsta', 'sidrena_datum', 'historical_source',
                    'reference_scope', 'historical_method', 'poslovnica' );
                foreach ( $row as $field => $value ) {
                    if ( ! in_array( $field, $fields, true ) || ! is_scalar( $value ) || strlen( (string) $value ) > 2048 ) {
                        return new WP_Error( 'bazna_sync_fields', 'Nedopušteno ili predugačko polje.', array( 'status' => 400 ) );
                    }
                }
                if ( isset( $row['id'] ) && (string) $row['id'] !== $id ) {
                    return new WP_Error( 'bazna_sync_row_id', 'ID postojeće stavke ne može se mijenjati.', array( 'status' => 400 ) );
                }
                $row = null === $index ? $row : array_merge( $rows[ $index ], $row );
                $row['id'] = $id;
                // Never accept remotely supplied documentary attestation.
                // Catalog::save also revokes old attestation on changed historic fields.
                $row['historical_verified'] = null === $index ? '' : ( $rows[ $index ]['historical_verified'] ?? '' );
                if ( null === $index ) {
                    if ( count( $rows ) >= self::MAX_ROWS ) {
                        return new WP_Error( 'bazna_sync_limit', 'Katalog je popunjen.', array( 'status' => 413 ) );
                    }
                    $rows[] = $row;
                } else {
                    $rows[ $index ] = $row;
                }
            }
            // Remote changes remain private until a separately authorized publication.
            $after = Brendigo_Sidrena_Cijena_Catalog::instance()->save( $rows, false );
            if ( self::revision( $after ) !== $state['revision'] ) {
                Brendigo_Sidrena_Cijena_Automation::instance()->mark_pending( 'sync-draft' );
            }
            if ( self::revision( $after ) === $state['revision'] && $rows !== $state['rows'] ) {
                return new WP_Error( 'bazna_sync_storage', 'Nije potvrđena promjena u pohrani.', array( 'status' => 500 ) );
            }
            return self::no_store( array( 'ok' => true, 'schema' => 1,
                'revision' => self::revision( $after ), 'published' => false ) );
        } finally {
            self::release_lock( $lock );
        }
    }
}
