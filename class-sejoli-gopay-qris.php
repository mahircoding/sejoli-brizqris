<?php

use Carbon_Fields\Field;
use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Sejoli Gopay QRIS Payment Gateway
 *
 * Integrates Gopay QRIS Payment API as a payment gateway for Sejoli.
 * Supports configurable Base URL & Secret Key, SHA-512 webhook signature
 * verification, and amount matching.
 *
 * @since   1.0.0
 */
final class SejoliGopayQris extends \SejoliSA\Payment {

    /**
     * Unique code for order price modification
     * @since   1.0.0
     * @var     float
     */
    protected $unique_code = 0.0;

    /**
     * Order price
     * @since   1.0.0
     * @var     float
     */
    protected $order_price = 0.0;

    /**
     * Surcharge fee
     * @since   1.0.0
     * @var     float
     */
    protected $surcharge_fee = 0.0;

    /**
     * Prevent double method calling
     * @since   1.0.0
     * @var     boolean
     */
    protected $is_called = false;

    /**
     * Payment method options
     * @since   1.0.0
     * @var     array
     */
    protected $method_options = array();

    /**
     * Table name for transaction log
     * @since   1.0.0
     * @var     string
     */
    protected $table = 'sejolisa_gopay_qris_transaction';

    /**
     * Constructor
     * @since   1.0.0
     */
    public function __construct() {

        global $wpdb;

        $this->id             = 'gopay-qris';
        $this->name           = __( 'Gopay QRIS', 'sejoli-gopay-qris-payment' );
        $this->title          = __( 'Gopay QRIS', 'sejoli-gopay-qris-payment' );
        $this->description    = __( 'Pembayaran melalui Gopay QRIS.', 'sejoli-gopay-qris-payment' );
        $this->table          = $wpdb->prefix . $this->table;
        $this->method_options = array(
            'QRIS' => __( 'QRIS', 'sejoli' ),
        );

        // Register endpoints and hooks
        add_action( 'init',                             array( $this, 'set_endpoint' ),               1 );
        add_action( 'rest_api_init',                    array( $this, 'register_rest_routes' ),       1 );
        add_action( 'admin_init',                       array( $this, 'register_transaction_table' ), 1 );
        add_filter( 'query_vars',                       array( $this, 'set_query_vars' ),           100 );
        add_filter( 'sejoli/payment/payment-options',   array( $this, 'add_payment_options' ),      100 );
        add_action( 'parse_query',                      array( $this, 'check_parse_query' ),        100 );
        add_action( 'sejoli/thank-you/render',          array( $this, 'check_for_redirect' ),                  1 );
        add_action( 'sejoli/order/new',                 array( $this, 'save_unique_code' ),                    999 );
        add_filter( 'sejoli/email/template-directory',    array( $this, 'set_notification_template_directory' ), 100, 4 );
        add_filter( 'sejoli/whatsapp/template-directory', array( $this, 'set_notification_template_directory' ), 100, 4 );
    }

    // =========================================================================
    // DATABASE (Transaction Table)
    // =========================================================================

    /**
     * Register transaction table
     * Hooked via action admin_init, priority 1
     * @since   1.0.0
     * @return  void
     */
    public function register_transaction_table() {

        if ( ! Capsule::schema()->hasTable( $this->table ) ) {

            Capsule::schema()->create( $this->table, function( $table ) {
                $table->increments( 'ID' );
                $table->datetime( 'created_at' );
                $table->datetime( 'last_check' )->default( '0000-00-00 00:00:00' );
                $table->integer( 'order_id' );
                $table->string( 'payment_id' )->nullable();
                $table->integer( 'unique_code' )->default( 0 );
                $table->string( 'status' );
                $table->text( 'detail' )->nullable();
            });
        } elseif ( ! Capsule::schema()->hasColumn( $this->table, 'unique_code' ) ) {

            Capsule::schema()->table( $this->table, function( $table ) {
                $table->integer( 'unique_code' )->default( 0 )->after( 'payment_id' );
            });
        }
    }

    /**
     * Check existing transaction data by order ID
     * @since   1.0.0
     * @param   int          $order_id
     * @return  false|object|null
     */
    protected function check_data_table( int $order_id ) {

        return Capsule::table( $this->table )
            ->where( array( 'order_id' => $order_id ) )
            ->first();
    }

    /**
     * Add new transaction record
     * @since   1.0.0
     * @param   int    $order_id
     * @param   string $payment_id
     * @return  void
     */
    protected function add_to_table( int $order_id, string $payment_id = '', int $unique_code = 0 ) {

        Capsule::table( $this->table )
            ->insert( array(
                'created_at'  => current_time( 'mysql' ),
                'last_check'  => '0000-00-00 00:00:00',
                'order_id'    => $order_id,
                'payment_id'  => $payment_id,
                'unique_code' => $unique_code,
                'status'      => 'pending',
            ) );
    }

    /**
     * Update transaction status
     * @since   1.0.0
     * @param   int    $order_id
     * @param   string $status
     * @return  void
     */
    protected function update_status( $order_id, $status ) {

        Capsule::table( $this->table )
            ->where( array( 'order_id' => $order_id ) )
            ->update( array(
                'status'     => $status,
                'last_check' => current_time( 'mysql' ),
            ) );
    }

    /**
     * Update transaction detail (serialized API response)
     * @since   1.0.0
     * @param   int   $order_id
     * @param   array $detail
     * @return  void
     */
    protected function update_detail( $order_id, $detail ) {

        Capsule::table( $this->table )
            ->where( array( 'order_id' => $order_id ) )
            ->update( array(
                'detail' => serialize( $detail ),
            ) );
    }

    /**
     * Update payment_id in transaction table
     * @since   1.0.0
     * @param   int    $order_id
     * @param   string $payment_id
     * @return  void
     */
    protected function update_payment_id( $order_id, $payment_id ) {

        Capsule::table( $this->table )
            ->where( array( 'order_id' => $order_id ) )
            ->update( array( 'payment_id' => $payment_id ) );
    }

    // =========================================================================
    // ENDPOINT REWRITE RULES
    // =========================================================================

    /**
     * Register custom URL endpoint for Gopay QRIS callbacks
     * Hooked via action init, priority 1
     * URLs:
     *   /gopay-qris/process  — Webhook callback (POST)
     *   /gopay-qris/return   — Return URL after payment (GET)
     * @since   1.0.0
     * @return  void
     */
    public function set_endpoint() {

        add_rewrite_rule( '^gopay-qris/([^/]*)/?', 'index.php?gopay-qris-method=1&action=$matches[1]', 'top' );

        flush_rewrite_rules( false );
    }

    /**
     * Add custom query var for Gopay QRIS endpoint
     * Hooked via filter query_vars, priority 100
     * @since   1.0.0
     * @param   array $vars
     * @return  array
     */
    public function set_query_vars( $vars ) {

        $vars[] = 'gopay-qris-method';

        return $vars;
    }

    /**
     * Route Gopay QRIS endpoint requests to appropriate handler
     * Hooked via action parse_query, priority 100
     * @since   1.0.0
     * @return  void
     */
    public function check_parse_query() {

        global $wp_query;

        if ( is_admin() || $this->is_called ) {
            return;
        }

        if (
            isset( $wp_query->query_vars['gopay-qris-method'] ) &&
            isset( $wp_query->query_vars['action'] ) &&
            ! empty( $wp_query->query_vars['action'] )
        ) {
            if ( 'process' === $wp_query->query_vars['action'] ) {
                $this->is_called = true;
                $this->process_callback();
            } elseif ( 'return' === $wp_query->query_vars['action'] ) {
                $this->is_called = true;
                $this->receive_return();
            }
        }
    }

    // =========================================================================
    // REST API ROUTES (Webhook endpoint)
    // =========================================================================

    /**
     * Register REST API route for Gopay QRIS webhook
     * URL: /wp-json/sejoli-gopay-qris/v1/webhook
     * @since   1.0.0
     * @return  void
     */
    public function register_rest_routes() {

        register_rest_route( 'sejoli-gopay-qris/v1', '/webhook', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'rest_webhook_handler' ),
            'permission_callback' => '__return_true',
        ) );
    }

    /**
     * REST API webhook handler — delegates to process_callback()
     * @since   1.0.0
     * @param   WP_REST_Request $request
     * @return  WP_REST_Response
     */
    public function rest_webhook_handler( $request ) {

        $result = $this->process_callback( true, (string) $request->get_body() );

        return new WP_REST_Response( $result['body'], $result['code'] );
    }

    // =========================================================================
    // ADMIN SETTINGS (Carbon Fields)
    // =========================================================================

    /**
     * Return Carbon Fields setup for Gopay QRIS settings
     * @since   1.0.0
     * @return  array
     */
    public function get_setup_fields() {

        $conditional_active = array(
            array(
                'field' => 'gopay_qris_active',
                'value' => true,
            ),
        );

        return array(

            Field::make( 'separator', 'sep_gopay_qris_transaction_setting', __( 'Pengaturan Gopay QRIS', 'sejoli-gopay-qris-payment' ) ),

            Field::make( 'checkbox', 'gopay_qris_active', __( 'Aktifkan metode transaksi ini', 'sejoli-gopay-qris-payment' ) )
                ->set_option_value( 'yes' ),

            Field::make( 'text', 'gopay_qris_base_url', __( 'Base URL', 'sejoli-gopay-qris-payment' ) )
                ->set_required( true )
                ->set_attribute( 'placeholder', 'http://localhost:3000' )
                ->set_help_text( __( 'Masukkan Base URL server API Gopay QRIS (contoh: http://localhost:3000 atau https://pay.domainanda.com).', 'sejoli-gopay-qris-payment' ) )
                ->set_conditional_logic( $conditional_active ),

            Field::make( 'text', 'gopay_qris_secret_key', __( 'Secret Key', 'sejoli-gopay-qris-payment' ) )
                ->set_required( true )
                ->set_attribute( 'placeholder', 'sk_live_...' )
                ->set_help_text( __( 'Masukkan Secret Key API Gopay QRIS (simpan di server, jangan di browser).', 'sejoli-gopay-qris-payment' ) )
                ->set_conditional_logic( $conditional_active ),

            Field::make( 'text', 'gopay_qris_unique_code', __( 'Maksimal kode unik', 'sejoli' ) )
                ->set_attribute( 'type', 'number' )
                ->set_attribute( 'min', 1 )
                ->set_attribute( 'max', 999 )
                ->set_default_value( 999 )
                ->set_required( true )
                ->set_width( 50 )
                ->set_conditional_logic( $conditional_active ),

            Field::make( 'select', 'gopay_qris_operation', __( 'Pengoperasian kode unik', 'sejoli' ) )
                ->set_width( 50 )
                ->set_options( array(
                    ''        => __( 'Tidak ada pengoperasian', 'sejoli' ),
                    'added'   => __( 'Total nilai belanja ditambahkan kode unik', 'sejoli' ),
                    'reduced' => __( 'Total nilai belanja dikurangi kode unik', 'sejoli' ),
                ) )
                ->set_default_value( 'added' )
                ->set_conditional_logic( $conditional_active ),

            Field::make( 'separator', 'sep_gopay_qris_payment_method', __( 'Pilih metode pembayaran', 'sejoli' ) )
                ->set_conditional_logic( $conditional_active ),

            Field::make( 'set', 'gopay_qris_payment_method', __( 'Metode pembayaran', 'sejoli' ) )
                ->set_required( true )
                ->set_options( $this->method_options )
                ->set_help_text( __( 'Wajib memilih minimal satu metode pembayaran.', 'sejoli' ) )
                ->set_conditional_logic( $conditional_active ),

            Field::make( 'separator', 'sep_gopay_qris_callback', __( 'Webhook & Return URL', 'sejoli-gopay-qris-payment' ) )
                ->set_conditional_logic( $conditional_active ),

            Field::make( 'html', 'gopay_qris_url_callback', __( 'Webhook / Callback URL', 'sejoli-gopay-qris-payment' ) )
                ->set_html(
                    __( 'Webhook URL berikut otomatis dikirim saat membuat tagihan (atau dapat disalin ke dashboard):', 'sejoli-gopay-qris-payment' ) . '<br />' .
                    '<strong>' . esc_html( rest_url( 'sejoli-gopay-qris/v1/webhook' ) ) . '</strong><br />' .
                    __( 'Alternatif URL:', 'sejoli-gopay-qris-payment' ) . ' <code>' . esc_html( site_url( '/gopay-qris/process' ) ) . '</code><br /><br />' .
                    __( 'Return URL:', 'sejoli-gopay-qris-payment' ) . ' <code>' . esc_html( site_url( '/gopay-qris/return' ) ) . '</code>'
                )
                ->set_conditional_logic( $conditional_active ),
        );
    }

    /**
     * Get setup values from Carbon Fields
     * @since   1.0.0
     * @return  array
     */
    protected function get_setup_values() {

        $base_url   = untrailingslashit( trim( (string) carbon_get_theme_option( 'gopay_qris_base_url' ) ) );
        $secret_key = trim( (string) carbon_get_theme_option( 'gopay_qris_secret_key' ) );

        return array(
            'base_url'    => $base_url,
            'secret_key'  => $secret_key,
            'request_url' => $base_url . '/api/create-payment',
            'webhook_url' => rest_url( 'sejoli-gopay-qris/v1/webhook' ),
        );
    }

    // =========================================================================
    // PAYMENT OPTIONS (Checkout Page)
    // =========================================================================

    /**
     * Add Gopay QRIS payment option to Sejoli checkout
     * Hooked via filter sejoli/payment/payment-options, priority 100
     * @since   1.0.0
     * @param   array $options
     * @return  array
     */
    public function add_payment_options( array $options ) {

        $active = boolval( carbon_get_theme_option( 'gopay_qris_active' ) );

        if ( true === $active ) {

            $methods = carbon_get_theme_option( 'gopay_qris_payment_method' );

            if ( is_array( $methods ) ) {
                foreach ( $methods as $method_id ) {
                    $key = 'gopay-qris:::' . $method_id;

                    if ( 'QRIS' === $method_id ) {
                        $options[ $key ] = array(
                            'label' => $this->method_options[ $method_id ],
                            'image' => SEJOLI_GOPAY_QRIS_URL . 'img/qris.png',
                        );
                    }
                }
            }
        }

        return $options;
    }

    // =========================================================================
    // ORDER PRICE & META
    // =========================================================================

    /**
     * Calculate unique code from Sejoli transaction table and adjust order_price
     * @since   1.0.0
     * @return  void
     */
    protected function check_unique_code() {

        $operation = carbon_get_theme_option( 'gopay_qris_operation' );

        if ( '' !== $operation && null !== $operation ) {
            $latest_id = Capsule::table( $this->table )
                ->select( 'ID' )
                ->orderBy( 'ID', 'desc' )
                ->first();

            $max_unique_code   = floatval( carbon_get_theme_option( 'gopay_qris_unique_code' ) );
            $max_unique_code   = ( $max_unique_code > 0 ) ? $max_unique_code : 999;
            $this->unique_code = ( null === $latest_id ) ? 1 : ( $latest_id->ID + 1 );

            while ( $max_unique_code < $this->unique_code ) {
                $this->unique_code -= $max_unique_code;
            }

            if ( 'added' === $operation ) {
                $this->order_price += $this->unique_code;
            } else {
                $this->order_price -= $this->unique_code;
            }
        }
    }

    /**
     * Set order price with Sejoli unique code
     * Hooked via filter sejoli/order/grand-total
     * @since   1.0.0
     * @param   float $price
     * @param   array $order_data
     * @return  float
     */
    public function set_price( float $price, array $order_data ) {

        if ( 0.0 !== $price ) {
            $disable_wallet    = boolval( sejolisa_carbon_get_post_meta( $order_data['product_id'], 'deactivate_wallet' ) );
            $using_wallet_only = boolval( sejolisa_carbon_get_post_meta( $order_data['product_id'], 'buy_using_wallet_only' ) );

            $this->order_price = $price;

            if ( false === $disable_wallet && true === $using_wallet_only ) {
                return floatval( $this->order_price );
            }

            $this->check_unique_code();

            return floatval( $this->order_price );
        }

        return $price;
    }

    /**
     * Set transaction fee (unique code) for checkout display
     * @since   1.0.0
     * @param   array $order_data
     * @return  string|float|void
     */
    public function add_transaction_fee( array $order_data ) {

        $operation = carbon_get_theme_option( 'gopay_qris_operation' );

        if ( empty( $operation ) || empty( $this->unique_code ) ) {
            return;
        }

        return ( 'added' === $operation ) ? $this->unique_code : '-' . $this->unique_code;
    }

    /**
     * Save unique code immediately when a new order is created
     * Hooked via action sejoli/order/new, priority 999
     * @since   1.0.0
     * @param   array $order_data
     * @return  void
     */
    public function save_unique_code( array $order_data ) {

        if ( 'gopay-qris' === $order_data['payment_gateway'] && ! empty( $this->unique_code ) ) {
            $order_id = intval( $order_data['ID'] );
            if ( null === $this->check_data_table( $order_id ) ) {
                $this->add_to_table( $order_id, '', intval( $this->unique_code ) );
            }
        }
    }

    /**
     * Set order meta data for Gopay QRIS transactions
     * Hooked via filter sejoli/order/meta-data, priority 100
     * @since   1.0.0
     * @param   array $meta_data
     * @param   array $order_data
     * @param   mixed $payment_subtype
     * @return  array
     */
    public function set_meta_data( array $meta_data, array $order_data, $payment_subtype ) {

        $meta_data['gopay-qris'] = array(
            'payment_id'               => '',
            'payment_method_type_code' => $payment_subtype,
            'unique_code'              => $this->unique_code,
            'unique_key'               => substr( md5( wp_rand( 0, 1000 ) ), 0, 16 ),
        );

        return $meta_data;
    }

    /**
     * Set payment info to order data
     * @since   1.0.0
     * @param   array $order_data
     * @return  array
     */
    public function set_payment_info( array $order_data ) {

        return array(
            'bank' => 'gopay-qris',
        );
    }

    // =========================================================================
    // CREATE PAYMENT (API Request to Gopay QRIS)
    // =========================================================================

    /**
     * Send create-payment request to Gopay QRIS API and handle redirect
     * @since   1.0.0
     * @param   array $order Order data
     * @return  void
     */
    protected function setup_gopay_qris_data( array $order ) {

        $setup         = $this->get_setup_values();
        $redirect_link = '';
        $create_new    = false;
        $data_order    = $this->check_data_table( $order['ID'] );

        if ( null === $data_order ) {
            $create_new = true;
        } else {
            $detail = ! empty( $data_order->detail ) ? unserialize( $data_order->detail ) : array();

            if ( ! is_array( $detail ) || empty( $detail['checkout_url'] ) ) {
                $create_new = true;
            } else {
                $redirect_link = $detail['checkout_url'];
            }
        }

        if ( true === $create_new ) {

            if ( empty( $setup['base_url'] ) || empty( $setup['secret_key'] ) ) {
                wp_die(
                    esc_html__( 'Konfigurasi Base URL atau Secret Key Gopay QRIS belum diisi di pengaturan.', 'sejoli-gopay-qris-payment' ),
                    esc_html__( 'Konfigurasi belum lengkap', 'sejoli-gopay-qris-payment' )
                );
            }

            $return_url = add_query_arg(
                array(
                    'order_id'   => $order['ID'],
                    'unique_key' => isset( $order['meta_data']['gopay-qris']['unique_key'] ) ? $order['meta_data']['gopay-qris']['unique_key'] : '',
                ),
                site_url( '/gopay-qris/return' )
            );

            $params = array(
                'nominal'         => intval( $order['grand_total'] ),
                'order_id'        => strval( $order['ID'] ),
                'webhook_url'     => $setup['webhook_url'],
                'redirect_url'    => $return_url,
                'auto_redirect'   => true,
                'redirect_delay'  => 5,
                'use_unique_code' => false,
            );

            $ch = curl_init( $setup['request_url'] );
            curl_setopt_array( $ch, array(
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_HTTPHEADER     => array(
                    'Authorization: Bearer ' . $setup['secret_key'],
                    'Content-Type: application/json',
                ),
                CURLOPT_POSTFIELDS     => wp_json_encode( $params ),
            ) );

            $raw_respond = curl_exec( $ch );
            $http_code   = intval( curl_getinfo( $ch, CURLINFO_HTTP_CODE ) );
            $curl_error  = curl_error( $ch );
            curl_close( $ch );

            $request = json_decode( (string) $raw_respond, true );

            if ( ! empty( $request['success'] ) && ! empty( $request['data'] ) ) {

                $data       = $request['data'];
                $payment_id = isset( $data['payment_id'] ) ? strval( $data['payment_id'] ) : '';

                $checkout_url = '';
                foreach ( array( 'checkout_url', 'payment_url', 'invoice_url' ) as $url_key ) {
                    if ( ! empty( $data[ $url_key ] ) ) {
                        $checkout_url = $data[ $url_key ];
                        break;
                    }
                }

                if ( empty( $checkout_url ) ) {
                    wp_die(
                        esc_html__( 'URL pembayaran tidak ditemukan pada respons server Gopay QRIS.', 'sejoli-gopay-qris-payment' ),
                        esc_html__( 'Terjadi kesalahan', 'sejoli-gopay-qris-payment' )
                    );
                }

                $data['checkout_url'] = $checkout_url;

                do_action( 'sejoli/log/write', 'success-gopay-qris', $data );

                $sejoli_unique_code = isset( $order['meta_data']['gopay-qris']['unique_code'] )
                    ? intval( $order['meta_data']['gopay-qris']['unique_code'] )
                    : 0;

                if ( null === $data_order ) {
                    $this->add_to_table( $order['ID'], $payment_id, $sejoli_unique_code );
                } else {
                    $this->update_payment_id( $order['ID'], $payment_id );
                }
                $this->update_detail( $order['ID'], $data );

                sejolisa_update_order_meta_data( $order['ID'], array(
                    'gopay-qris' => array(
                        'payment_id'   => $payment_id,
                        'amount'       => isset( $data['amount'] ) ? intval( $data['amount'] ) : intval( $order['grand_total'] ),
                        'checkout_url' => $checkout_url,
                    ),
                ) );

                $redirect_link = $checkout_url;

            } else {

                $error_data = array(
                    'http_code'   => $http_code,
                    'response'    => $request,
                    'curl_error'  => $curl_error,
                    'raw_respond' => $raw_respond,
                    'params'      => $params,
                );

                do_action( 'sejoli/log/write', 'error-gopay-qris', $error_data );

                if ( is_array( $request ) && ! empty( $request['message'] ) ) {
                    $error_message = $request['message'];
                } elseif ( is_array( $request ) && ! empty( $request['error'] ) ) {
                    $error_message = $request['error'];
                } elseif ( ! empty( $curl_error ) ) {
                    $error_message = $curl_error;
                } else {
                    $error_message = __( 'Terjadi kesalahan saat membuat tagihan Gopay QRIS. Silahkan kontak pemilik website ini.', 'sejoli-gopay-qris-payment' );
                }

                wp_die(
                    esc_html( $error_message ),
                    esc_html__( 'Terjadi kesalahan', 'sejoli-gopay-qris-payment' )
                );
            }
        }

        wp_redirect( $redirect_link );
        exit;
    }

    // =========================================================================
    // THANK-YOU PAGE HANDLER (Redirect to Gopay QRIS)
    // =========================================================================

    /**
     * Check if current order uses Gopay QRIS and redirect to payment page
     * Hooked via action sejoli/thank-you/render, priority 1
     * @since   1.0.0
     * @param   array $order Order data
     * @return  void
     */
    public function check_for_redirect( array $order ) {

        if (
            isset( $order['payment_info']['bank'] ) &&
            'GOPAY-QRIS' === strtoupper( $order['payment_info']['bank'] )
        ) {
            if ( 'on-hold' === $order['status'] ) {

                $this->setup_gopay_qris_data( $order );

            } elseif ( in_array( $order['status'], array( 'refunded', 'cancelled' ), true ) ) {

                $title = __( 'Order telah dibatalkan', 'sejoli' );
                require SEJOLI_GOPAY_QRIS_DIR . 'template/checkout/order-cancelled.php';

            } elseif ( in_array( $order['status'], array( 'completed' ), true ) ) {

                $title = __( 'Order selesai', 'sejoli-gopay-qris-payment' );
                require SEJOLI_GOPAY_QRIS_DIR . 'template/checkout/order-completed.php';

            } else {

                $title = __( 'Order sudah diproses', 'sejoli' );
                require SEJOLI_GOPAY_QRIS_DIR . 'template/checkout/order-processed.php';
            }

            exit;
        }
    }

    // =========================================================================
    // RETURN URL HANDLER (User returns from Gopay QRIS)
    // =========================================================================

    /**
     * Handle user return from Gopay QRIS payment page
     * Maps to /gopay-qris/return endpoint
     * @since   1.0.0
     * @return  void
     */
    protected function receive_return() {

        $args = wp_parse_args( $_GET, array(
            'order_id'   => null,
            'unique_key' => null,
        ) );

        if ( ! empty( $args['order_id'] ) ) {
            $order_id = intval( $args['order_id'] );

            wp_redirect( add_query_arg(
                array( 'order_id' => $order_id ),
                site_url( 'checkout/thank-you' )
            ) );
            exit;
        }

        wp_redirect( site_url() );
        exit;
    }

    // =========================================================================
    // WEBHOOK / CALLBACK HANDLER
    // =========================================================================

    /**
     * Format response for either REST API or rewrite endpoint
     * @since   1.0.0
     * @param   bool   $is_rest
     * @param   int    $code
     * @param   string $message
     * @return  array
     */
    protected function webhook_response( bool $is_rest, int $code, string $message ) {

        if ( $is_rest ) {
            return array(
                'code' => $code,
                'body' => $message,
            );
        }

        http_response_code( $code );
        echo $message;
        exit;
    }

    /**
     * Process incoming webhook from Gopay QRIS
     * Verifies SHA-512 signature:
     *   hash('sha512', order_id . status_code . gross_amount . SECRET_KEY)
     *
     * @since   1.0.0
     * @param   bool   $is_rest
     * @param   string $raw_body
     * @return  array|void
     */
    protected function process_callback( bool $is_rest = false, string $raw_body = '' ) {

        $setup = $this->get_setup_values();

        if ( '' === $raw_body ) {
            $raw_body = (string) file_get_contents( 'php://input' );
        }

        if ( empty( $raw_body ) ) {
            return $this->webhook_response( $is_rest, 400, 'Empty body' );
        }

        $n = json_decode( $raw_body, true );

        if ( ! is_array( $n ) ) {
            return $this->webhook_response( $is_rest, 400, 'Invalid payload' );
        }

        // Verify SHA-512 signature
        $expected = hash(
            'sha512',
            ( $n['order_id'] ?? '' ) . ( $n['status_code'] ?? '' ) . ( $n['gross_amount'] ?? '' ) . $setup['secret_key']
        );

        if ( ! hash_equals( $expected, (string) ( $n['signature_key'] ?? '' ) ) ) {
            do_action( 'sejoli/log/write', 'gopay-qris-bad-signature', array(
                'order_id'    => $n['order_id'] ?? '',
                'status_code' => $n['status_code'] ?? '',
            ) );

            return $this->webhook_response( $is_rest, 403, 'Signature tidak valid' );
        }

        do_action( 'sejoli/log/write', 'gopay-qris-webhook-received', $n );

        $order_id = isset( $n['order_id'] ) ? intval( $n['order_id'] ) : 0;

        if ( 0 === $order_id ) {
            return $this->webhook_response( $is_rest, 400, 'Missing order_id' );
        }

        $response = sejolisa_get_order( array( 'ID' => $order_id ) );

        if ( false === $response['valid'] ) {
            do_action( 'sejoli/log/write', 'gopay-qris-wrong-order', $n );
            return $this->webhook_response( $is_rest, 404, 'Order not found' );
        }

        $order              = $response['orders'];
        $transaction_status = strtolower( (string) ( $n['transaction_status'] ?? '' ) );
        $fraud_status       = strtolower( (string) ( $n['fraud_status'] ?? 'accept' ) );

        if (
            'settlement' === $transaction_status ||
            ( 'capture' === $transaction_status && 'accept' === $fraud_status )
        ) {
            // Idempotency: skip if order is already processed
            if ( in_array( $order['status'], array( 'completed', 'in-progress' ), true ) ) {
                return $this->webhook_response( $is_rest, 200, 'OK' );
            }

            // Verify gross_amount matches saved tagihan amount
            $data_order = $this->check_data_table( $order_id );
            if ( null !== $data_order && ! empty( $data_order->detail ) ) {
                $detail = unserialize( $data_order->detail );
                if ( is_array( $detail ) && isset( $detail['amount'] ) ) {
                    $saved_amount    = intval( $detail['amount'] );
                    $received_amount = intval( round( floatval( $n['gross_amount'] ?? 0 ) ) );

                    if ( $saved_amount !== $received_amount ) {
                        do_action( 'sejoli/log/write', 'gopay-qris-amount-mismatch', array(
                            'order_id'        => $order_id,
                            'saved_amount'    => $saved_amount,
                            'received_amount' => $received_amount,
                            'gross_amount'    => $n['gross_amount'] ?? '',
                        ) );

                        return $this->webhook_response( $is_rest, 400, 'Amount mismatch' );
                    }
                }
            }

            $this->update_status( $order_id, 'completed' );
            if ( ! empty( $n['transaction_id'] ) ) {
                $this->update_payment_id( $order_id, strval( $n['transaction_id'] ) );
            }

            $this->update_order_status( $order['ID'] );

            do_action( 'sejoli/log/write', 'gopay-qris-order-completed', array(
                'order_id'     => $order_id,
                'gross_amount' => $n['gross_amount'] ?? '',
            ) );

        } elseif ( in_array( $transaction_status, array( 'expire', 'cancel', 'deny' ), true ) ) {

            if ( 'cancelled' === $order['status'] ) {
                return $this->webhook_response( $is_rest, 200, 'OK' );
            }

            $this->update_status( $order_id, ( 'expire' === $transaction_status ) ? 'expired' : 'failed' );

            do_action( 'sejoli/order/update-status', array(
                'ID'     => $order['ID'],
                'status' => 'cancelled',
            ) );

            do_action( 'sejoli/log/write', 'gopay-qris-order-' . $transaction_status, array(
                'order_id' => $order_id,
            ) );
        }

        return $this->webhook_response( $is_rest, 200, 'OK' );
    }

    // =========================================================================
    // NOTIFICATION TEMPLATES
    // =========================================================================

    /**
     * Point Sejoli notification loader to this plugin's template directory for gopay-qris
     * Hooked via filters sejoli/email/template-directory and sejoli/whatsapp/template-directory
     * @since   1.0.0
     * @param   string $directory
     * @param   string $filename
     * @param   string $media
     * @param   mixed  $vars
     * @return  string
     */
    public function set_notification_template_directory( $directory, $filename, $media, $vars ) {

        if ( 'gopay-qris' === $filename ) {
            return SEJOLI_GOPAY_QRIS_DIR . 'template/' . $media . '/';
        }

        return $directory;
    }

    /**
     * Display payment instruction in notification (email/whatsapp)
     * Hooked via filter sejoli/notification/content/order-meta
     * @since   1.0.0
     * @param   array  $invoice_data
     * @param   string $media
     * @return  string|void
     */
    public function display_payment_instruction( $invoice_data, $media = 'email' ) {

        if ( 'on-hold' !== $invoice_data['order_data']['status'] ) {
            return;
        }

        return sejoli_get_notification_content(
            'gopay-qris',
            $media,
            array(
                'order' => $invoice_data['order_data'],
            )
        );
    }

    /**
     * Display simple payment instruction label
     * Hooked via filter sejoli/notification/content/payment-gateway
     * @since   1.0.0
     * @param   array  $invoice_data
     * @param   string $media
     * @return  string|void
     */
    public function display_simple_payment_instruction( $invoice_data, $media = 'email' ) {

        if ( 'on-hold' !== $invoice_data['order_data']['status'] ) {
            return;
        }

        return __( 'via Gopay QRIS', 'sejoli-gopay-qris-payment' );
    }
}
