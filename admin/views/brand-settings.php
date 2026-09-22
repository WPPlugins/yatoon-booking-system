<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Shared font options
$sbs_font_options = array(
    'system'        => 'System Default',
    'inter'         => 'Inter - Clean Modern',
    'poppins'       => 'Poppins - Friendly Round',
    'roboto'        => 'Roboto - Google Standard',
    'montserrat'    => 'Montserrat - Geometric',
    'lato'          => 'Lato - Humanist',
    'nunito'        => 'Nunito - Soft & Round',
    'raleway'       => 'Raleway - Thin Elegant',
    'ubuntu'        => 'Ubuntu - Friendly Tech',
    'oswald'        => 'Oswald - Tall & Compact',
    'exo'           => 'Exo 2 - Futuristic',
    'bebas'         => 'Bebas Neue - Bold 3D Impact',
    'anton'         => 'Anton - Strong & Punchy',
    'black_han'     => 'Black Han Sans - Heavy Modern',
    'archivo_black' => 'Archivo Black - Clean Bold',
    'playfair'      => 'Playfair Display - Elegant Serif',
    'playfair_h'    => 'Playfair Display Bold - Serif Heading',
    'boogaloo'      => 'Boogaloo - Fun & Playful',
);

global $wpdb;
$yatoon_popular_selected_raw = get_option('yatoon_popular_pick_service_ids', array());
if (!is_array($yatoon_popular_selected_raw)) {
    $yatoon_popular_selected_raw = explode(',', (string) $yatoon_popular_selected_raw);
}
$yatoon_popular_selected_ids = array_values(array_filter(array_map('absint', $yatoon_popular_selected_raw)));
$yatoon_popular_pick_services = yatoon_db_get_results(
    "SELECT id, name, category, is_featured FROM {$wpdb->prefix}yatoon_services WHERE is_active = 1 ORDER BY is_featured DESC, sort_order ASC, name ASC"
);

function sbs_btn_row( $label, $prefix, $defaults ) {
    global $sbs_font_options;
    $font   = get_option($prefix . '_font',       'system');
    $size   = intval(get_option($prefix . '_size',  $defaults['size']));
    $color  = get_option($prefix . '_text_color',  $defaults['color']);
    $bg     = get_option($prefix . '_bg_color',    $defaults['bg']);
    $text   = get_option($prefix . '_label',       $defaults['label']);
    $radius = intval(get_option($prefix . '_radius', $defaults['radius'] ?? 20));
    echo '<tr class="sbs-btn-row">';
    echo '<th scope="row" style="padding-top:18px;vertical-align:top;">';
    echo '<label style="font-weight:600;">' . esc_html($label) . '</label>';
    echo '</th><td>';
    echo '<div class="sbs-btn-control-grid">';

    // Label input
    echo '<div class="sbs-ctrl"><label class="sbs-ctrl-label">Button Text</label>';
    echo '<input type="text" name="' . $prefix . '_label" value="' . esc_attr($text) . '" class="regular-text" style="max-width:200px;"></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

    // Font select
    echo '<div class="sbs-ctrl"><label class="sbs-ctrl-label">Font</label>';
    echo '<select name="' . $prefix . '_font" style="max-width:230px;">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    foreach ($sbs_font_options as $val => $lbl) {
        $sel = selected($font, $val, false);
        echo '<option value="' . esc_attr($val) . '"' . $sel . '>' . esc_html($lbl) . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }
    echo '</select></div>';

    // Size
    echo '<div class="sbs-ctrl"><label class="sbs-ctrl-label">Size</label>';
    echo '<span style="display:flex;align-items:center;gap:4px;"><input type="number" name="' . $prefix . '_size" value="' . $size . '" min="10" max="36" style="width:66px;"><span style="color:#6b7280;font-size:12px;">px</span></span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

    // Text colour
    echo '<div class="sbs-ctrl"><label class="sbs-ctrl-label">Text Color</label>';
    echo '<input type="color" name="' . $prefix . '_text_color" value="' . esc_attr($color) . '"></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

    // BG colour
    echo '<div class="sbs-ctrl"><label class="sbs-ctrl-label">Background</label>';
    echo '<input type="color" name="' . $prefix . '_bg_color" value="' . esc_attr($bg) . '"></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

    // Border radius
    echo '<div class="sbs-ctrl"><label class="sbs-ctrl-label">Border Radius</label>';
    echo '<span style="display:flex;align-items:center;gap:4px;"><input type="number" name="' . $prefix . '_radius" value="' . $radius . '" min="0" max="50" style="width:66px;"><span style="color:#6b7280;font-size:12px;">px</span></span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

    // Live preview
    $btn_style = 'background:' . esc_attr($bg) . ';color:' . esc_attr($color) . ';font-size:' . $size . 'px;border:none;padding:8px 18px;border-radius:' . $radius . 'px;--yatoon-preview-radius:' . $radius . 'px;cursor:default;font-weight:600;white-space:nowrap;';
    echo '<div class="sbs-ctrl"><label class="sbs-ctrl-label">Live Preview</label>';
    echo '<button type="button" class="sbs-preview-btn" data-prefix="' . $prefix . '" style="' . $btn_style . '">' . esc_html($text ?: $defaults['label']) . '</button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

    echo '</div><p class="sbs-contrast-feedback description" role="status" aria-live="polite"></p></td></tr>';
}
?>

<style>
.sbs-section-head{margin:20px 0 6px;font-size:15px;color:#1d2327;border-bottom:2px solid #e5e7eb;padding-bottom:8px;font-weight:700;}
.sbs-btn-control-grid{display:flex;flex-wrap:wrap;gap:10px 18px;align-items:flex-end;padding:8px 0 4px;}
.sbs-ctrl{display:flex;flex-direction:column;gap:4px;}
.sbs-ctrl-label{font-size:11px;font-weight:600;color:#6b7280;text-transform:uppercase;letter-spacing:.05em;}
.sbs-btn-row{border-top:1px solid #f0f0f0;}
.sbs-btn-row td{padding:12px 10px 14px;}
.form-table th{width:220px;}
/* The app shell applies a global !important radius to admin buttons. */
body.yatoon-app-shell-on .sbs-preview-btn,
body.yatoon-app-shell-on #yatoon-primary-action-preview{
    border-radius:var(--yatoon-preview-radius, 9px)!important;
}
</style>

<div class="wrap">
<h1>&#127912; Brand &amp; Button Settings</h1>
<p class="description"><?php esc_html_e( 'Customise your booking system - logo, colours, typography, and every button label, font, size and colour.', 'yatoon-booking-system' ); ?></p>

<?php
$yatoon_brand_custom_themes = get_option( 'yatoon_custom_themes', array() );
$yatoon_brand_custom_themes = is_array( $yatoon_brand_custom_themes ) ? $yatoon_brand_custom_themes : array();
$yatoon_brand_custom_theme_limit = ybs_is_pro() ? 5 : 1;
$yatoon_brand_custom_themes = array_slice( $yatoon_brand_custom_themes, 0, $yatoon_brand_custom_theme_limit );
$yatoon_brand_custom_theme_pending = get_option( 'yatoon_custom_theme_pending_save', '0' ) === '1';
$yatoon_brand_active_custom_theme_id = sanitize_key( (string) get_option( 'yatoon_active_custom_theme_id', '' ) );
$yatoon_brand_active_custom_theme_name = '';
foreach ( $yatoon_brand_custom_themes as $yatoon_brand_custom_theme ) {
    if ( $yatoon_brand_active_custom_theme_id === sanitize_key( (string) ( $yatoon_brand_custom_theme['id'] ?? '' ) ) ) {
        $yatoon_brand_active_custom_theme_name = sanitize_text_field( $yatoon_brand_custom_theme['name'] ?? __( 'Custom theme', 'yatoon-booking-system' ) );
        break;
    }
}
?>
<section class="sbs-card" id="yatoon-brand-custom-theme-library" data-nonce="<?php echo esc_attr( wp_create_nonce( 'yatoon_admin_nonce' ) ); ?>" data-draft-key="yatoon-brand-custom-theme-draft" data-theme-limit="<?php echo esc_attr( $yatoon_brand_custom_theme_limit ); ?>" data-active-theme-id="<?php echo esc_attr( $yatoon_brand_active_custom_theme_id ); ?>" data-active-theme-name="<?php echo esc_attr( $yatoon_brand_active_custom_theme_name ); ?>">
    <h2><?php esc_html_e( 'Custom theme library', 'yatoon-booking-system' ); ?></h2>
    <p class="description"><?php echo esc_html( ybs_is_pro() ? __( 'Save up to 5 named custom themes. Each one includes the colours, skin, typography, and button styling below.', 'yatoon-booking-system' ) : __( 'Free includes one named custom theme. It includes the colours, skin, typography, and button styling below.', 'yatoon-booking-system' ) ); ?></p>
    <?php if ( $yatoon_brand_custom_theme_pending ) : ?>
        <div class="notice notice-warning inline"><p><strong><?php esc_html_e( 'Your saved Brand changes are active as Custom.', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Name and save this version below to keep it in your library.', 'yatoon-booking-system' ); ?></p></div>
    <?php endif; ?>
    <div class="notice notice-info inline" id="yatoon-brand-custom-theme-draft" hidden><p><strong><?php esc_html_e( 'Custom theme changes detected.', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Name and save this version here. The current theme controls are captured immediately.', 'yatoon-booking-system' ); ?></p></div>
    <div class="notice notice-info inline"><p><strong><?php esc_html_e( 'How custom themes work:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Click Use and edit this theme. Its saved colours, fonts, radii, and button settings load below, it becomes active, and that theme is automatically selected for saving. Change the controls, then click Save changes to this theme. You never need to choose the theme a second time. Save All Settings is only for other Brand page settings such as the business name and logo.', 'yatoon-booking-system' ); ?></p></div>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:12px 0;">
        <strong id="yatoon-brand-custom-theme-editing" aria-live="polite"></strong>
        <input type="text" id="yatoon-brand-custom-theme-name" class="regular-text" maxlength="80" placeholder="<?php esc_attr_e( 'Name this custom theme', 'yatoon-booking-system' ); ?>">
        <button type="button" class="button button-primary" id="yatoon-brand-save-custom-theme"><?php esc_html_e( 'Save new custom theme', 'yatoon-booking-system' ); ?></button>
        <button type="button" class="button" id="yatoon-brand-new-custom-theme"><?php esc_html_e( 'Create another custom theme', 'yatoon-booking-system' ); ?></button>
        <span id="yatoon-brand-custom-theme-status" role="status" aria-live="polite"></span>
    </div>
    <div id="yatoon-brand-custom-theme-table-wrap">
    <?php if ( ! empty( $yatoon_brand_custom_themes ) ) : ?>
        <table class="widefat striped" style="max-width:760px;">
            <thead><tr><th><?php esc_html_e( 'Name', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Actions', 'yatoon-booking-system' ); ?></th></tr></thead>
            <tbody>
            <?php foreach ( $yatoon_brand_custom_themes as $yatoon_brand_custom_theme ) :
                $yatoon_brand_custom_theme_id = isset( $yatoon_brand_custom_theme['id'] ) ? sanitize_key( $yatoon_brand_custom_theme['id'] ) : '';
                $yatoon_brand_custom_theme_name = isset( $yatoon_brand_custom_theme['name'] ) ? sanitize_text_field( $yatoon_brand_custom_theme['name'] ) : __( 'Custom theme', 'yatoon-booking-system' );
                if ( $yatoon_brand_custom_theme_id === '' ) { continue; }
            ?>
                <tr data-yatoon-brand-custom-theme-id="<?php echo esc_attr( $yatoon_brand_custom_theme_id ); ?>" data-yatoon-brand-custom-theme-name="<?php echo esc_attr( $yatoon_brand_custom_theme_name ); ?>">
                    <td><strong><?php echo esc_html( $yatoon_brand_custom_theme_name ); ?></strong></td>
                    <td>
                        <button type="button" class="button yatoon-brand-edit-custom-theme"><?php esc_html_e( 'Use and edit this theme', 'yatoon-booking-system' ); ?></button>
                        <button type="button" class="button yatoon-brand-rename-custom-theme"><?php esc_html_e( 'Rename', 'yatoon-booking-system' ); ?></button>
                        <button type="button" class="button-link-delete yatoon-brand-delete-custom-theme"><?php esc_html_e( 'Delete', 'yatoon-booking-system' ); ?></button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
    </div>
</section>

<form method="post" action="options.php" enctype="multipart/form-data" id="yatoon-brand-options-form">
<?php settings_fields('yatoon_brand_settings'); ?>
<table class="form-table">

<tr><th colspan="2"><h2 class="sbs-section-head">&#127970; Branding</h2></th></tr>

<tr>
<th><label for="yatoon_business_name"><?php esc_html_e( 'Business Name', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="text" name="yatoon_business_name" id="yatoon_business_name"
       value="<?php echo esc_attr(get_option('yatoon_business_name', 'Your Business')); ?>" class="regular-text">
<p class="description"><?php esc_html_e( 'Displayed throughout the booking page. Default: "Your Business"', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="sbs_business_logo"><?php esc_html_e( 'Business Logo', 'yatoon-booking-system' ); ?></label></th>
<td>
<?php
$logo_url = get_option('yatoon_business_logo', '');
$logo_id  = get_option('yatoon_business_logo_id', 0);
?>
<div id="sbs-logo-preview" style="margin-bottom:12px;">
<?php if ($logo_url): ?>
<img src="<?php echo esc_url($logo_url); ?>" style="max-width:200px;max-height:100px;display:block;margin-bottom:8px;border:1px solid #e5e7eb;border-radius:6px;padding:4px;">
<?php endif; ?>
</div>
<input type="hidden" id="sbs_business_logo"    name="yatoon_business_logo"    value="<?php echo esc_url($logo_url); ?>">
<input type="hidden" id="sbs_business_logo_id" name="yatoon_business_logo_id" value="<?php echo intval($logo_id); ?>">
<button type="button" class="button button-primary" id="sbs-upload-logo">
&#128247; <?php echo $logo_url ? 'Change Logo' : 'Upload Logo'; ?>
</button>
<?php if ($logo_url): ?>
<button type="button" class="button" id="sbs-remove-logo" style="margin-left:8px;color:#dc2626;">&#10005; Remove</button>
<?php endif; ?>
<p class="description" style="margin-top:8px;"><?php esc_html_e( 'Recommended: at least 400x200px (2x for Retina/high-DPI screens), PNG with transparent background works best.', 'yatoon-booking-system' ); ?></p>
<div id="sbs-logo-upload-error" style="display:none;margin-top:8px;padding:8px 12px;background:#fef2f2;border:1px solid #fca5a5;border-radius:6px;color:#dc2626;font-size:13px;">
&#9888;&#65039; Media Library not available. Please refresh and try again.
</div>
</td>
</tr>

<tr><th colspan="2"><h2 class="sbs-section-head">&#127912; Colours</h2></th></tr>

<tr>
<th><label for="yatoon_primary_color"><?php esc_html_e( 'Primary Color', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="color" name="yatoon_primary_color" id="yatoon_primary_color" value="<?php echo esc_attr(get_option('yatoon_primary_color', '#ec4899')); ?>">
<p class="description"><?php esc_html_e( 'Progress steps and selected states. Default: Pink #ec4899', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="yatoon_secondary_color"><?php esc_html_e( 'Secondary Color', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="color" name="yatoon_secondary_color" id="yatoon_secondary_color" value="<?php echo esc_attr(get_option('yatoon_secondary_color', '#db2777')); ?>">
<p class="description"><?php esc_html_e( 'Accent colour. Default: Dark Pink #db2777', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="yatoon_text_color"><?php esc_html_e( 'Body Text Color', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="color" name="yatoon_text_color" id="yatoon_text_color" value="<?php echo esc_attr(get_option('yatoon_text_color', '#1f2937')); ?>">
<p class="description"><?php esc_html_e( 'Main text colour. Default: #1f2937', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><?php esc_html_e( 'Live Preview', 'yatoon-booking-system' ); ?></th>
<td>
    <div id="yatoon-color-preview" style="max-width:380px;border:1px solid #e5e7eb;border-radius:14px;padding:18px;background:#fff;box-shadow:0 6px 20px rgba(15,23,42,.06);">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px;">
            <?php foreach (array('Service','Date & Time','Details') as $yt_i => $yt_step_label) : ?>
                <div style="display:flex;align-items:center;gap:6px;<?php echo esc_attr( $yt_i > 0 ? 'opacity:.45;' : '' ); ?>">
                    <span id="yatoon-preview-dot-<?php echo esc_attr( $yt_i ); ?>" style="width:22px;height:22px;border-radius:999px;background:<?php echo esc_attr( $yt_i === 0 ? get_option('yatoon_primary_color', '#ec4899') : '#e5e7eb' ); ?>;display:inline-block;"></span>
                    <span style="font-size:11px;font-weight:600;color:#6b7280;"><?php echo esc_html($yt_step_label); ?></span>
                </div>
            <?php endforeach; ?>
        </div>
        <div id="yatoon-preview-service-card" style="border:1px solid #e5e7eb;border-radius:10px;padding:14px;margin-bottom:12px;">
            <strong id="yatoon-preview-service-name" style="display:block;color:<?php echo esc_attr(get_option('yatoon_text_color', '#1f2937')); ?>;font-size:14px;"><?php esc_html_e( 'Gel Manicure', 'yatoon-booking-system' ); ?></strong>
            <span style="display:block;color:#9ca3af;font-size:12px;margin:2px 0 8px;"><?php esc_html_e( '45 min', 'yatoon-booking-system' ); ?></span>
            <span id="yatoon-preview-price" style="display:inline-block;font-weight:700;color:<?php echo esc_attr(get_option('yatoon_secondary_color', '#db2777')); ?>;">$45</span>
        </div>
        <button type="button" id="yatoon-preview-btn" style="width:100%;border:none;border-radius:8px;padding:12px;color:#fff;font-weight:700;font-size:14px;cursor:default;background:<?php echo esc_attr(get_option('yatoon_primary_color', '#ec4899')); ?>;"><?php esc_html_e( 'Continue', 'yatoon-booking-system' ); ?></button>
    </div>
    <p class="description" style="margin-top:8px;"><?php esc_html_e( 'Updates instantly as you change colors above - no need to save first to see how it\'ll look.', 'yatoon-booking-system' ); ?></p>
    <script>
    (function() {
        function $(id) { return document.getElementById(id); }
        function hook(colorInputId, apply) {
            var input = document.querySelector('input[name="' + colorInputId + '"]');
            if (!input) return;
            input.addEventListener('input', function() { apply(input.value); });
        }
        hook('yatoon_primary_color', function(val) {
            var dot = $('yatoon-preview-dot-0');
            var btn = $('yatoon-preview-btn');
            if (dot) dot.style.background = val;
            if (btn) btn.style.background = val;
        });
        hook('yatoon_secondary_color', function(val) {
            var price = $('yatoon-preview-price');
            if (price) price.style.color = val;
        });
        hook('yatoon_text_color', function(val) {
            var name = $('yatoon-preview-service-name');
            if (name) name.style.color = val;
        });
    })();
    </script>
</td>
</tr>

<tr><th colspan="2"><h2 class="sbs-section-head"><?php esc_html_e( 'Plugin Skin', 'yatoon-booking-system' ); ?></h2></th></tr>

<tr><td colspan="2"><p class="description" style="margin-top:-6px;">💡 If a change here doesn't show up on the front end after saving, it's usually a caching plugin (LiteSpeed, WP Rocket, etc.) or a CDN serving an old copy. Purge your site's page/object cache and check again before assuming the setting didn't save.</p></td></tr>

<tr>
<th><label for="yatoon_plugin_page_bg_color"><?php esc_html_e( 'Plugin Background', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="color" name="yatoon_plugin_page_bg_color" id="yatoon_plugin_page_bg_color" value="<?php echo esc_attr(get_option('yatoon_plugin_page_bg_color', '#f5f5f7')); ?>">
<p class="description"><?php esc_html_e( 'Overall booking, service menu, portal and manage-booking background. Default: #f5f5f7', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="yatoon_plugin_card_bg_color"><?php esc_html_e( 'Panel/Card Background', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="color" name="yatoon_plugin_card_bg_color" id="yatoon_plugin_card_bg_color" value="<?php echo esc_attr(get_option('yatoon_plugin_card_bg_color', '#ffffff')); ?>">
<p class="description"><?php esc_html_e( 'Main panels, cards and service item background. Default: #ffffff', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="yatoon_plugin_border_color"><?php esc_html_e( 'Panel Border Color', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="color" name="yatoon_plugin_border_color" id="yatoon_plugin_border_color" value="<?php echo esc_attr(get_option('yatoon_plugin_border_color', '#e5e5ea')); ?>">
<p class="description"><?php esc_html_e( 'Borders around cards, inputs and panels. Default: #e5e5ea', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="yatoon_primary_button_bg_color"><?php esc_html_e( 'Primary Action Buttons', 'yatoon-booking-system' ); ?></label></th>
<td>
<div class="sbs-btn-control-grid">
    <div class="sbs-ctrl">
        <label class="sbs-ctrl-label" for="yatoon_primary_button_bg_color"><?php esc_html_e( 'Background', 'yatoon-booking-system' ); ?></label>
        <input type="color" name="yatoon_primary_button_bg_color" id="yatoon_primary_button_bg_color" value="<?php echo esc_attr(get_option('yatoon_primary_button_bg_color', '#008a00')); ?>">
    </div>
    <div class="sbs-ctrl">
        <label class="sbs-ctrl-label" for="yatoon_primary_button_text_color"><?php esc_html_e( 'Text Color', 'yatoon-booking-system' ); ?></label>
        <input type="color" name="yatoon_primary_button_text_color" id="yatoon_primary_button_text_color" value="<?php echo esc_attr(get_option('yatoon_primary_button_text_color', '#ffffff')); ?>">
    </div>
    <div class="sbs-ctrl">
        <label class="sbs-ctrl-label" for="yatoon_primary_button_font_size"><?php esc_html_e( 'Font Size', 'yatoon-booking-system' ); ?></label>
        <span style="display:flex;align-items:center;gap:4px;"><input type="number" name="yatoon_primary_button_font_size" id="yatoon_primary_button_font_size" value="<?php echo intval(get_option('yatoon_primary_button_font_size', 16)); ?>" min="10" max="32" style="width:66px;"><span style="color:#6b7280;font-size:12px;">px</span></span>
    </div>
    <div class="sbs-ctrl">
        <label class="sbs-ctrl-label" for="yatoon_primary_button_radius"><?php esc_html_e( 'Radius', 'yatoon-booking-system' ); ?></label>
        <span style="display:flex;align-items:center;gap:4px;"><input type="number" name="yatoon_primary_button_radius" id="yatoon_primary_button_radius" value="<?php echo intval(get_option('yatoon_primary_button_radius', 999)); ?>" min="0" max="999" style="width:76px;"><span style="color:#6b7280;font-size:12px;">px</span></span>
    </div>
    <div class="sbs-ctrl">
        <label class="sbs-ctrl-label"><?php esc_html_e( 'Preview', 'yatoon-booking-system' ); ?></label>
        <button type="button" id="yatoon-primary-action-preview" style="background:<?php echo esc_attr(get_option('yatoon_primary_button_bg_color', '#008a00')); ?>;color:<?php echo esc_attr(get_option('yatoon_primary_button_text_color', '#ffffff')); ?>;font-size:<?php echo intval(get_option('yatoon_primary_button_font_size', 16)); ?>px;border:none;padding:10px 22px;border-radius:<?php echo intval(get_option('yatoon_primary_button_radius', 999)); ?>px;--yatoon-preview-radius:<?php echo intval(get_option('yatoon_primary_button_radius', 999)); ?>px;font-weight:700;"><?php esc_html_e( 'Pick a Time', 'yatoon-booking-system' ); ?></button>
    </div>
</div>
<p class="description"><?php esc_html_e( 'Controls Book Now, Continue/Pick a Time, submit, portal primary buttons and service menu booking buttons. Default background restores the original green.', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="sbs_readmore_color"><?php esc_html_e( 'Read More Link Color', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="color" name="sbs_readmore_color" id="sbs_readmore_color" value="<?php echo esc_attr(get_option('sbs_readmore_color', get_option('yatoon_readmore_color', '#16a34a'))); ?>">
<p class="description"><?php esc_html_e( 'Color of the &quot;Read more&quot; / &quot;Show less&quot; link on service descriptions. Default: Green #16a34a', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr><th colspan="2"><h2 class="sbs-section-head">&#9999;&#65039; Typography</h2></th></tr>

<tr>
<th><label for="sbs_heading_font"><?php esc_html_e( 'Section Title Font', 'yatoon-booking-system' ); ?></label></th>
<td>
<select name="sbs_heading_font" id="sbs_heading_font" style="max-width:280px;">
<?php
$hf = get_option('sbs_heading_font', get_option('yatoon_heading_font', 'bebas'));
foreach ($sbs_font_options as $val => $lbl) {
    echo '<option value="' . esc_attr($val) . '"' . selected($hf, $val, false) . '>' . esc_html($lbl) . '</option>';
}
?>
</select>
<p class="description"><?php esc_html_e( 'Font for headings like "Nail Enhancements". Bebas Neue gives a bold 3D look.', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="sbs_heading_color"><?php esc_html_e( 'Section Title Color', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="color" name="sbs_heading_color" id="sbs_heading_color" value="<?php echo esc_attr(get_option('sbs_heading_color', get_option('yatoon_heading_color', '#ec4899'))); ?>">
<p class="description"><?php esc_html_e( 'Default: Pink #ec4899', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="sbs_heading_size"><?php esc_html_e( 'Section Title Size', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="number" name="sbs_heading_size" id="sbs_heading_size" value="<?php echo intval(get_option('sbs_heading_size', get_option('yatoon_heading_size', 32))); ?>" min="14" max="72" style="width:80px;"> px
<p class="description"><?php esc_html_e( 'Default: 32px', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="sbs_main_title_size"><?php esc_html_e( 'Page Title Size', 'yatoon-booking-system' ); ?><br><small style="font-weight:400;color:#6b7280;"><?php esc_html_e( '"Book Your Appointment"', 'yatoon-booking-system' ); ?></small></label></th>
<td>
<input type="number" name="sbs_main_title_size" id="sbs_main_title_size" value="<?php echo intval(get_option('sbs_main_title_size', get_option('yatoon_main_title_size', 34))); ?>" min="16" max="72" style="width:80px;"> px
<p class="description"><?php esc_html_e( 'Default: 34px', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="sbs_cat_tab_size"><?php esc_html_e( 'Category Tab Size', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="number" name="sbs_cat_tab_size" id="sbs_cat_tab_size" value="<?php echo esc_attr(rtrim(rtrim(number_format((float) get_option('sbs_cat_tab_size', get_option('yatoon_cat_tab_size', 15)), 1, '.', ''), '0'), '.')); ?>" min="8" max="28" step="0.5" style="width:80px;"> px
<p class="description"><?php esc_html_e( 'Category tabs e.g. Enhancements / Manicures. Default: 15px', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr><th colspan="2"><h2 class="sbs-section-head"><?php esc_html_e( 'Booking Page Labels', 'yatoon-booking-system' ); ?></h2></th></tr>

<tr>
<th><label for="yatoon_show_popular_picks"><?php esc_html_e( 'Popular Picks', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="hidden" name="yatoon_show_popular_picks" value="0">
<label>
    <input type="checkbox" name="yatoon_show_popular_picks" id="yatoon_show_popular_picks" value="1" <?php checked((int) get_option('yatoon_show_popular_picks', 1), 1); ?>>
    <?php esc_html_e( 'Show Popular Picks on the booking page', 'yatoon-booking-system' ); ?>
</label>
<div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:12px;">
    <label style="display:flex;flex-direction:column;gap:5px;font-weight:600;">
        <?php esc_html_e( 'Mobile count', 'yatoon-booking-system' ); ?>
        <input type="number" name="yatoon_popular_picks_mobile_count" value="<?php echo esc_attr((int) get_option('yatoon_popular_picks_mobile_count', 4)); ?>" min="1" max="12" step="1" style="width:80px;">
    </label>
    <label style="display:flex;flex-direction:column;gap:5px;font-weight:600;">
        <?php esc_html_e( 'Desktop count', 'yatoon-booking-system' ); ?>
        <input type="number" name="yatoon_popular_picks_desktop_count" value="<?php echo esc_attr((int) get_option('yatoon_popular_picks_desktop_count', 6)); ?>" min="1" max="12" step="1" style="width:80px;">
    </label>
</div>
<p class="description"><?php esc_html_e( 'Controls the "Popular Picks" recommendation block near the top of the customer booking page. Turn this off if you want customers to go straight into the full service list.', 'yatoon-booking-system' ); ?></p>
<p class="description"><?php esc_html_e( 'Recommended default: 4 on mobile, 6 on desktop. Use any number from 1 to 12, for example 3 if you only want three picks.', 'yatoon-booking-system' ); ?></p>
<label style="display:block;margin-top:14px;font-weight:600;" for="yatoon_popular_pick_service_ids"><?php esc_html_e( 'Choose exact Popular Picks', 'yatoon-booking-system' ); ?></label>
<select name="yatoon_popular_pick_service_ids[]" id="yatoon_popular_pick_service_ids" multiple size="8" style="width:min(520px,100%);max-width:100%;">
    <?php foreach ((array) $yatoon_popular_pick_services as $pick_option) : ?>
        <?php
        $pick_label = trim(( $pick_option->category ? $pick_option->category . ' - ' : '' ) . $pick_option->name);
        if (!empty($pick_option->is_featured)) {
            $pick_label .= ' (Favorite)';
        }
        ?>
        <option value="<?php echo esc_attr($pick_option->id); ?>" <?php selected(in_array((int) $pick_option->id, $yatoon_popular_selected_ids, true)); ?>><?php echo esc_html($pick_label); ?></option>
    <?php endforeach; ?>
</select>
<p class="description"><?php esc_html_e( 'Hold Ctrl/Command to select multiple. If you choose services here, Popular Picks will show only these services in this order. Leave empty to use the automatic Favorite list.', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="yatoon_service_popular_label"><?php esc_html_e( 'Service Popular Badge', 'yatoon-booking-system' ); ?></label></th>
<td>
<input type="text" name="yatoon_service_popular_label" id="yatoon_service_popular_label" value="<?php echo esc_attr(get_option('yatoon_service_popular_label', 'Popular')); ?>" class="regular-text">
<p class="description"><?php esc_html_e( 'Shown on service cards when a service is marked Popular in Services.', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label for="yatoon_option_addon_group_label"><?php esc_html_e( 'Option &amp; Add-on Text', 'yatoon-booking-system' ); ?></label></th>
<td>
<div class="sbs-btn-control-grid" style="align-items:flex-start;max-width:760px;">
    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( 'Detail Kicker', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_customize_kicker" value="<?php echo esc_attr(get_option('yatoon_option_customize_kicker', 'Customize your service')); ?>" class="regular-text"></div>
    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( 'Top Eyebrow', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_related_eyebrow" value="<?php echo esc_attr(get_option('yatoon_option_related_eyebrow', 'Related choices')); ?>" class="regular-text"></div>
    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( 'Top Title', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_related_title" value="<?php echo esc_attr(get_option('yatoon_option_related_title', 'Choose what fits your visit')); ?>" class="regular-text"></div>
    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( 'Top Hint', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_related_hint" value="<?php echo esc_attr(get_option('yatoon_option_related_hint', 'Tap to select')); ?>" class="regular-text"></div>
    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( 'Main Option Title', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_main_group_label" value="<?php echo esc_attr(get_option('yatoon_option_main_group_label', 'Choose one option')); ?>" class="regular-text"></div>
                    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( 'Main Option Help', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_main_group_help" value="<?php echo esc_attr(get_option('yatoon_option_main_group_help', __( 'Pick the main style or variation for this service.', 'yatoon-booking-system' ))); ?>" class="regular-text"></div>
    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( 'Add-on Section Title', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_addon_group_label" id="yatoon_option_addon_group_label" value="<?php echo esc_attr(get_option('yatoon_option_addon_group_label', 'Recommended add-ons')); ?>" class="regular-text"></div>
                    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( 'Add-on Help', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_addon_group_help" value="<?php echo esc_attr(get_option('yatoon_option_addon_group_help', __( 'Optional extras you can add to this appointment.', 'yatoon-booking-system' ))); ?>" class="regular-text"></div>
    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( '1st Add-on Badge', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_recommended_badge_label" value="<?php echo esc_attr(get_option('yatoon_option_recommended_badge_label', 'Recommended')); ?>" class="regular-text"></div>
    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( '2nd Add-on Badge', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_popular_badge_label" value="<?php echo esc_attr(get_option('yatoon_option_popular_badge_label', 'Popular')); ?>" class="regular-text"></div>
    <div class="sbs-ctrl"><label class="sbs-ctrl-label"><?php esc_html_e( 'Other Add-on Badge', 'yatoon-booking-system' ); ?></label><input type="text" name="yatoon_option_addon_badge_label" value="<?php echo esc_attr(get_option('yatoon_option_addon_badge_label', 'Add-on')); ?>" class="regular-text"></div>
</div>
<p class="description"><?php esc_html_e( 'These labels control the service customization screen and add-on badges on the booking page.', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr>
<th><label><?php esc_html_e( 'Category Order &amp; Names', 'yatoon-booking-system' ); ?></label></th>
<td>
<?php
global $wpdb;
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$all_cats = yatoon_db_get_col("SELECT DISTINCT category FROM {$wpdb->prefix}yatoon_services WHERE category IS NOT NULL AND category != '' ORDER BY category");
$saved_order = get_option('yatoon_category_order', '');
if (is_array($saved_order)) { $saved_order = implode('
', $saved_order); }
$ordered_entries = array();
if ($saved_order && is_string($saved_order)) {
    $raw_lines = array_filter(array_map('trim', explode('
', $saved_order)));
    foreach ($raw_lines as $line) {
        if (strpos($line, '|') !== false) {
            list($label, $db) = explode('|', $line, 2);
            $ordered_entries[] = array('label' => trim($label), 'db' => trim($db));
        } else {
            $ordered_entries[] = array('label' => trim($line), 'db' => trim($line));
        }
    }
}
// Drop stale entries whose DB category was deleted/renamed via Manage Categories
$ordered_entries = array_values(array_filter($ordered_entries, function ( $entry ) use ( $all_cats ) {
    return in_array($entry['db'], $all_cats, true);
}));
// Add any new DB cats not yet in list
$existing_dbs = array_column($ordered_entries, 'db');
foreach ($all_cats as $c) {
    if (!in_array($c, $existing_dbs)) {
        $ordered_entries[] = array('label' => $c, 'db' => $c);
    }
}
?>
<p class="description" style="margin-bottom:10px;">
    <?php esc_html_e( 'Set the', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'order number', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'for each category (0 = first). Edit the', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'Display Name', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'to rename it on the booking page.', 'yatoon-booking-system' ); ?><br>
    <?php esc_html_e( 'Click', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'Save Settings', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'when done.', 'yatoon-booking-system' ); ?>
</p>
<table style="border-collapse:collapse; width:100%; max-width:560px;">
    <thead>
        <tr style="background:#f0f0f0;">
            <th style="padding:6px 10px; text-align:left; font-size:12px; color:#555;"><?php esc_html_e( 'Order', 'yatoon-booking-system' ); ?></th>
            <th style="padding:6px 10px; text-align:left; font-size:12px; color:#555;"><?php esc_html_e( 'Display Name', 'yatoon-booking-system' ); ?></th>
            <th style="padding:6px 10px; text-align:left; font-size:12px; color:#555;"><?php esc_html_e( 'DB Category', 'yatoon-booking-system' ); ?></th>
        </tr>
    </thead>
    <tbody id="sbs-cat-order-tbody">
    <?php foreach ($ordered_entries as $idx => $entry) : ?>
        <tr style="border-bottom:1px solid #e5e7eb;" data-db="<?php echo esc_attr($entry['db']); ?>">
            <td style="padding:6px 10px; width:70px;">
                <input type="number" class="sbs-cat-order-num" value="<?php echo esc_attr( $idx ); ?>" min="0" max="99"
                    style="width:55px; padding:4px 6px; border:1px solid #d1d5db; border-radius:4px; text-align:center;">
            </td>
            <td style="padding:6px 10px;">
                <input type="text" class="sbs-cat-label-input" value="<?php echo esc_attr($entry['label']); ?>"
                    style="width:100%; padding:4px 8px; border:1px solid #d1d5db; border-radius:4px; font-size:13px;">
            </td>
            <td style="padding:6px 10px; color:#9ca3af; font-size:12px;"><?php echo esc_html($entry['db']); ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<input type="hidden" name="yatoon_category_order" id="yatoon_category_order" value="">
<script>
jQuery(function($){
    function updateInput() {
        var rows = [];
        $('#sbs-cat-order-tbody tr').each(function(){
            rows.push({
                order: parseInt($(this).find('.sbs-cat-order-num').val()) || 0,
                label: $(this).find('.sbs-cat-label-input').val().trim(),
                db:    $(this).data('db')
            });
        });
        rows.sort(function(a,b){ return a.order - b.order; });
        var lines = rows.map(function(r){ return r.label + '|' + r.db; });
        $('#yatoon_category_order').val(lines.join("\n"));
    }
    $('#sbs-cat-order-tbody').on('input', 'input', updateInput);
    updateInput();
});
</script>
<p class="description" style="margin-top:8px; color:#6b7280;"><?php esc_html_e( 'Tip: Use 0, 1, 2, 3... to set order. Duplicate numbers are sorted alphabetically.', 'yatoon-booking-system' ); ?></p>
</td>
</tr>

<tr><th colspan="2">
<h2 class="sbs-section-head">&#128280; Button Labels, Fonts &amp; Colours</h2>
<p style="font-size:13px;color:#6b7280;margin:0 0 2px;"><?php esc_html_e( 'Rename and restyle every button to match your brand.', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'Tip:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Change "Add" &#8594; "Book", "Continue" &#8594; "Next", etc.', 'yatoon-booking-system' ); ?></p>
</th></tr>

<?php
sbs_btn_row('&#128722; ADD Button  (on each service)', 'yatoon_add_btn', array(
    'label' => 'Add', 'size' => 14, 'color' => '#ffffff', 'bg' => '#ec4899',
));
sbs_btn_row('&#9664; Back Button', 'yatoon_back_btn', array(
    'label' => 'Back', 'size' => 14, 'color' => '#374151', 'bg' => '#f3f4f6',
));
sbs_btn_row('&#9654; Continue Button', 'sbs_continue_btn', array(
    'label' => 'Continue', 'size' => 15, 'color' => '#ffffff', 'bg' => '#008a00',
));
sbs_btn_row('&#128197; "+ Add More Services" - Calendar page: top green banner (right side small button)', 'sbs_addmore3_btn', array(
    'label' => '+ Add More Services', 'size' => 13, 'color' => '#ffffff', 'bg' => '#e00000',
));
sbs_btn_row('&#128101; "+ Add Service for [Person]" - Calendar page: green banner per-person button', 'sbs_add_for_person_btn', array(
    'label' => 'Add service for', 'size' => 12, 'color' => '#374151', 'bg' => '#f3f4f6',
));
sbs_btn_row('&#128101; "+ Add Guest Together" - Calendar page: green banner guest button', 'sbs_add_guest_btn', array(
    'label' => 'Add guest together', 'size' => 12, 'color' => '#374151', 'bg' => '#ffffff',
));
sbs_btn_row('&#128203; "+ Add More Services" - Calendar page: bottom nav bar (next to Back button)', 'sbs_addmore2_btn', array(
    'label' => '+ Add More Services', 'size' => 16, 'color' => '#ffffff', 'bg' => '#e00000',
));
sbs_btn_row('&#128203; "Add Another Appointment" - Review &amp; Book page: top right corner', 'sbs_addmore_btn', array(
    'label' => 'Add Another Appointment', 'size' => 14, 'color' => '#ffffff', 'bg' => '#ec4899',
));
sbs_btn_row('&#9989; Confirm Button - 1 appointment (single)', 'sbs_confirm_single_btn', array(
    'label' => 'Confirm Booking', 'size' => 15, 'color' => '#ffffff', 'bg' => '#16a34a',
));
sbs_btn_row('&#9989; Confirm Button - 2 appointments (plural)', 'sbs_confirm_btn', array(
    'label' => 'Confirm All Bookings', 'size' => 15, 'color' => '#ffffff', 'bg' => '#16a34a',
));
?>

</table>
<?php submit_button('&#128190; Save All Settings', 'primary large'); ?>
</form>
</div>

<script>
jQuery(document).ready(function($) {
    var frame;

    // This screen is its own WordPress Settings API form, rather than the
    // older settings.php screen. Keep the Custom theme workflow here so it is
    // visible and works even when no unrelated settings-page script is loaded.
    var $customLibrary = $('#yatoon-brand-custom-theme-library');
    if ($customLibrary.length) {
        var customNonce = $customLibrary.data('nonce');
        var draftStorageKey = $customLibrary.data('draft-key');
        var editingThemeId = String($customLibrary.data('active-theme-id') || '');
        var editingThemeName = String($customLibrary.data('active-theme-name') || '');
        var $customDraft = $('#yatoon-brand-custom-theme-draft');
        var $customEditing = $('#yatoon-brand-custom-theme-editing');
        var $customName = $('#yatoon-brand-custom-theme-name');
        var $customSave = $('#yatoon-brand-save-custom-theme');
        var $customNew = $('#yatoon-brand-new-custom-theme');
        var $customStatus = $('#yatoon-brand-custom-theme-status');
        var $brandForm = $('#yatoon-brand-options-form');

        function customStatus(message, isError) {
            $customStatus.css({ color: isError ? '#b91c1c' : '#15803d', fontWeight: isError ? '' : '600' }).text(message || '');
        }

        function syncCustomControls() {
            var updating = editingThemeId !== '';
            $customEditing.text(updating ? 'Editing: ' + editingThemeName : 'New custom theme');
            $customSave.text(updating ? 'Save changes to ' + editingThemeName : 'Save new custom theme');
            $customName.prop('readonly', updating).attr('placeholder', updating ? 'Rename with the Rename button' : 'Name this custom theme');
            if (updating) $customName.val(editingThemeName);
        }

        function setEditingTheme(themeId, themeName) {
            editingThemeId = String(themeId || '');
            editingThemeName = String(themeName || '');
            $customName.val(editingThemeName);
            syncCustomControls();
        }

        function showDraft() {
            $customDraft.prop('hidden', false);
        }

        function currentThemeSettings() {
            var settings = {};
            $brandForm.serializeArray().forEach(function(field) {
                settings[field.name] = field.value;
            });
            return settings;
        }

        function loadThemeSettings(settings) {
            Object.keys(settings || {}).forEach(function(key) {
                $brandForm.find(':input').filter(function() {
                    return this.name === key;
                }).each(function() {
                    $(this).val(settings[key]).trigger('input').trigger('change');
                });
            });
        }

        function customThemeRow(theme) {
            var $row = $('<tr>').attr({
                'data-yatoon-brand-custom-theme-id': theme.id,
                'data-yatoon-brand-custom-theme-name': theme.name
            });
            $('<td>').append($('<strong>').text(theme.name)).appendTo($row);
            var $actions = $('<td>').appendTo($row);
            $('<button type="button" class="button yatoon-brand-edit-custom-theme">').text('Use and edit this theme').appendTo($actions);
            $('<button type="button" class="button yatoon-brand-rename-custom-theme">').text('Rename').appendTo($actions);
            $('<button type="button" class="button-link-delete yatoon-brand-delete-custom-theme">').text('Delete').appendTo($actions);
            return $row;
        }

        function refreshCustomThemeLibrary(themes, activeThemeId) {
            themes = Array.isArray(themes) ? themes : [];
            var limit = parseInt($customLibrary.data('theme-limit'), 10) || 1;
            var activeTheme = themes.find(function(theme) { return theme.id === activeThemeId; });
            var currentTheme = themes.find(function(theme) { return theme.id === editingThemeId; });
            var $wrap = $('#yatoon-brand-custom-theme-table-wrap').empty();
            if (themes.length) {
                var $table = $('<table class="widefat striped" style="max-width:760px;">').appendTo($wrap);
                $('<thead>').append($('<tr>').append($('<th>').text('Name'), $('<th>').text('Actions'))).appendTo($table);
                var $body = $('<tbody>').appendTo($table);
                themes.forEach(function(theme) { $body.append(customThemeRow(theme)); });
            }
            $customNew.prop('hidden', themes.length >= limit);
            if (activeTheme) setEditingTheme(activeTheme.id, activeTheme.name);
            else if (!currentTheme) setEditingTheme('', '');
        }

        function requestCustomTheme(action, payload, $button, onSuccess) {
            $button.prop('disabled', true);
            $.post(ajaxurl, $.extend({ action: action, nonce: customNonce }, payload)).done(function(response) {
                if (response && response.success) {
                    var data = response.data || {};
                    customStatus(data.message || 'Saved.');
                    try { window.sessionStorage.removeItem(draftStorageKey); } catch (ignore) {}
                    if (typeof onSuccess === 'function') {
                        onSuccess(data);
                    } else if (Array.isArray(data.themes)) {
                        refreshCustomThemeLibrary(data.themes, data.active_theme_id || '');
                    }
                    $button.prop('disabled', false);
                } else {
                    customStatus(response && response.data && response.data.message ? response.data.message : 'Could not save the custom theme.', true);
                    $button.prop('disabled', false);
                }
            }).fail(function() {
                customStatus('Network error. The custom theme was not changed.', true);
                $button.prop('disabled', false);
            });
        }

        try {
            if (window.sessionStorage.getItem(draftStorageKey) === '1') showDraft();
        } catch (ignore) {}
        syncCustomControls();

        $customNew.on('click', function() {
            setEditingTheme('', '');
            customStatus('Enter a name, then save the current controls as a new theme.');
            $customName.trigger('focus');
        });

        // Business identity and category labels are not part of a reusable
        // storefront theme. Visual controls are: colours, typography, skin,
        // and every button row.
        $brandForm.on('input change', 'input[type="color"], input[type="number"], input[type="range"], select, input[name$="_label"]', showDraft);
        $brandForm.on('submit', function() {
            if (!$customDraft.prop('hidden')) {
                try { window.sessionStorage.setItem(draftStorageKey, '1'); } catch (ignore) {}
            }
        });

        $customSave.on('click', function() {
            var themeId = editingThemeId;
            var name = $.trim($customName.val() || '');
            if (!name && themeId) name = editingThemeName;
            if (!name) {
                customStatus('Enter a name for the new custom theme.', true);
                $customName.trigger('focus');
                return;
            }
            customStatus(themeId ? 'Saving changes to ' + editingThemeName + '...' : 'Saving new custom theme...');
            requestCustomTheme('yatoon_save_custom_theme', {
                theme_id: themeId,
                name: name,
                settings_json: JSON.stringify(currentThemeSettings())
            }, $(this));
        });

        $(document).on('click', '.yatoon-brand-edit-custom-theme', function() {
            var $button = $(this);
            var $row = $button.closest('[data-yatoon-brand-custom-theme-id]');
            customStatus('Loading this theme for editing...');
            requestCustomTheme('yatoon_apply_custom_theme', { theme_id: $row.data('yatoon-brand-custom-theme-id') }, $button, function(data) {
                if (!data.theme) {
                    customStatus('The theme was applied, but its controls could not be loaded.', true);
                    return;
                }
                loadThemeSettings(data.theme.settings);
                setEditingTheme(data.theme.id, data.theme.name);
                customStatus('Editing ' + data.theme.name + '. It is active, its values are loaded below, and changes will save only to this theme.');
            });
        });

        $(document).on('click', '.yatoon-brand-rename-custom-theme', function() {
            var $button = $(this);
            var $row = $button.closest('[data-yatoon-brand-custom-theme-id]');
            var name = window.prompt('Custom theme name', $row.data('yatoon-brand-custom-theme-name') || '');
            if (name === null) return;
            name = $.trim(name);
            if (!name) {
                customStatus('Enter a theme name.', true);
                return;
            }
            customStatus('Renaming custom theme...');
            requestCustomTheme('yatoon_rename_custom_theme', { theme_id: $row.data('yatoon-brand-custom-theme-id'), name: name }, $button);
        });

        $(document).on('click', '.yatoon-brand-delete-custom-theme', function() {
            var $button = $(this);
            var $row = $button.closest('[data-yatoon-brand-custom-theme-id]');
            var name = $row.data('yatoon-brand-custom-theme-name') || 'this custom theme';
            if (!window.confirm('Delete ' + name + '? This cannot be undone.')) return;
            customStatus('Deleting custom theme...');
            requestCustomTheme('yatoon_delete_custom_theme', { theme_id: $row.data('yatoon-brand-custom-theme-id') }, $button);
        });
    }

    $('#sbs-upload-logo').on('click', function(e) {
        e.preventDefault();
        if (typeof wp === 'undefined' || typeof wp.media === 'undefined') {
            $('#sbs-logo-upload-error').show(); return;
        }
        if (frame) { frame.open(); return; }
        frame = wp.media({ title: 'Select Business Logo', button: { text: 'Use this logo' }, multiple: false, library: { type: 'image' } });
        frame.on('select', function() {
            var a = frame.state().get('selection').first().toJSON();
            $('#sbs_business_logo').val(a.url);
            $('#sbs_business_logo_id').val(a.id);
            $('#sbs-logo-preview').html('<img src="'+a.url+'" style="max-width:200px;max-height:100px;display:block;margin-bottom:8px;border:1px solid #e5e7eb;border-radius:6px;padding:4px;">');
            $('#sbs-upload-logo').text('Change Logo');
            if ($('#sbs-remove-logo').length === 0) {
                $('#sbs-upload-logo').after(' <button type="button" class="button" id="sbs-remove-logo" style="margin-left:8px;color:#dc2626;">Remove</button>');
            }
        });
        frame.open();
    });
    $(document).on('click', '#sbs-remove-logo', function(e) {
        e.preventDefault();
                if (!confirm(<?php echo wp_json_encode( __( 'Remove the business logo?', 'yatoon-booking-system' ) ); ?>)) return;
        $('#sbs_business_logo').val(''); $('#sbs_business_logo_id').val('');
        $('#sbs-logo-preview').html(''); $('#sbs-upload-logo').text('Upload Logo'); $(this).remove();
    });

    // Relative luminance for the opaque colors provided by the color inputs.
    function luminance(hex) {
        var rgb = hex.replace('#', '').match(/.{2}/g).map(function(part) {
            var channel = parseInt(part, 16) / 255;
            return channel <= 0.04045 ? channel / 12.92 : Math.pow((channel + 0.055) / 1.055, 2.4);
        });
        return rgb[0] * 0.2126 + rgb[1] * 0.7152 + rgb[2] * 0.0722;
    }
    function updateContrast($feedback, textColor, background) {
        if (!/^#[0-9a-f]{6}$/i.test(textColor) || !/^#[0-9a-f]{6}$/i.test(background)) return;
        var a = luminance(textColor), b = luminance(background);
        var ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        var label = <?php /* translators: %s: calculated text contrast ratio. */ echo wp_json_encode( __( 'Text contrast: %s:1.', 'yatoon-booking-system' ) ); ?>;
        var help = ratio < 4.5
            ? <?php echo wp_json_encode( __( 'This color combination may be hard to read. Aim for at least 4.5:1.', 'yatoon-booking-system' ) ); ?>
            : <?php echo wp_json_encode( __( 'Meets the 4.5:1 text contrast target.', 'yatoon-booking-system' ) ); ?>;
        $feedback.text(label.replace('%s', ratio.toFixed(2)) + ' ' + help);
    }

    // Live preview
    function updatePreview($row) {
        var prefix  = $row.find('.sbs-preview-btn').data('prefix');
        if (!prefix) return;
        var label   = $row.find('input[name="'+prefix+'_label"]').val()       || 'Button';
        var textCol = $row.find('input[name="'+prefix+'_text_color"]').val()  || '#ffffff';
        var bgCol   = $row.find('input[name="'+prefix+'_bg_color"]').val()    || '#ec4899';
        var size    = $row.find('input[name="'+prefix+'_size"]').val()        || '14';
        var radius  = $row.find('input[name="'+prefix+'_radius"]').val();
        var fontSel = $row.find('select[name="'+prefix+'_font"]').val();
        var css = { background: bgCol, color: textCol, 'font-size': size+'px' };
        if (radius !== undefined && radius !== '') {
            css['border-radius'] = radius + 'px';
            css['--yatoon-preview-radius'] = radius + 'px';
        }
        if (fontSel) css['font-family'] = fontSel;
        $row.find('.sbs-preview-btn').text(label).css(css);
        updateContrast($row.find('.sbs-contrast-feedback'), textCol, bgCol);
    }
    $('.sbs-btn-row').each(function() {
        var $row = $(this);
        updatePreview($row);
        $row.find('input, select').on('input change', function() { updatePreview($row); });
    });

    function updateSkinPreview() {
        var $contrast = $('#yatoon-primary-contrast-feedback');
        if (!$contrast.length) {
            $contrast = $('<p id="yatoon-primary-contrast-feedback" class="description" role="status" aria-live="polite"></p>');
            $('#yatoon-primary-action-preview').after($contrast);
        }
        updateContrast($contrast, $('#yatoon_primary_button_text_color').val() || '#ffffff', $('#yatoon_primary_button_bg_color').val() || '#008a00');
        var cardRadius = $('#sbs_card_radius').val() || '14';
        $('#yatoon-primary-action-preview').css({
            background: $('#yatoon_primary_button_bg_color').val() || '#008a00',
            color: $('#yatoon_primary_button_text_color').val() || '#ffffff',
            'font-size': ($('#yatoon_primary_button_font_size').val() || '16') + 'px',
            'border-radius': ($('#yatoon_primary_button_radius').val() || '999') + 'px',
            '--yatoon-preview-radius': ($('#yatoon_primary_button_radius').val() || '999') + 'px'
        });
        $('#yatoon-preview-btn').css({
            background: $('#yatoon_primary_button_bg_color').val() || $('#yatoon_primary_color').val() || '#008a00',
            color: $('#yatoon_primary_button_text_color').val() || '#ffffff',
            'font-size': ($('#yatoon_primary_button_font_size').val() || '16') + 'px',
            'border-radius': ($('#yatoon_primary_button_radius').val() || '999') + 'px'
        });
        $('#yatoon-color-preview').css({ background: $('#yatoon_plugin_page_bg_color').val() || '#ffffff' });
        $('#yatoon-preview-service-card').css({
            background: $('#yatoon_plugin_card_bg_color').val() || '#ffffff',
            'border-color': $('#yatoon_plugin_border_color').val() || '#e5e7eb',
            'border-radius': cardRadius + 'px'
        });
    }
    $('#yatoon_primary_button_bg_color, #yatoon_primary_button_text_color, #yatoon_primary_button_font_size, #yatoon_primary_button_radius, #yatoon_plugin_page_bg_color, #yatoon_plugin_card_bg_color, #yatoon_plugin_border_color, #sbs_card_radius').on('input change', updateSkinPreview);
    updateSkinPreview();
});
</script>
