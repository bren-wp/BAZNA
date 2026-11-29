<?php
/** Security, conflict and privacy contract for authenticated WP draft sync. */
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['sync_rows'] = array();
$GLOBALS['sync_lock'] = '';
$GLOBALS['sync_ssl'] = true;
$GLOBALS['sync_manager'] = true;
$GLOBALS['sync_woo'] = false;
$GLOBALS['sync_routes'] = array();

function sync_check( $ok, $message ) {
    if ( ! $ok ) { fwrite( STDERR, "FAIL: $message\n" ); exit( 1 ); }
}
class WP_Error {
    public $code;
    public $data;
    public function __construct( $code, $message = '', $data = array() ) {
        $this->code = $code; $this->data = $data;
    }
    public function get_error_code() { return $this->code; }
}
class WP_REST_Server {
    const READABLE = 'GET';
    const CREATABLE = 'POST';
}
class SyncResponse {
    public $data;
    public $headers = array();
    public function __construct( $data ) { $this->data = $data; }
    public function header( $key, $value ) { $this->headers[$key] = $value; }
    public function get_data() { return $this->data; }
}
class SyncRequest {
    private $body;
    private $route;
    public function __construct( $data, $route = array() ) { $this->body = json_encode( $data ); $this->route = $route; }
    public function get_header( $key ) { return strlen( $this->body ); }
    public function get_body() { return $this->body; }
    public function get_url_params() { return $this->route; }
    public function get_param( $name ) { return $this->route[$name] ?? json_decode( $this->body, true )[$name] ?? null; }
}
class Brendigo_Sidrena_Cijena_Plugin {
    public static function current_user_can_manage() { return $GLOBALS['sync_manager']; }
    public static function woocommerce_active() { return $GLOBALS['sync_woo']; }
}
class Brendigo_Sidrena_Cijena_Automation {
    public static $pending = array();
    public static function instance() { return new self(); }
    public function mark_pending( $reason ) { self::$pending[] = $reason; }
}
class Brendigo_Sidrena_Cijena_Catalog {
    const OPTION_KEY = 'sidrena_cijena_catalog';
    public static function instance() { return new self(); }
    public function all() { return $GLOBALS['sync_rows']; }
    public function refresh_for_sync() {}
    public function save( $rows ) {
        $before = $GLOBALS['sync_rows'];
        foreach ( $rows as $index => $row ) {
            if ( empty( $row['id'] ) ) { $rows[$index]['id'] = (string) ( $index + 1 ); }
            foreach ( $before as $old ) {
                if ( (string) $old['id'] === (string) $rows[$index]['id'] ) {
                    foreach ( array( 'sidrena_cijena', 'sidrena_datum', 'historical_source',
                            'reference_scope', 'historical_method' ) as $key ) {
                        if ( (string) ($old[$key] ?? '') !== (string) ($row[$key] ?? '') ) {
                            $rows[$index]['historical_verified'] = '';
                            break;
                        }
                    }
                }
            }
        }
        $GLOBALS['sync_rows'] = $rows;
        return $rows;
    }
}
class SyncDb {
    public $options = 'wp_options';
    public function prepare( $sql, ...$args ) { return json_encode( $args ); }
    public function query( $encoded ) {
        $args = json_decode( $encoded, true );
        if ( is_array( $args ) && strpos( $args[0], 'bazna_legal_review_v1_' ) === 0 ) {
            if ( isset( $GLOBALS['woo_intents'][$args[0]] ) ) return 0;
            $GLOBALS['woo_intents'][$args[0]] = unserialize( $args[1], ['allowed_classes' => false] );
            return 1;
        }
        if ( is_array( $args ) && isset($args[1]) && strpos( $args[1], 'bazna_legal_review_v1_' ) === 0 ) {
            if ( !isset($GLOBALS['woo_intents'][$args[1]]) || serialize($GLOBALS['woo_intents'][$args[1]]) !== $args[2] ) return 0;
            $GLOBALS['woo_intents'][$args[1]] = unserialize($args[0], ['allowed_classes' => false]);
            return 1;
        }
        if ( is_array( $args ) && strpos( $args[0], 'bazna_woo_intent_v1_' ) === 0 ) {
            if ( isset( $GLOBALS['woo_intents'][$args[0]] ) ) return 0;
            $GLOBALS['woo_intents'][$args[0]] = unserialize( $args[1], ['allowed_classes' => false] );
            return 1;
        }
        if ( is_array( $args ) && $args[0] === Brendigo_Sidrena_Cijena_Sync_Draft::LOCK_KEY &&
            $args[1] === $GLOBALS['sync_lock'] ) {
            $GLOBALS['sync_lock'] = '';
            return 1;
        }
        return 0;
    }
}
$GLOBALS['wpdb'] = new SyncDb();
function is_ssl() { return $GLOBALS['sync_ssl']; }
function home_url($path) { return 'https://primjer.hr' . $path; }
function wp_json_encode( $data, $options = 0 ) { return json_encode( $data, $options ); }
function rest_ensure_response( $data ) { return new SyncResponse( $data ); }
function register_rest_route( $ns, $route, $args ) { $GLOBALS['sync_routes'][$ns . $route] = $args; }
function wp_cache_delete( $key, $group ) {}
function get_option( $key, $fallback = '' ) {
    return Brendigo_Sidrena_Cijena_Sync_Draft::LOCK_KEY === $key ? $GLOBALS['sync_lock'] : ($GLOBALS['woo_intents'][$key] ?? $fallback);
}
function add_option( $key, $value, $deprecated = '', $autoload = false ) {
     if ( $GLOBALS['sync_lock'] !== '' ) { return false; }
    $GLOBALS['sync_lock'] = $value;
    return true;
}
class WC_Product {
    public function get_id() { return 7; }
    public function get_parent_id( $context ) { return $GLOBALS['woo_parent'] ?? 0; }
    public function is_type( $types ) { return in_array( $this->get_type(), $types, true ); }
    public function get_type() { return $GLOBALS['woo_type'] ?? 'simple'; }
    public function get_name( $context ) { return 'Primjer'; }
    public function get_regular_price( $context ) { return '12.00'; }
    public function get_sale_price( $context ) { return ''; }
    public function get_price( $context ) { return $GLOBALS['woo_price'] ?? '12.00'; }
    public function get_tax_class( $context ) { return ''; }
    public function get_tax_status( $context ) { return 'taxable'; }
    public function get_status( $context ) { return 'publish'; }
    public function get_date_on_sale_from( $context ) { return null; }
    public function get_date_on_sale_to( $context ) { return null; }
}
function wc_get_product( $id ) { return $id === 7 ? new WC_Product() : false; }
function current_user_can( $cap, $id ) { return $cap === 'edit_post' && $id === 7; }
function get_woocommerce_currency() { return 'EUR'; }
function wc_prices_include_tax() { return true; }
function get_current_user_id() { return 11; }
function maybe_serialize( $value ) { return serialize( $value ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
require_once __DIR__ . '/../wordpress/brendigo-sidrena-cijena/includes/class-sync-draft.php';
require_once __DIR__ . '/../wordpress/brendigo-sidrena-cijena/includes/class-legal.php';

$sync = 'Brendigo_Sidrena_Cijena_Sync_Draft';
$sync::register();
sync_check( isset( $GLOBALS['sync_routes']['brendigo-bazna/v1/sync/draft'] ), 'Only private sync route is registered' );
$routes = $GLOBALS['sync_routes']['brendigo-bazna/v1/sync/draft'];
sync_check( $routes[0]['permission_callback'] === array( $sync, 'authorize' ) &&
    $routes[1]['permission_callback'] === array( $sync, 'authorize' ), 'GET and POST both authorize' );
$GLOBALS['sync_ssl'] = false;
sync_check( $sync::authorize() instanceof WP_Error, 'Rejects HTTP even with logged-in user' );
$GLOBALS['sync_ssl'] = true;
$GLOBALS['sync_manager'] = false;
sync_check( $sync::authorize() instanceof WP_Error, 'Rejects unprivileged user' );
$GLOBALS['sync_manager'] = true;
$GLOBALS['sync_woo'] = true;
sync_check( $sync::authorize() instanceof WP_Error, 'WooCommerce source-of-truth not overwritten' );
$GLOBALS['sync_woo'] = false;
sync_check( true === $sync::authorize(), 'Authenticated HTTPS administrator allowed' );

$read = $sync::read();
sync_check( $read instanceof SyncResponse && $read->data['schema'] === 1 &&
    $read->data['mode'] === 'standalone_draft' && $read->data['rows'] === array(), 'Read current private draft' );
sync_check( false !== strpos( $read->headers['Cache-Control'], 'no-store' ), 'Never cache sensitive draft or evidence' );
$base = $read->data['revision'];
sync_check( hash('sha256', '[]') === $base, 'Deterministic initial revision' );
$create = array( 'expected_revision' => $base, 'operation' => 'upsert', 'id' => '',
    'row' => array( 'naziv' => 'Primjer', 'cijena_redovna' => '7,00',
        'sidrena_cijena' => '8,00', 'historical_verified' => 'yes' ) );
$invalid = $sync::write( new SyncRequest( $create ) );
sync_check( $invalid instanceof WP_Error && $invalid->code === 'bazna_sync_fields',
    'Clients cannot remotely set historical_verified' );
unset( $create['row']['historical_verified'] );
$created = $sync::write( new SyncRequest( $create ) );
sync_check( $created instanceof SyncResponse && $created->data['published'] === false &&
    count( $GLOBALS['sync_rows'] ) === 1 && $GLOBALS['sync_rows'][0]['historical_verified'] === '',
    'Creates private draft without documentary attestation or publication' );
sync_check( '' === $GLOBALS['sync_lock'], 'Atomic write releases lock after success' );
sync_check( Brendigo_Sidrena_Cijena_Automation::$pending === array( 'sync-draft' ), 'Remote draft edit is pending and never queued for public auto-release' );

$conflict = $sync::write( new SyncRequest( $create ) );
sync_check( $conflict instanceof WP_Error && $conflict->code === 'bazna_sync_conflict' &&
    $conflict->data['status'] === 409 && count( $GLOBALS['sync_rows'] ) === 1,
    'Stale version cannot overwrite newer draft' );
$revision = $created->data['revision'];
$edit = array( 'expected_revision' => $revision, 'operation' => 'upsert', 'id' => '1',
    'row' => array( 'naziv' => 'Izmijenjeni primjer', 'cijena_redovna' => '9,00' ) );
$changed = $sync::write( new SyncRequest( $edit ) );
sync_check( $changed instanceof SyncResponse && $GLOBALS['sync_rows'][0]['naziv'] === 'Izmijenjeni primjer' &&
    $GLOBALS['sync_rows'][0]['sidrena_cijena'] === '8,00', 'Patch retains unmentioned historical values' );
$GLOBALS['sync_lock'] = wp_json_encode( array( 'token' => 'other', 'until' => time() + 100 ) );
$locked = $sync::write( new SyncRequest( array_merge( $edit, array( 'expected_revision' => $changed->data['revision'] ) ) ) );
sync_check( $locked instanceof WP_Error && $locked->code === 'bazna_sync_locked', 'Concurrent writer is not overwritten' );
$GLOBALS['sync_lock'] = '';
$delete = array( 'expected_revision' => $changed->data['revision'], 'operation' => 'delete', 'id' => '1' );
sync_check( $sync::write( new SyncRequest( $delete ) ) instanceof WP_Error, 'Deletion requires confirmation' );
$delete['confirm_delete'] = true;
$deleted = $sync::write( new SyncRequest( $delete ) );
sync_check( $deleted instanceof SyncResponse && $GLOBALS['sync_rows'] === array(), 'Explicit delete updates only draft' );
$GLOBALS['sync_woo'] = true;
$source = $sync::read_woo_source( new SyncRequest( [], ['id' => '7'] ) );
sync_check( $source instanceof SyncResponse && $source->data['mode'] === 'woo_source_readonly' &&
    $source->data['writable'] === false && $source->data['legal_compliance_certified'] === false &&
    $source->data['source']['currency'] === 'EUR', 'Woo source is read-only and not a legal certification' );
$GLOBALS['woo_price'] = '13.00';
$changedSource = $sync::read_woo_source( new SyncRequest( [], ['id' => '7'] ) );
sync_check( $changedSource->data['revision'] !== $source->data['revision'], 'Changed source price invalidates revision' );
$GLOBALS['woo_parent'] = 8;
sync_check( $sync::read_woo_source( new SyncRequest( [], ['id' => '7'] ) ) instanceof WP_Error, 'Parent edit capability required' );
$GLOBALS['woo_parent'] = 0;
$GLOBALS['woo_type'] = 'variable';
sync_check( $sync::read_woo_source( new SyncRequest( [], ['id' => '7'] ) ) instanceof WP_Error, 'Variable group is not an editable price' );
sync_check( $sync::read_woo_source( new SyncRequest( [], ['id' => '8'] ) ) instanceof WP_Error, 'Unauthorized product rejected' );
$GLOBALS['woo_type'] = 'simple';
$GLOBALS['woo_price'] = '12.00';
$source = $sync::read_woo_source(new SyncRequest([], ['id' => '7']))->data;
$route = ['id' => '7', 'intent' => str_repeat('a', 32)];
$proposal = ['expected_revision' => $source['revision'], 'regular_price' => '14.50'];
$staged = $sync::stage_woo_intent(new SyncRequest($proposal, $route));
sync_check($staged instanceof SyncResponse && $staged->data['status'] === 'staged' &&
    $staged->data['applied'] === false && $GLOBALS['woo_price'] === '12.00', 'Stage never applies a live price');
$retry = $sync::stage_woo_intent(new SyncRequest($proposal, $route));
sync_check($retry->data['intent'] === $staged->data['intent'], 'Lost response retry recovers exact intent');
sync_check($sync::stage_woo_intent(new SyncRequest(array_replace($proposal, ['regular_price' => '19.99']), $route)) instanceof WP_Error, 'Cannot reuse intent ID for different change');
$GLOBALS['woo_price'] = '13.00';
$review = $sync::read_woo_intent(new SyncRequest([], $route));
sync_check($review->data['status'] === 'source_changed' && $review->data['applied'] === false, 'External source change detected without rollback or overwrite');
sync_check($sync::stage_woo_intent(new SyncRequest($proposal, array_replace($route, ['intent' => str_repeat('b', 32)]))) instanceof WP_Error, 'Stale proposal rejected');
$storedKey = 'bazna_woo_intent_v1_7_' . $route['intent'];
$storedIntent = $GLOBALS['woo_intents'][$storedKey];
$GLOBALS['woo_intents'][$storedKey]['regular_price'] = '99.99';
sync_check($sync::read_woo_intent(new SyncRequest([], $route)) instanceof WP_Error, 'Tampered proposal rejected');
$GLOBALS['woo_intents'][$storedKey] = $storedIntent;
$GLOBALS['sync_manager'] = false;
sync_check($sync::read_woo_intent(new SyncRequest([], $route)) instanceof WP_Error, 'Intent recovery requires permissions');
echo "PASS: BAZNA private sync, source revisions, immutable Woo intent and recovery\n";

$GLOBALS['sync_woo'] = false;
$GLOBALS['sync_manager'] = true;
$GLOBALS['sync_rows'] = [['id' => '1', 'naziv' => 'Roba', 'cijena_redovna' => '12,00']];
$route = ['id' => '1', 'obligation' => 'display'];
$state = $sync::read_legal_review(new SyncRequest([], $route))->data;
$input = ['row_revision' => $state['row_revision'], 'register_head' => $state['register_head'],
    'facts' => ['reason' => 'none', 'evidence' => 'Provjera dokumentacije trgovca', 'consumer_offer' => true]];
$record = $sync::record_legal_review(new SyncRequest($input, $route));
sync_check($record instanceof SyncResponse && $record->data['sequence'] === 1 &&
    $record->data['status'] === 'required' && $record->data['may_omit_from_feed'] === false, 'Private legal assessment saved');
sync_check($sync::record_legal_review(new SyncRequest($input, $route)) instanceof WP_Error, 'Stale register append rejected');
$input['register_head'] = $record->data['register_head'];
$second = $sync::record_legal_review(new SyncRequest($input, $route));
sync_check($second instanceof SyncResponse && $second->data['sequence'] === 2, 'CAS append preserves both events');
$publication = $sync::read_legal_review(new SyncRequest([], ['id'=>'1','obligation'=>'publication']));
sync_check($publication->data['sequence'] === 0, 'Display and publication separate');
$GLOBALS['sync_rows'][0]['cijena_redovna'] = '15,00';
sync_check($sync::read_legal_review(new SyncRequest([], $route))->data['status'] === 'stale_review_required', 'Changed row requires new review');
$key = 'bazna_legal_review_v1_1_display';
$original = $GLOBALS['woo_intents'][$key];
$GLOBALS['woo_intents'][$key]['events'][0]['facts']['evidence'] = 'Izmjena';
sync_check($sync::read_legal_review(new SyncRequest([], $route)) instanceof WP_Error, 'Corrupt legal evidence rejected');
$GLOBALS['woo_intents'][$key] = $original;
$GLOBALS['sync_manager'] = false;
sync_check($sync::read_legal_review(new SyncRequest([], $route)) instanceof WP_Error, 'Private register requires authorization');
echo "PASS: standalone WordPress persistent legal review and atomic append\n";

$native = ['review_id' => '1', 'obligation' => 'display', 'row_revision' => str_repeat('a',64),
    'register_head' => str_repeat('b',64), 'reason' => 'none', 'evidence' => 'Oznaka dokumentiranog dokaza',
    'legal_act' => '', 'facts' => ['consumer_offer'=>'yes','merchant_website'=>'no','dynamic_formation'=>'']];
$converted = $sync::form_review_payload($native);
sync_check($converted['body']['facts']['consumer_offer'] === true &&
    $converted['body']['facts']['merchant_website'] === false &&
    !isset($converted['body']['facts']['dynamic_formation']), 'Native form preserves tri-state facts');
sync_check($sync::form_review_payload(array_replace($native, ['review_id'=>['1']])) instanceof WP_Error, 'Native form rejects array identity');
sync_check($sync::form_review_payload(array_replace($native, ['facts'=>['reason'=>'yes']])) instanceof WP_Error, 'Native form rejects text-field override');
sync_check($sync::form_review_payload(array_replace($native, ['facts'=>['consumer_offer'=>'true']])) instanceof WP_Error, 'Native form rejects unknown boolean encoding');
echo "PASS: native regulatory form request conversion\n";

class Brendigo_Sidrena_Cijena_Product_Meta {
    public static function instance() { return new self(); }
    public function get_price($id) { return $GLOBALS['woo_base'] ?? '8.00'; }
    public function get_date($id) { return '2026-09-10'; }
    public function get_historical_source($id) { return 'Dokaz'; }
    public function get_reference_scope($id) { return 'general_goods_services'; }
    public function get_historical_method($id) { return 'reference_day'; }
    public function is_historical_verified($id) { return true; }
    public function get_cjenik_visibility($id) { return 'auto'; }
}
$GLOBALS['sync_manager'] = true;
$GLOBALS['sync_woo'] = true;
$GLOBALS['woo_type'] = 'simple';
$GLOBALS['woo_parent'] = 0;
$GLOBALS['woo_price'] = '12.00';
$route = ['id'=>'7','obligation'=>'display'];
$state = $sync::read_woo_legal_review(new SyncRequest([], $route))->data;
sync_check($state['source'] === 'woocommerce' && $state['sequence'] === 0, 'Woo native subject uses separate register');
$input = ['row_revision'=>$state['row_revision'], 'register_head'=>$state['register_head'],
    'facts'=>['reason'=>'none','evidence'=>'Provjera dokumentacije trgovca','consumer_offer'=>true]];
$record = $sync::record_woo_legal_review(new SyncRequest($input, $route));
sync_check($record instanceof SyncResponse && $record->data['sequence'] === 1 &&
    $record->data['events'][0]['source'] === 'woocommerce' && $record->data['may_omit_from_feed'] === false, 'Woo legal evidence stored privately');
sync_check($GLOBALS['woo_price'] === '12.00', 'Woo legal review cannot change live price');
$GLOBALS['woo_base'] = '9.00';
sync_check($sync::read_woo_legal_review(new SyncRequest([], $route))->data['status'] === 'stale_review_required', 'Changed base evidence invalidates assessment');
sync_check($sync::read_woo_legal_review(new SyncRequest(['id'=>'7'], ['id'=>'8','obligation'=>'display'])) instanceof WP_Error, 'Body cannot override unauthorized URL subject');
$GLOBALS['woo_parent'] = 8;
sync_check($sync::read_woo_legal_review(new SyncRequest([], $route)) instanceof WP_Error, 'Parent permission required');
$GLOBALS['woo_parent'] = 0;
$GLOBALS['sync_woo'] = false;
$GLOBALS['sync_rows'] = [['id'=>'7','naziv'=>'Manual','cijena_redovna'=>'10,00']];
sync_check($sync::read_legal_review(new SyncRequest([], $route))->data['sequence'] === 0, 'Woo and standalone IDs cannot share history');
echo "PASS: native Woo legal review, source isolation and stale evidence\n";

$private = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
sync_check($private !== false, 'Generate test-only witness key');
$public = openssl_pkey_get_details($private)['key'];
$subject = ['site'=>'https://primjer.hr/','source'=>'standalone','id'=>'1','obligation'=>'display'];
$checkpoint = array_merge(['schema'=>1], $subject, ['sequence'=>1,'head'=>$original['events'][0]['hash']]);
$payload = json_encode($checkpoint);
sync_check(openssl_sign($payload,$signature,$private,OPENSSL_ALGO_SHA256), 'Sign independent fixture');
$envelope = ['payload'=>base64_encode($payload),'signature'=>base64_encode($signature)];
sync_check($sync::verify_signed_checkpoint($envelope,$public,$subject,$original)['sequence'] === 1,
    'Accept signed trusted prefix with later valid append');
$empty = ['events'=>[], 'head'=>str_repeat('0',64)];
sync_check($sync::verify_signed_checkpoint($envelope,$public,$subject,$empty) instanceof WP_Error, 'Reject rolled back register');
sync_check($sync::verify_signed_checkpoint($envelope,$public,array_replace($subject,['source'=>'woocommerce']),$original) instanceof WP_Error, 'Reject cross-source replay');
sync_check($sync::verify_signed_checkpoint($envelope,$public,array_replace($subject,['site'=>'https://other.example/']),$original) instanceof WP_Error, 'Reject cross-site replay');
$envelope['payload'] = base64_encode(str_replace('display','publication',$payload));
sync_check($sync::verify_signed_checkpoint($envelope,$public,$subject,$original) instanceof WP_Error, 'Reject modified signed checkpoint');
echo "PASS: independently signed checkpoint, rollback and identity verification\n";
