<?php
include 'header-thankyou.php';
include 'header-logo.php';

$thumbnail_url   = get_the_post_thumbnail_url( $order['product']->ID, 'full' );
$payment_gateway = isset( $order['payment_gateway'] ) ? $order['payment_gateway'] : 'Gopay QRIS';
?>
<div class="ui text container">
    <div class="thankyou">
        <h2>Halo <?php echo $order['user']->display_name; ?></h2>
        <div class="thankyou-info-1">
            <p><?php _e( 'Terima kasih', 'sejoli-gopay-qris-payment' ); ?></p>
            <p><?php printf( __( 'Pesanan untuk order INV %s sedang diproses', 'sejoli-gopay-qris-payment' ), $order['ID'] ); ?></p>
            <p><?php printf( __( 'Kami menunggu informasi dari %s untuk proses pembayaran', 'sejoli-gopay-qris-payment' ), $payment_gateway ); ?></p>
            <p><?php _e( 'Check email masuk Anda untuk update dari kami.', 'sejoli-gopay-qris-payment' ); ?></p>
        </div>
    </div>
</div>

<?php
include 'footer-secure.php';
include 'footer.php';
