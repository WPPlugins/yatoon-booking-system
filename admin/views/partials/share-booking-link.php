<?php
/**
 * "Share your booking page" card for new salons.
 *
 * 4.9.1: after setup, the only way to find the public booking link was a
 * "View Booking Page" button. Owners did not know what to do next, so the
 * link, a copy button, and where to put it are now shown until the first
 * real booking arrives.
 *
 * Expects $yatoon_share_url (public booking page URL).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

$yatoon_share_url = isset( $yatoon_share_url ) ? (string) $yatoon_share_url : '';
if ( '' === $yatoon_share_url ) {
    return;
}
$yatoon_share_menu_url = ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() )
    ? admin_url( 'site-editor.php?path=%2Fnavigation' )
    : admin_url( 'nav-menus.php' );
?>
<section class="yatoon-share-link" style="background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:20px 24px;margin:0 0 20px;">
    <h2 style="margin:0 0 6px;font-size:18px;"><?php esc_html_e( 'Share your booking page', 'yatoon-booking-system' ); ?></h2>
    <p style="margin:0 0 12px;color:#4b5563;"><?php esc_html_e( 'Customers book from this link. Add it to your website menu, Instagram bio, and Google Business Profile.', 'yatoon-booking-system' ); ?></p>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
        <label class="screen-reader-text" for="yatoon-share-url"><?php esc_html_e( 'Booking page link', 'yatoon-booking-system' ); ?></label>
        <input type="text" id="yatoon-share-url" class="regular-text" readonly value="<?php echo esc_attr( $yatoon_share_url ); ?>" style="flex:1 1 260px;min-width:0;">
        <button type="button" class="button button-primary" data-yatoon-copy="#yatoon-share-url" data-copied="<?php esc_attr_e( 'Copied!', 'yatoon-booking-system' ); ?>"><?php esc_html_e( 'Copy link', 'yatoon-booking-system' ); ?></button>
        <a class="button" href="<?php echo esc_url( $yatoon_share_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open page', 'yatoon-booking-system' ); ?></a>
    </div>
    <p style="margin:12px 0 0;"><a href="<?php echo esc_url( $yatoon_share_menu_url ); ?>"><?php esc_html_e( 'Add it to your website menu', 'yatoon-booking-system' ); ?></a></p>
</section>
<?php
wp_print_inline_script_tag( "(function(){if(window.yatoonShareCopyReady){return;}window.yatoonShareCopyReady=true;document.addEventListener('click',function(e){var b=e.target.closest?e.target.closest('[data-yatoon-copy]'):null;if(!b){return;}var i=document.querySelector(b.getAttribute('data-yatoon-copy'));if(!i){return;}var done=function(){b.textContent=b.getAttribute('data-copied')||b.textContent;};i.focus();i.select();if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(i.value).then(done,function(){try{document.execCommand('copy');done();}catch(x){}});}else{try{document.execCommand('copy');done();}catch(x){}}});})();" );
