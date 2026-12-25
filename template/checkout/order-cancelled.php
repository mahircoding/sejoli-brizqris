<?php
include 'header-thankyou.php';
include 'header-logo.php';

?>
<div class="ui text container">
    <div class="thankyou">
        <h2><?php echo $title; ?></h2>
        <div class="thankyou-info-1">
            <p>
                <?php _e( 'Pesanan ini telah dibatalkan. Silahkan lakukan pemesanan ulang jika Anda masih membutuhkan produk ini.', 'sejoli-gopay-qris-payment' ); ?>
            </p>
            <p>
                <a href="<?php echo site_url(); ?>" class="button">
                    <?php _e( 'Kembali ke Beranda', 'sejoli-gopay-qris-payment' ); ?>
                </a>
            </p>
        </div>
    </div>
</div>
<?php
include 'footer-secure.php';
include 'footer.php';
