<?php
/** Shared phone field; remains usable when optional telephone widgets are unavailable. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
// Phone is required for every booking in both Free and Pro. SMS delivery is
// configured separately and is not a prerequisite for collecting a contact number.
$phone_required = true;
$phone_mode = get_option( 'yatoon_phone_mode', 'us_only' );
$phone_country = get_option( 'yatoon_phone_preset_country', 'us' );
$phone_value = $yatoon_identity_customer['phone'] ?? '';
?>
<label for="<?php echo 'us_only' === $phone_mode ? 'sbs-customer-phone' : 'sbs-phone-display'; ?>"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Phone' ) ); ?><?php echo $phone_required ? ' *' : ''; ?></label>
<?php if ( 'us_only' === $phone_mode ) : ?>
    <input type="tel" id="sbs-customer-phone" name="customer_phone" autocomplete="tel" value="<?php echo esc_attr( $phone_value ); ?>" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( '10-digit US phone number' ) ); ?>" <?php echo $phone_required ? 'required' : ''; ?>>
<?php else : ?>
    <input type="hidden" id="sbs-customer-phone" name="customer_phone" value="<?php echo esc_attr( $phone_value ); ?>">
    <input type="tel" id="sbs-phone-display" autocomplete="tel" value="<?php echo esc_attr( $phone_value ); ?>" placeholder="<?php echo esc_attr( 'intl_preset' === $phone_mode ? '+' . YATOON_Phone::dial_code() : '+44 20 7946 0958' ); ?>" aria-describedby="sbs-phone-format-hint" <?php echo $phone_required ? 'required' : ''; ?>>
    <p id="sbs-phone-format-hint" class="sbs-phone-format-hint"><?php
        echo esc_html( 'intl_preset' === $phone_mode
            ? sprintf( YATOON_Customer_Language::customer_text( 'Enter your number. We add the +%s country code if you leave it out.' ), YATOON_Phone::dial_code() ) // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- Built-in label routed through the customer-language catalog.
            : YATOON_Customer_Language::customer_text( 'Include your country code, for example +44 20 7946 0958.' )
        );
    ?></p>
    <script>
    (function() {
        function initializePhone() {
            var display = document.getElementById('sbs-phone-display');
            var hidden = document.getElementById('sbs-customer-phone');
            if (!display || !hidden || display.dataset.phoneReady) return;
            display.dataset.phoneReady = '1';
            var widget = null;
            function syncPhone() {
                var raw = display.value.trim();
                if (widget && raw) {
                    try { raw = widget.getNumber() || raw; } catch (e) { /* Keep the typed international number. */ }
                }
                hidden.value = raw;
                hidden.dispatchEvent(new Event('input', {bubbles:true}));
            }
            display.addEventListener('input', syncPhone);
            display.addEventListener('change', syncPhone);
            display.addEventListener('countrychange', syncPhone);
            var form = display.closest('form');
            if (form) form.addEventListener('submit', syncPhone, true);
            if (typeof window.intlTelInput === 'function') {
                try {
                    widget = window.intlTelInput(display, {
                        initialCountry: <?php echo wp_json_encode( strtolower( sanitize_key( $phone_country ) ) ); ?>,
                        separateDialCode: false,
                        allowDropdown: <?php echo 'intl_preset' === $phone_mode ? 'false' : 'true'; ?>
                    });
                    if (hidden.value && typeof widget.setNumber === 'function') widget.setNumber(hidden.value);
                } catch (e) { widget = null; }
            }
            syncPhone();
        }
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initializePhone);
        else initializePhone();
    })();
    </script>
<?php endif; ?>
