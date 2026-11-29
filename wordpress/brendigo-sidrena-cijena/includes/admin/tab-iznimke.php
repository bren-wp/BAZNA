<?php
/**
 * Private advisory legal review tab.
 * @package Brendigo_Sidrena_Cijena
 */
defined( 'ABSPATH' ) || exit;
if ( ! is_ssl() || ! Brendigo_Sidrena_Cijena_Plugin::current_user_can_manage() ) {
    echo '<p>' . esc_html__( 'Za pristup registru potrebna je ovlaštena HTTPS prijava.', 'brendigo-sidrena-cijena' ) . '</p>';
    return;
}
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only navigation; writes use admin-post and a nonce.
$review_id = isset( $_GET['review_id'] ) && is_string( $_GET['review_id'] ) ? sanitize_text_field( wp_unslash( $_GET['review_id'] ) ) : '';
$obligation = isset( $_GET['obligation'] ) && is_string( $_GET['obligation'] ) ? sanitize_key( wp_unslash( $_GET['obligation'] ) ) : 'display';
$review_page = isset( $_GET['review_page'] ) && is_string( $_GET['review_page'] ) ? max( 1, min( 100000, absint( $_GET['review_page'] ) ) ) : 1;
// phpcs:enable WordPress.Security.NonceVerification.Recommended
if ( ! in_array( $obligation, array( 'display', 'publication' ), true ) ) $obligation = 'display';
if ( ! preg_match( '/^[1-9][0-9]{0,11}$/D', $review_id ) ) $review_id = '';
$url = $this->get_settings_tab_url( 'iznimke' );
$woo = Brendigo_Sidrena_Cijena_Plugin::woocommerce_active();
$rows = $woo ? array() : Brendigo_Sidrena_Cijena_Catalog::instance()->all();
$reasons = array(
    'none' => 'Nema iznimke', 'regulated_price' => 'Cijena uređena posebnim propisom',
    'group_or_payment_discount' => 'Popust za skupinu potrošača ili način plaćanja',
    'personalized_price' => 'Individualno personalizirana cijena', 'dynamic_price' => 'Dinamički formirana neusporediva cijena',
    'vending_machine' => 'Cijena na automatu', 'intermediary_channel' => 'Posrednički kanal',
    'business_only' => 'Isključivo poslovni kupci', 'no_website' => 'Trgovac nema mrežnu stranicu',
);
$labels = array(
    'consumer_offer' => 'Ponuda je namijenjena potrošačima',
    'merchant_website' => 'Trgovac ima mrežnu stranicu',
    'price_determined_by_legal_act' => 'Poseban pravni akt određuje konkretnu cijenu',
    'restricted_consumer_group_or_payment' => 'Popust je ograničen na skupinu ili način plaćanja',
    'exclusive_individual_offer' => 'Ponuda je isključivo individualna',
    'consumer_specific_needs' => 'Cijena ovisi o posebnim potrebama potrošača',
    'not_objectively_comparable' => 'Cijena nije objektivno usporediva',
    'standard_comparable_price_element' => 'Postoje standardni usporedivi elementi cijene',
    'dynamic_formation' => 'Cijena se dinamički formira',
    'no_objectively_comparable_elements' => 'Nema objektivno usporedivih elemenata',
    'cannot_link_elements_to_reference_date' => 'Elemente nije moguće povezati s referentnim datumom',
    'price_displayed_on_machine' => 'Cijena je istaknuta na automatu',
    'intermediary_channel_only' => 'Radi se isključivo o posredničkom kanalu',
    'selling_or_advertising_merchant_products' => 'Posrednik prodaje ili oglašava proizvode trgovca',
);
$statuses = array(
    'required' => 'Obveza se primjenjuje', 'review_required' => 'Potrebna procjena',
    'stale_review_required' => 'Stavka je izmijenjena — potrebna nova procjena',
    'exemption_candidate' => 'Moguća iznimka — potrebna pravna potvrda',
    'scope_candidate' => 'Moguće izuzeće iz područja primjene — potrebna potvrda',
);
?>
<section class="sidrena-cijena-card">
    <h2>Zakonske iznimke</h2>
    <p>Procijenite konkretnu cijenu zasebno prema oba pravilnika NN 132/2026. Procjena ne uklanja stavku iz cjenika i nije pravna potvrda. U dokaz ne unosite osobne podatke.</p>
    <?php if ( '' === $review_id && $woo ) : ?>
        <p>Odaberite pojedinačni proizvod ili varijaciju u WooCommerce katalogu.</p>
        <a class="button button-primary" href="<?php echo esc_url( $this->get_settings_tab_url( 'proizvodi' ) ); ?>">Otvori katalog proizvoda</a>
    <?php elseif ( '' === $review_id ) : ?>
        <h3>Odaberite stavku</h3>
        <?php if ( ! $rows ) : ?><p>Nema stavki za procjenu.</p><?php endif; ?>
        <ul>
        <?php foreach ( array_slice( $rows, ( $review_page - 1 ) * 60, 60 ) as $row ) : ?>
            <li><a href="<?php echo esc_url( add_query_arg( 'review_id', (string) $row['id'], $url ) ); ?>"><?php echo esc_html( $row['naziv'] ); ?></a>
                <?php echo esc_html( (string) ($row['poslovnica'] ?? '') ); ?></li>
        <?php endforeach; ?>
        </ul>
        <?php if ( $review_page > 1 ) : ?><a class="button" href="<?php echo esc_url( add_query_arg( 'review_page', $review_page - 1, $url ) ); ?>">Prethodna stranica</a><?php endif; ?>
        <?php if ( $review_page * 60 < count( $rows ) ) : ?><a class="button" href="<?php echo esc_url( add_query_arg( 'review_page', $review_page + 1, $url ) ); ?>">Sljedeća stranica</a><?php endif; ?>
    <?php else :
        $request = new WP_REST_Request( 'GET' );
        $request->set_url_params( array( 'id' => $review_id, 'obligation' => $obligation ) );
        $response = $woo ? Brendigo_Sidrena_Cijena_Sync_Draft::read_woo_legal_review( $request )
            : Brendigo_Sidrena_Cijena_Sync_Draft::read_legal_review( $request );
        ?>
        <p><a class="button" href="<?php echo esc_url( $url ); ?>">Sve stavke</a></p>
        <?php if ( is_wp_error( $response ) ) : ?>
            <p role="alert">Procjena nije dostupna. Provjerite stavku i integritet registra.</p>
        <?php else :
            $state = $response->get_data();
            if ( $woo ) {
                $source = Brendigo_Sidrena_Cijena_Sync_Draft::read_woo_source( $request );
                if ( ! is_wp_error( $source ) ) echo '<h3>' . esc_html( $source->get_data()['source']['name'] ) . '</h3>';
            }
            foreach ( $rows as $row ) {
                if ( (string) $row['id'] === $review_id ) {
                    echo '<h3>' . esc_html( $row['naziv'] ) . '</h3>';
                    break;
                }
            }
            ?>
            <p>
            <?php foreach ( array( 'display' => 'Isticanje bazne cijene (1583)', 'publication' => 'Objava cjenika (1584)' ) as $key => $label ) : ?>
                <a class="button<?php echo $key === $obligation ? ' button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'review_id' => $review_id, 'obligation' => $key ), $url ) ); ?>"<?php if ( $key === $obligation ) : ?> aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
            <?php endforeach; ?>
            </p>
            <p role="status"><?php echo esc_html( $statuses[$state['status']] ?? 'Potrebna procjena' ); ?> · <?php echo esc_html( (string) $state['sequence'] ); ?> zapisa</p>
            <?php
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only fixed notice; never trust query parameters as persisted evidence.
            $notice = isset( $_GET['review_result'] ) && is_string( $_GET['review_result'] ) ? sanitize_key( wp_unslash( $_GET['review_result'] ) ) : '';
            if ( 'saved' === $notice ) echo '<p role="status">Zahtjev je obrađen. Provjerite posljednju procjenu u evidenciji.</p>';
            if ( 'unconfirmed' === $notice || 'invalid' === $notice ) echo '<p role="alert">Spremanje nije potvrđeno. Provjerite evidenciju i ponovite procjenu samo ako je potrebno.</p>';
            ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'bazna_legal_review' ); ?>
                <?php foreach ( array( 'action' => 'bazna_legal_review', 'review_id' => $review_id, 'obligation' => $obligation,
                    'row_revision' => $state['row_revision'], 'register_head' => $state['register_head'],
                    'review_source' => $woo ? 'woocommerce' : 'standalone' ) as $name => $value ) : ?>
                    <input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
                <?php endforeach; ?>
                <p><label>Osnova procjene <select name="reason" required><option value="">Odaberite</option>
                    <?php foreach ( $reasons as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
                </select></label></p>
                <p><label>Oznaka dokaza i obrazloženje <input class="regular-text" name="evidence" required minlength="12" maxlength="800"></label></p>
                <p><label>Poseban propis ili pravni akt (ako je primjenjivo) <input class="regular-text" name="legal_act" maxlength="500"></label></p>
                <?php foreach ( $labels as $key => $label ) : ?>
                    <p><label><?php echo esc_html( $label ); ?> <select name="facts[<?php echo esc_attr( $key ); ?>]"><option value="">Nije utvrđeno</option><option value="yes">Da</option><option value="no">Ne</option></select></label></p>
                <?php endforeach; ?>
                <?php $this->render_save_button( 'Spremi procjenu' ); ?>
            </form>
            <h3>Posljednje procjene</h3>
            <?php if ( ! $state['events'] ) : ?><p>Nema prethodnih procjena.</p><?php endif; ?>
            <?php foreach ( array_reverse( $state['events'] ) as $event ) : ?>
                <details><summary><?php echo esc_html( $event['created_at'] . ' — ' . ($statuses[$event['assessment']['status']] ?? 'Potrebna procjena') ); ?></summary>
                    <p><?php echo esc_html( $event['facts']['evidence'] ); ?></p>
                    <p><?php echo esc_html( $event['facts']['legal_act'] ?? '' ); ?></p>
                </details>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php endif; ?>
</section>
