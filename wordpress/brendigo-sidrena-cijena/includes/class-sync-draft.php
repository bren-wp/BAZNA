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
        register_rest_route( 'brendigo-bazna/v1', '/sync/woo-legal-review/(?P<id>[1-9][0-9]{0,11})/(?P<obligation>display|publication)', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array( __CLASS__, 'read_woo_legal_review' ),
                'permission_callback' => array( __CLASS__, 'authorize_woo' ),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array( __CLASS__, 'record_woo_legal_review' ),
                'permission_callback' => array( __CLASS__, 'authorize_woo' ),
            ),
        ) );
        register_rest_route( 'brendigo-bazna/v1', '/sync/legal-review/(?P<id>[1-9][0-9]{0,11})/(?P<obligation>display|publication)', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array( __CLASS__, 'read_legal_review' ),
                'permission_callback' => array( __CLASS__, 'authorize' ),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array( __CLASS__, 'record_legal_review' ),
                'permission_callback' => array( __CLASS__, 'authorize' ),
            ),
        ) );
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
        $id = $request ? ( $request->get_url_params()['id'] ?? null ) : null;
        if ( ! is_scalar( $id ) || ! preg_match( '/^[1-9][0-9]{0,11}$/D', (string) $id ) ||
            ! current_user_can( 'edit_post', (int) $id ) ) {
            return new WP_Error( 'bazna_woo_forbidden', 'Stavka nije dostupna za pregled.', array( 'status' => 403 ) );
        }
        return true;
    }

    public static function read_woo_source( $request ) {
        $permission = self::authorize_woo( $request );
        if ( true !== $permission ) return $permission;
        $product = wc_get_product( (int) ( $request->get_url_params()['id'] ?? null ) );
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
        $id = (string) ( $request->get_url_params()['id'] ?? null );
        $intent = ( $request->get_url_params()['intent'] ?? null );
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
                'intent_id' => (string) ( $request->get_url_params()['intent'] ?? null ),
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
            ( $existing['intent_id'] ?? null ) !== ( $request->get_url_params()['intent'] ?? null ) ||
            ( $existing['expected_revision'] ?? null ) !== $input['expected_revision'] ||
            ( $existing['regular_price'] ?? null ) !== $input['regular_price'] ) {
            return new WP_Error( 'bazna_woo_intent_reuse', 'Oznaka nacrta već pripada drugom zahtjevu ili spremanje nije potvrđeno.', array( 'status' => 409 ) );
        }
        return self::woo_intent_response( $existing, $snapshot );
    }



    /** Convert native form tri-state values into the existing API contract. */
    public static function form_review_payload( $post ) {
        $invalid = new WP_Error( 'bazna_legal_input', 'Neispravan obrazac procjene.', array( 'status' => 400 ) );
        foreach ( array( 'review_id', 'obligation', 'row_revision', 'register_head', 'reason', 'evidence', 'legal_act' ) as $key ) {
            if ( ! is_string( $post[$key] ?? null ) || strlen( $post[$key] ) > 800 ) return $invalid;
        }
        if ( ! preg_match( '/^[1-9][0-9]{0,11}$/D', $post['review_id'] ) ||
            ! in_array( $post['obligation'], array( 'display', 'publication' ), true ) ||
            ! preg_match( '/^[a-f0-9]{64}$/D', $post['row_revision'] ) ||
            ! preg_match( '/^[a-f0-9]{64}$/D', $post['register_head'] ) ||
            ! is_array( $post['facts'] ?? null ) || count( $post['facts'] ) > 14 ) return $invalid;
        $facts = array( 'reason' => $post['reason'], 'evidence' => trim( $post['evidence'] ), 'legal_act' => trim( $post['legal_act'] ) );
        foreach ( $post['facts'] as $name => $value ) {
            if ( isset( $facts[$name] ) || ! in_array( $value, array( '', 'yes', 'no' ), true ) ) return $invalid;
            if ( '' !== $value ) $facts[$name] = 'yes' === $value;
        }
        return array( 'route' => array( 'id' => $post['review_id'], 'obligation' => $post['obligation'] ),
            'body' => array( 'row_revision' => $post['row_revision'], 'register_head' => $post['register_head'], 'facts' => $facts ) );
    }

    /**
     * Private advisory register for standalone WordPress rows.
     * Each row/obligation has a separate append-only logical history.
     * Atomic CAS protects the history against competing BAZNA writers.
     * No price or publication change is performed by either endpoint.
     */

    /** Verify an independently signed, installation- and subject-bound prefix. */
    public static function verify_signed_checkpoint( $envelope, $public_key, $subject, $register ) {
        $error = new WP_Error( 'bazna_legal_anchor', 'Neovisna kontrolna vrijednost nije potvrđena.', array( 'status' => 503 ) );
        if ( ! function_exists( 'openssl_verify' ) || ! is_array( $envelope ) ||
            ! is_string( $envelope['payload'] ?? null ) || strlen( $envelope['payload'] ) > 4096 ||
            ! is_string( $envelope['signature'] ?? null ) || strlen( $envelope['signature'] ) > 2048 ||
            ! is_string( $public_key ) || strlen( $public_key ) > 8192 ) return $error;
        $payload = base64_decode( $envelope['payload'], true );
        $signature = base64_decode( $envelope['signature'], true );
        if ( false === $payload || false === $signature ||
            1 !== openssl_verify( $payload, $signature, $public_key, OPENSSL_ALGO_SHA256 ) ) return $error;
        $checkpoint = json_decode( $payload, true );
        if ( ! is_array( $checkpoint ) || ( $checkpoint['schema'] ?? null ) !== 1 ) return $error;
        foreach ( array( 'site', 'source', 'id', 'obligation' ) as $field ) {
            if ( ! isset( $subject[$field] ) || ( $checkpoint[$field] ?? null ) !== $subject[$field] ) return $error;
        }
        $sequence = $checkpoint['sequence'] ?? null;
        $head = $checkpoint['head'] ?? null;
        if ( ! is_int( $sequence ) || $sequence < 0 || ! is_string( $head ) ||
            ! preg_match( '/^[a-f0-9]{64}$/D', $head ) || $sequence > count( $register['events'] ) ) return $error;
        $actual = 0 === $sequence ? str_repeat( '0', 64 ) : ( $register['events'][$sequence - 1]['hash'] ?? '' );
        if ( ! hash_equals( $head, $actual ) ) return $error;
        return array( 'status' => 'verified_prefix', 'sequence' => $sequence );
    }

    /** Opt-in external, read-only witness. No signing key in WordPress. */
    private static function legal_anchor( $subject, $register ) {
        if ( ! defined( 'BAZNA_LEGAL_ANCHOR_DIR' ) && ! defined( 'BAZNA_LEGAL_ANCHOR_PUBLIC_KEY' ) ) {
            return array( 'status' => 'not_configured', 'sequence' => null );
        }
        $error = new WP_Error( 'bazna_legal_anchor', 'Neovisna kontrolna vrijednost nije dostupna ili nije potvrđena.', array( 'status' => 503 ) );
        if ( ! defined( 'BAZNA_LEGAL_ANCHOR_DIR' ) || ! defined( 'BAZNA_LEGAL_ANCHOR_PUBLIC_KEY' ) ||
            ! is_string( BAZNA_LEGAL_ANCHOR_DIR ) || ! is_string( BAZNA_LEGAL_ANCHOR_PUBLIC_KEY ) ) return $error;
        $dir = realpath( BAZNA_LEGAL_ANCHOR_DIR );
        if ( false === $dir || ! is_dir( $dir ) || is_writable( $dir ) ) return $error;
        foreach ( array( ABSPATH, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH, $_SERVER['DOCUMENT_ROOT'] ?? '' ) as $root ) {
            if ( ! is_string( $root ) || '' === $root ) continue;
            $real = realpath( $root );
            if ( false !== $real && ( $dir === $real || strpos( $dir, rtrim( $real, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) === 0 ) ) return $error;
        }
        $name = hash( 'sha256', implode( "\0", array( $subject['site'], $subject['source'], $subject['id'], $subject['obligation'] ) ) ) . '.json';
        $file = $dir . DIRECTORY_SEPARATOR . $name;
        if ( is_link( $file ) || ! is_file( $file ) || ! is_readable( $file ) || is_writable( $file ) ) return $error;
        $bytes = file_get_contents( $file, false, null, 0, 8193 );
        if ( ! is_string( $bytes ) || strlen( $bytes ) > 8192 ) return $error;
        return self::verify_signed_checkpoint( json_decode( $bytes, true ), BAZNA_LEGAL_ANCHOR_PUBLIC_KEY, $subject, $register );
    }

    private static function legal_review_state( $request, $woo = false ) {
        $permission = $woo ? self::authorize_woo( $request ) : self::authorize( $request );
        if ( true !== $permission ) return $permission;
        $params = $request->get_url_params();
        $id = $params['id'] ?? '';
        $obligation = $params['obligation'] ?? '';
        if ( ! is_string( $id ) || ! preg_match( '/^[1-9][0-9]{0,11}$/D', $id ) ||
            ! in_array( $obligation, array( 'display', 'publication' ), true ) ) {
            return new WP_Error( 'bazna_legal_subject', 'Neispravna stavka ili obveza.', array( 'status' => 400 ) );
        }
        if ( $woo ) {
            $response = self::read_woo_source( $request );
            if ( is_wp_error( $response ) ) return $response;
            $source = $response->get_data()['source'];
            $meta = Brendigo_Sidrena_Cijena_Product_Meta::instance();
            $product_id = (int) $id;
            // Bind the advisory decision to both the stored Woo price and
            // the documentary reference-price fields, not just the ID.
            $evidence = array(
                'base_price' => $meta->get_price( $product_id ),
                'reference_date' => $meta->get_date( $product_id ),
                'historical_source' => $meta->get_historical_source( $product_id ),
                'reference_scope' => $meta->get_reference_scope( $product_id ),
                'historical_method' => $meta->get_historical_method( $product_id ),
                'verified' => $meta->is_historical_verified( $product_id ),
                'visibility' => $meta->get_cjenik_visibility( $product_id ),
            );
            $row_revision = self::revision( array( $source, $evidence ) );
            // Native product IDs can overlap with standalone row IDs.
            $key = 'bazna_legal_review_v1_woo_' . $id . '_' . $obligation;
        } else {
            wp_cache_delete( Brendigo_Sidrena_Cijena_Catalog::OPTION_KEY, 'options' );
            wp_cache_delete( 'alloptions', 'options' );
            $catalog = Brendigo_Sidrena_Cijena_Catalog::instance();
            $catalog->refresh_for_sync();
            $matches = array_values( array_filter( $catalog->all(), static function( $row ) use ( $id ) {
                return (string) ( $row['id'] ?? '' ) === $id;
            } ) );
            if ( count( $matches ) !== 1 ) return new WP_Error( 'bazna_legal_missing', 'Stavka nije dostupna ili nije jedinstvena.', array( 'status' => 409 ) );
            $row_revision = self::revision( $matches );
            $key = 'bazna_legal_review_v1_' . $id . '_' . $obligation;
        }
        wp_cache_delete( $key, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        $stored = get_option( $key, null );
        $register = null === $stored ? array( 'schema' => 1, 'events' => array(), 'head' => str_repeat( '0', 64 ) ) : $stored;
        if ( ! is_array( $register ) || ( $register['schema'] ?? null ) !== 1 ||
            ! is_array( $register['events'] ?? null ) || count( $register['events'] ) > 500 ) {
            return new WP_Error( 'bazna_legal_corrupt', 'Integritet registra nije potvrđen.', array( 'status' => 503 ) );
        }
        $head = str_repeat( '0', 64 );
        $sequence = 0;
        foreach ( $register['events'] as $event ) {
            if ( ! is_array( $event ) ) return new WP_Error( 'bazna_legal_corrupt', 'Neispravan zapis registra.', array( 'status' => 503 ) );
            $unsigned = $event;
            $hash = $unsigned['hash'] ?? '';
            unset( $unsigned['hash'] );
            if ( ( $event['sequence'] ?? null ) !== ++$sequence || ( $event['previous'] ?? null ) !== $head ||
                ( $event['id'] ?? null ) !== $id || ( $event['obligation'] ?? null ) !== $obligation ||
                ( $woo && ( $event['source'] ?? null ) !== 'woocommerce' ) ||
                ( ! $woo && isset( $event['source'] ) && $event['source'] !== 'standalone' ) ||
                ! is_string( $hash ) || ! hash_equals( $hash, hash( 'sha256', wp_json_encode( $unsigned, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) ) ) {
                return new WP_Error( 'bazna_legal_corrupt', 'Integritet registra nije potvrđen.', array( 'status' => 503 ) );
            }
            $head = $hash;
        }
        if ( ( $register['head'] ?? null ) !== $head ) return new WP_Error( 'bazna_legal_corrupt', 'Neispravna kontrolna vrijednost.', array( 'status' => 503 ) );
        $subject = array( 'site' => home_url( '/' ), 'source' => $woo ? 'woocommerce' : 'standalone',
            'id' => $id, 'obligation' => $obligation );
        $anchor = self::legal_anchor( $subject, $register );
        if ( is_wp_error( $anchor ) ) return $anchor;
        return array( 'id' => $id, 'obligation' => $obligation, 'row_revision' => $row_revision,
            'key' => $key, 'stored' => $stored, 'register' => $register, 'woo' => $woo,
            'subject' => $subject, 'anchor' => $anchor );
    }

    private static function legal_review_response( $state ) {
        $register = $state['register'];
        $last = end( $register['events'] );
        $status = ! $last ? 'review_required' :
            ( $last['row_revision'] === $state['row_revision'] ? $last['assessment']['status'] : 'stale_review_required' );
        return self::no_store( array(
            'schema' => 1, 'mode' => 'legal_review', 'id' => $state['id'], 'obligation' => $state['obligation'],
            'source' => $state['woo'] ? 'woocommerce' : 'standalone',
            'row_revision' => $state['row_revision'], 'register_head' => $register['head'],
            'sequence' => count( $register['events'] ), 'status' => $status,
            'anchor' => $state['anchor'],
            'checkpoint' => array_merge( array( 'schema' => 1 ), $state['subject'], array(
                'sequence' => count( $register['events'] ), 'head' => $register['head'] ) ),
            'events' => array_slice( $register['events'], -20 ),
            'may_omit_from_feed' => false, 'legal_compliance_certified' => false,
        ) );
    }

    public static function read_legal_review( $request ) {
        $state = self::legal_review_state( $request );
        return is_wp_error( $state ) ? $state : self::legal_review_response( $state );
    }

    public static function read_woo_legal_review( $request ) {
        $state = self::legal_review_state( $request, true );
        return is_wp_error( $state ) ? $state : self::legal_review_response( $state );
    }

    public static function record_woo_legal_review( $request ) {
        return self::record_legal_review_internal( $request, true );
    }

    public static function record_legal_review( $request ) {
        return self::record_legal_review_internal( $request, false );
    }

    private static function record_legal_review_internal( $request, $woo ) {
        $state = self::legal_review_state( $request, $woo );
        if ( is_wp_error( $state ) ) return $state;
        $body = $request->get_body();
        $input = is_string( $body ) && strlen( $body ) <= 8192 ? json_decode( $body, true ) : null;
        if ( ! is_array( $input ) || count( $input ) !== 3 ||
            ! is_string( $input['row_revision'] ?? null ) || ! is_string( $input['register_head'] ?? null ) ||
            ! is_array( $input['facts'] ?? null ) ) {
            return new WP_Error( 'bazna_legal_input', 'Neispravna procjena.', array( 'status' => 400 ) );
        }
        if ( ! hash_equals( $state['row_revision'], $input['row_revision'] ) ||
            ! hash_equals( $state['register']['head'], $input['register_head'] ) ) {
            return new WP_Error( 'bazna_legal_conflict', 'Stavka ili registar je izmijenjen. Ponovite pregled.', array( 'status' => 409 ) );
        }
        $facts = $input['facts'];
        $text = array( 'reason', 'evidence', 'legal_act' );
        $boolean = array( 'consumer_offer', 'merchant_website', 'price_determined_by_legal_act',
            'restricted_consumer_group_or_payment', 'exclusive_individual_offer', 'consumer_specific_needs',
            'not_objectively_comparable', 'standard_comparable_price_element', 'dynamic_formation',
            'no_objectively_comparable_elements', 'cannot_link_elements_to_reference_date',
            'price_displayed_on_machine', 'intermediary_channel_only', 'selling_or_advertising_merchant_products' );
        foreach ( $facts as $name => $value ) {
            if ( in_array( $name, $text, true ) ) {
                if ( ! is_string( $value ) || strlen( $value ) > 800 || preg_match( '/[\x00-\x1f]/', $value ) ) {
                    return new WP_Error( 'bazna_legal_fact', 'Neispravna činjenica.', array( 'status' => 400 ) );
                }
            } elseif ( ! in_array( $name, $boolean, true ) || ! is_bool( $value ) ) {
                return new WP_Error( 'bazna_legal_fact', 'Neispravna činjenica.', array( 'status' => 400 ) );
            }
        }
        if ( ! is_string( $facts['reason'] ?? null ) || trim( $facts['reason'] ) === '' ||
            ! is_string( $facts['evidence'] ?? null ) || strlen( trim( $facts['evidence'] ) ) < 12 ||
            count( $state['register']['events'] ) >= 500 ) {
            return new WP_Error( 'bazna_legal_evidence', 'Potreban je dokumentirani dokaz ili pregled popunjenog registra.', array( 'status' => 400 ) );
        }
        $facts['item_id'] = $state['id'];
        $facts['reviewed_for'] = $state['obligation'];
        $assessment = Brendigo_Sidrena_Cijena_Legal::assessExemption( $facts, $state['obligation'] );
        $register = $state['register'];
        $event = array( 'sequence' => count( $register['events'] ) + 1, 'previous' => $register['head'],
            'id' => $state['id'], 'obligation' => $state['obligation'], 'row_revision' => $state['row_revision'],
            'operator_id' => get_current_user_id(), 'created_at' => gmdate( 'c' ),
            'facts' => $facts, 'assessment' => $assessment );
        if ( $woo ) $event['source'] = 'woocommerce';
        $event['hash'] = hash( 'sha256', wp_json_encode( $event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
        $register['events'][] = $event;
        $register['head'] = $event['hash'];
        global $wpdb;
        if ( null === $state['stored'] ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic first insert; invalidate caches below.
            $written = $wpdb->query( $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)",
                $state['key'], maybe_serialize( $register ), 'no'
            ) );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Byte-exact CAS; invalidate caches below.
            $written = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = BINARY %s",
                maybe_serialize( $register ), $state['key'], maybe_serialize( $state['stored'] )
            ) );
        }
        wp_cache_delete( $state['key'], 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        if ( 1 !== $written ) return new WP_Error( 'bazna_legal_conflict', 'Spremanje nije potvrđeno. Ponovno preuzmite registar.', array( 'status' => 409 ) );
        // Re-read the catalog so a concurrent price edit is reported as stale.
        return $woo ? self::read_woo_legal_review( $request ) : self::read_legal_review( $request );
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
