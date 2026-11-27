<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$ai_available = class_exists( 'YATOON_AI' ) && YATOON_AI::is_text_available();
$ai_status    = class_exists( 'YATOON_AI' ) ? YATOON_AI::status_message() : __( 'AI requires WordPress 7.0 or newer.', 'yatoon-booking-system' );
$connector_url = admin_url( 'options-connectors.php' );
$frontend_title_value = trim( (string) get_option( 'yatoon_ai_frontend_title', __( 'Not sure what to book?', 'yatoon-booking-system' ) ) );
// Exact historical option values: keep untranslated so previously saved English defaults can be upgraded safely.
if ( in_array( $frontend_title_value, array( 'AI Style Assistant', 'Need help choosing?', 'Need Help Booking? Let AI Help' ), true ) || $frontend_title_value === '' ) {
    $frontend_title_value = __( 'Not sure what to book?', 'yatoon-booking-system' );
}
$privacy_note_value = trim( (string) get_option( 'yatoon_ai_privacy_note', __( 'Please do not include medical, payment, or other sensitive information.', 'yatoon-booking-system' ) ) );
// Exact historical option values: these are comparison keys, not text rendered to the user.
if ( in_array( $privacy_note_value, array( 'Privacy note: Please avoid sensitive, medical, or payment details.', 'For your privacy, please avoid sharing sensitive or payment information.' ), true ) || $privacy_note_value === '' ) {
    $privacy_note_value = __( 'Please do not include medical, payment, or other sensitive information.', 'yatoon-booking-system' );
}
$provider_labels = array(
    'google'    => 'Google Gemini',
    'openai'    => 'OpenAI',
    'anthropic' => 'Anthropic Claude',
);
$provider_order = get_option( 'yatoon_ai_provider_order', array( 'google', 'openai', 'anthropic' ) );
if ( is_string( $provider_order ) ) {
    $decoded = json_decode( $provider_order, true );
    $provider_order = is_array( $decoded ) ? $decoded : explode( ',', $provider_order );
}
$provider_order = array_values( array_unique( array_intersect( array_map( 'sanitize_key', (array) $provider_order ), array_keys( $provider_labels ) ) ) );
foreach ( array_keys( $provider_labels ) as $provider_key ) {
    if ( ! in_array( $provider_key, $provider_order, true ) ) {
        $provider_order[] = $provider_key;
    }
}
$model_catalog = YATOON_AI::model_catalog();
$model_roles = YATOON_AI::model_roles();
$model_defaults = YATOON_AI::model_defaults();
$concierge_display_scope = sanitize_key( (string) get_option( 'yatoon_concierge_display_scope', 'sitewide' ) );
$concierge_display_pages = get_option( 'yatoon_concierge_display_pages', array() );
if ( ! is_array( $concierge_display_pages ) ) {
    $concierge_display_pages = array_filter( array_map( 'absint', explode( ',', (string) $concierge_display_pages ) ) );
}
$concierge_display_pages = array_map( 'absint', $concierge_display_pages );
$concierge_pages = get_pages( array(
    'post_status' => 'publish',
    'sort_column' => 'post_title',
    'sort_order'  => 'asc',
) );
?>
<div class="wrap sbs-admin-page yatoon-settings-page yatoon-ai-admin-page">
    <style>
        .yatoon-ai-hero {
            margin: 18px 0 20px;
            padding: 22px;
            border-radius: 8px;
            background: linear-gradient(135deg, #eef2ff 0%, #fdf2f8 100%);
            border: 1px solid #dbe4ef;
        }
        .yatoon-ai-hero h1 { margin: 0 0 8px; }
        .yatoon-ai-hero p { max-width: 760px; font-size: 15px; }
        .yatoon-ai-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.1fr) minmax(280px, .9fr);
            gap: 16px;
        }
        .yatoon-ai-panel {
            background: #fff;
            border: 1px solid #dcdcde;
            border-radius: 8px;
            padding: 18px;
        }
        .yatoon-ai-status {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 7px 10px;
            border-radius: 999px;
            font-weight: 700;
            background: <?php echo $ai_available ? '#ecfdf5' : '#fffbeb'; ?>;
            color: <?php echo $ai_available ? '#166534' : '#92400e'; ?>;
        }
        .yatoon-ai-dot {
            width: 8px;
            height: 8px;
            border-radius: 999px;
            background: <?php echo $ai_available ? '#22c55e' : '#f59e0b'; ?>;
        }
        .yatoon-ai-feature {
            margin: 12px 0;
            padding: 12px;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            background: #f9fafb;
        }
        .yatoon-ai-feature strong { display: block; margin-bottom: 4px; }
        .yatoon-ai-feature p { margin: 0; color: #646970; }
        .yatoon-ai-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 14px; }
        .yatoon-ai-provider-row {
            display: grid;
            grid-template-columns: 42px minmax(150px, .8fr) minmax(210px, 1fr);
            gap: 10px;
            align-items: center;
            margin: 8px 0;
        }
        .yatoon-ai-provider-row select { width: 100%; max-width: 100%; }
        .yatoon-ai-provider-rank {
            width: 32px;
            height: 32px;
            border-radius: 999px;
            background: #eef2ff;
            color: #3730a3;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        @media (max-width: 700px) { .yatoon-ai-provider-row { grid-template-columns: 1fr; } }
        @media (max-width: 900px) { .yatoon-ai-grid { grid-template-columns: 1fr; } }
    </style>

    <?php if ( isset( $_GET['saved'] ) ) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'AI Assistant settings saved.', 'yatoon-booking-system' ); ?></p></div>
    <?php endif; ?>
    <?php
    // 4.7.2: the chat window is printed into the page HTML, so a page cache or
    // a CDN in front of the site can keep serving a page that still has it -
    // or is still missing it - after the scope changed. Saving purges every
    // cache plugin we can reach from PHP, but nothing running outside this
    // server, so say so plainly instead of leaving the owner to conclude the
    // setting is broken.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice.
    if ( isset( $_GET['scope_changed'] ) ) :
        ?>
        <div class="notice notice-warning is-dismissible">
            <p>
                <strong><?php esc_html_e( 'Chat display changed.', 'yatoon-booking-system' ); ?></strong>
                <?php esc_html_e( 'Page caches on this site were cleared automatically. If you use Cloudflare or another CDN, purge it there as well, then reload the front end in a private window - a cached copy of a page can keep showing (or hiding) the chat window until it expires.', 'yatoon-booking-system' ); ?>
            </p>
        </div>
    <?php endif; ?>

    <div class="yatoon-ai-hero">
        <h1><?php esc_html_e( 'Yatoon AI Assistant', 'yatoon-booking-system' ); ?></h1>
        <p><?php esc_html_e( 'Make AI obvious to salon owners and useful for customers: service recommendations on the booking page, service description writing in the admin, plus staff-reviewed reply drafts in Pro.', 'yatoon-booking-system' ); ?></p>
        <span class="yatoon-ai-status"><span class="yatoon-ai-dot"></span><?php echo esc_html( $ai_status ); ?></span>
    </div>

    <div class="notice notice-info inline" style="margin:0 0 20px;padding:10px 14px;">
        <p><strong><?php esc_html_e( 'AI is opt-in.', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'New installations keep every customer-facing AI feature off. Connecting a provider does not publish anything by itself. Turn on only the feature you want below; the floating Chat Concierge and the smaller booking-form Style Assistant are separate.', 'yatoon-booking-system' ); ?></p>
    </div>

    <div class="yatoon-ai-grid">
        <div class="yatoon-ai-panel">
            <h2><?php esc_html_e( 'AI Feature Switches', 'yatoon-booking-system' ); ?></h2>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'yatoon_save_ai_settings' ); ?>
                <input type="hidden" name="action" value="yatoon_save_ai_settings">

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Booking-form Style Assistant', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="yatoon_ai_service_helper_enabled" value="1" <?php checked( get_option( 'yatoon_ai_service_helper_enabled', '0' ), '1' ); ?>>
                                <?php esc_html_e( 'Show the AI Style Assistant on the booking form.', 'yatoon-booking-system' ); ?>
                            </label>
                            <p class="description"><?php esc_html_e( 'Optional and separate from Chat Concierge. Customers describe their desired look, length, occasion, or budget; AI suggests matching services from your real service list.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'AI Reschedule Assistant', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="yatoon_ai_reschedule_assistant_enabled" value="1" <?php checked( get_option( 'yatoon_ai_reschedule_assistant_enabled', '0' ), '1' ); ?>>
                                <?php esc_html_e( 'Let customers describe a new time in their own words when rescheduling.', 'yatoon-booking-system' ); ?>
                            </label>
                            <p class="description"><?php esc_html_e( 'In "My Appointments", customers can type something like "next Thursday afternoon" instead of using the date picker. AI only reads off your real open time slots and never invents availability — the customer still confirms the exact time before anything changes.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Frontend Assistant Text', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <input type="text" class="regular-text" name="yatoon_ai_frontend_title" value="<?php echo esc_attr( $frontend_title_value ); ?>" placeholder="<?php esc_attr_e( 'Not sure what to book?', 'yatoon-booking-system' ); ?>">
                            <p class="description"><?php esc_html_e( 'This text appears on the collapsed AI button and the expanded assistant title.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Privacy Note Text', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <input type="text" class="regular-text" name="yatoon_ai_privacy_note" value="<?php echo esc_attr( $privacy_note_value ); ?>" placeholder="<?php esc_attr_e( 'Please do not include medical, payment, or other sensitive information.', 'yatoon-booking-system' ); ?>">
                            <p class="description"><?php esc_html_e( 'Small text shown under the AI input box. Keep it short so the customer form stays clean.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Frontend Assistant Style', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label>
                                <?php esc_html_e( 'Text size', 'yatoon-booking-system' ); ?>
                                <input type="number" name="yatoon_ai_frontend_font_size" value="<?php echo esc_attr( get_option( 'yatoon_ai_frontend_font_size', '14' ) ); ?>" min="11" max="24" step="1" style="width:80px;"> px
                            </label>
                            <label style="margin-left:14px;">
                                <?php esc_html_e( 'Text color', 'yatoon-booking-system' ); ?>
                                <input type="color" name="yatoon_ai_frontend_text_color" value="<?php echo esc_attr( get_option( 'yatoon_ai_frontend_text_color', '#111827' ) ); ?>">
                            </label>
                            <label style="margin-left:14px;">
                                <?php esc_html_e( 'Background', 'yatoon-booking-system' ); ?>
                                <input type="color" name="yatoon_ai_frontend_bg_color" value="<?php echo esc_attr( get_option( 'yatoon_ai_frontend_bg_color', '#f8fafc' ) ); ?>">
                            </label>
                            <p class="description"><?php esc_html_e( 'Controls the collapsed AI button style. Text size and color also apply to the expanded assistant title.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Service Description Helper', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <strong><?php esc_html_e( 'Available in Services.', 'yatoon-booking-system' ); ?></strong>
                            <p class="description"><?php esc_html_e( 'Use AI to turn short service notes into clearer customer-facing descriptions, based on the service name, category, duration, price, and current text.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Frontend AI Performance', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <select name="yatoon_ai_frontend_profile">
                                <option value="fast" <?php selected( get_option( 'yatoon_ai_frontend_profile', 'fast' ), 'fast' ); ?>><?php esc_html_e( 'Fast & free-tier friendly (recommended)', 'yatoon-booking-system' ); ?></option>
                                <option value="balanced" <?php selected( get_option( 'yatoon_ai_frontend_profile', 'fast' ), 'balanced' ); ?>><?php esc_html_e( 'Balanced', 'yatoon-booking-system' ); ?></option>
                                <option value="quality" <?php selected( get_option( 'yatoon_ai_frontend_profile', 'fast' ), 'quality' ); ?>><?php esc_html_e( 'Quality first (slower, more usage)', 'yatoon-booking-system' ); ?></option>
                            </select>
                            <label style="margin-left:14px;">
                                <?php esc_html_e( 'Reuse identical answers for', 'yatoon-booking-system' ); ?>
                                <input type="number" name="yatoon_ai_cache_minutes" value="<?php echo esc_attr( get_option( 'yatoon_ai_cache_minutes', 30 ) ); ?>" min="5" max="120" step="5" style="width:76px;"> <?php esc_html_e( 'minutes', 'yatoon-booking-system' ); ?>
                            </label>
                            <label style="display:block;margin-top:10px;">
                                <?php esc_html_e( 'Site-wide provider requests per hour', 'yatoon-booking-system' ); ?>
                                <input type="number" name="yatoon_ai_provider_hourly_cap" value="<?php echo esc_attr( get_option( 'yatoon_ai_provider_hourly_cap', 60 ) ); ?>" min="60" max="10000" step="60" style="width:96px;">
                            </label>
                            <p class="description"><?php esc_html_e( 'Fast mode limits front-desk waiting, skips schedule calculations unless the customer asks about availability, and falls back to clickable menu matches instead of showing a dead-end busy error. Repeated identical questions reuse a recent answer and do not consume another AI request. The hourly cap limits provider-backed requests across the entire site; lower values reduce cost but may make AI features reach local fallback sooner.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'AI Providers & Models', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <p class="description" style="margin-top:0;"><?php esc_html_e( 'Choose one model per provider and set the order above. Yatoon tries your selected models in that order, then inexpensive compatibility models if needed. Availability depends on your connected account and provider plugin.', 'yatoon-booking-system' ); ?></p>
                            <p class="notice notice-warning inline" style="padding:10px 12px;"><?php esc_html_e( 'Data flow: after the customer checks the consent box, their AI-helper text and a limited service/availability snapshot may be sent to the first available configured provider. Yatoon does not send customer contact details and does not store the raw request; providers may retain data under their own terms. Do not enable this feature until your privacy notice identifies the providers and applicable retention terms.', 'yatoon-booking-system' ); ?></p>
                            <?php for ( $i = 0; $i < 3; $i++ ) : ?>
                                <?php $current_provider = $provider_order[ $i ] ?? array_keys( $provider_labels )[ $i ]; ?>
                                <div class="yatoon-ai-provider-row">
                                    <span class="yatoon-ai-provider-rank"><?php echo esc_html( (string) ( $i + 1 ) ); ?></span>
                                    <select name="yatoon_ai_provider_order[]">
                                        <?php foreach ( $provider_labels as $provider_key => $provider_label ) : ?>
                                            <option value="<?php echo esc_attr( $provider_key ); ?>" <?php selected( $current_provider, $provider_key ); ?>><?php echo esc_html( $provider_label ); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <span class="description"><?php esc_html_e( 'Fallback priority', 'yatoon-booking-system' ); ?></span>
                                </div>
                            <?php endfor; ?>
                            <div style="height:8px;"></div>
                            <?php foreach ( $provider_labels as $provider_key => $provider_label ) : ?>
                                <div class="yatoon-ai-provider-row">
                                    <span class="yatoon-ai-provider-rank">*</span>
                                    <strong><?php echo esc_html( $provider_label ); ?></strong>
                                    <select name="yatoon_ai_model_<?php echo esc_attr( $provider_key ); ?>">
                                        <?php
                                        $selected_model = get_option( 'yatoon_ai_model_' . $provider_key, $model_defaults[ $provider_key ] );
                                        if ( ! isset( $model_catalog[ $provider_key ][ $selected_model ] ) ) {
                                            $selected_model = $model_defaults[ $provider_key ];
                                        }
                                        $model_groups = array();
                                        foreach ( $model_catalog[ $provider_key ] as $model_key => $model_meta ) {
                                            $group = 'compatibility' === $model_meta[1] ? 'compatibility' : 'current';
                                            $model_groups[ $group ][ $model_key ] = $model_meta;
                                        }
                                        foreach ( $model_groups as $model_group => $group_models ) :
                                        ?>
                                            <optgroup label="<?php echo esc_attr( 'current' === $model_group ? __( 'Current models', 'yatoon-booking-system' ) : __( 'Previous generation / compatibility', 'yatoon-booking-system' ) ); ?>">
                                            <?php foreach ( $group_models as $model_key => $model_meta ) : ?>
                                                <option value="<?php echo esc_attr( $model_key ); ?>" <?php selected( $selected_model, $model_key ); ?>><?php echo esc_html( $model_meta[0] . ' — ' . $model_roles[ $model_meta[1] ] ); ?></option>
                                            <?php endforeach; ?>
                                            </optgroup>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            <?php endforeach; ?>
                            <?php $last_route = (array) get_option( 'yatoon_ai_last_route', array() ); ?>
                            <p class="description"><?php echo esc_html( ! empty( $last_route['model'] ) ? sprintf( /* translators: 1: provider, 2: model, 3: attempts, 4: completed at */ __( 'Last successful AI request: %1$s / %2$s · attempts: %3$d · %4$s', 'yatoon-booking-system' ), $last_route['provider'] ?? '', $last_route['model'], (int) ( $last_route['attempts'] ?? 0 ), ! empty( $last_route['completed_at'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $last_route['completed_at'] ) ) : '' ) : __( 'No successful model call has been recorded by this build yet.', 'yatoon-booking-system' ) ); ?></p>
                            <p class="description"><strong><?php esc_html_e( 'Everyday-value options:', 'yatoon-booking-system' ); ?></strong> GPT-6 Luna · Gemini 3.5 Flash-Lite · Claude Haiku 5.5</p>
                            <p class="description"><a href="<?php echo esc_url( $connector_url ); ?>"><?php esc_html_e( 'Open AI connections', 'yatoon-booking-system' ); ?></a></p>
                            <p class="description"><?php esc_html_e( 'Start with the everyday-value option for routine salon tasks. Choose a mainstream or high-capability model for harder requests. Higher-capability models may cost more. Unavailable models are skipped, and a provider-wide rate limit moves to the next provider.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Frontend Display', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <select name="yatoon_ai_display_mode">
                                <option value="collapsed" <?php selected( get_option( 'yatoon_ai_display_mode', 'collapsed' ), 'collapsed' ); ?>><?php esc_html_e( 'Collapsed button', 'yatoon-booking-system' ); ?></option>
                                <option value="expanded" <?php selected( get_option( 'yatoon_ai_display_mode', 'collapsed' ), 'expanded' ); ?>><?php esc_html_e( 'Expanded panel', 'yatoon-booking-system' ); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e( 'Choose whether the AI Style Assistant opens visibly or starts as a compact button customers can expand.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat Concierge', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="yatoon_concierge_enabled" value="1" <?php checked( get_option( 'yatoon_concierge_enabled', '0' ), '1' ); ?>>
                                <?php esc_html_e( 'Show the chat window that books appointments on its own.', 'yatoon-booking-system' ); ?>
                            </label>
                            <p class="description">
                                <?php esc_html_e( 'Available in Free and Pro. A floating button in the corner lets the customer describe what they want, choose from real services and open times, provide their details, and review a summary. Nothing is booked until the customer confirms; the booking then runs through the same checks and confirmation messages as the booking form.', 'yatoon-booking-system' ); ?>
                            </p>
                            <p class="description">
                                <strong><?php esc_html_e( 'Note:', 'yatoon-booking-system' ); ?></strong>
                                <?php esc_html_e( 'This switch controls only the floating chat window. The AI Style Assistant inside the booking form has its own switch (Customer Service Helper, above) and keeps working when this one is off.', 'yatoon-booking-system' ); ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat: Where to show', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <select name="yatoon_concierge_display_scope">
                                <option value="sitewide" <?php selected( $concierge_display_scope, 'sitewide' ); ?>><?php esc_html_e( 'Entire public site', 'yatoon-booking-system' ); ?></option>
                                <option value="pages" <?php selected( $concierge_display_scope, 'pages' ); ?>><?php esc_html_e( 'Selected WordPress pages only', 'yatoon-booking-system' ); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e( 'Use the first option for a general customer-facing assistant. Use selected pages when this WordPress site also contains staff tools, dashboards, or unrelated plugins.', 'yatoon-booking-system' ); ?></p>
                            <div style="max-width:620px;max-height:230px;overflow:auto;margin-top:10px;padding:10px 12px;border:1px solid #dcdcde;border-radius:6px;background:#f6f7f7;">
                                <?php if ( empty( $concierge_pages ) ) : ?>
                                    <p class="description" style="margin:0;"><?php esc_html_e( 'No published WordPress pages were found yet.', 'yatoon-booking-system' ); ?></p>
                                <?php else : ?>
                                    <?php foreach ( $concierge_pages as $concierge_page ) : ?>
                                        <label style="display:block;margin:6px 0;">
                                            <input type="checkbox" name="yatoon_concierge_display_pages[]" value="<?php echo esc_attr( $concierge_page->ID ); ?>" <?php checked( in_array( (int) $concierge_page->ID, $concierge_display_pages, true ) ); ?>>
                                            <?php echo esc_html( $concierge_page->post_title ?: __( '(no title)', 'yatoon-booking-system' ) ); ?>
                                            <span class="description"> — <?php echo esc_html( wp_make_link_relative( (string) get_permalink( $concierge_page->ID ) ) ); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                            <label style="display:block;margin-top:12px;">
                                <input type="checkbox" name="yatoon_concierge_exclude_staff_portal" value="1" <?php checked( get_option( 'yatoon_concierge_exclude_staff_portal', '1' ), '1' ); ?>>
                                <?php esc_html_e( 'Always hide on the Staff Portal page', 'yatoon-booking-system' ); ?>
                            </label>
                            <p class="description"><?php esc_html_e( 'Recommended. This prevents the customer chat from appearing inside the employee/staff workspace, even when the assistant is set to show across the site.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat: Website Knowledge', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="yatoon_concierge_site_knowledge" value="1" <?php checked( get_option( 'yatoon_concierge_site_knowledge', '1' ), '1' ); ?>>
                                <?php esc_html_e( 'Answer from this site\'s published public pages and posts.', 'yatoon-booking-system' ); ?>
                            </label>
                            <p class="description"><?php esc_html_e( 'Recommended for a site-wide chat window. The index is built separately inside each WordPress installation. Drafts, private or password-protected pages, admin screens, bookings, customer records and payment data are excluded. Only a few pages relevant to each question are sent with that request.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat: Move &amp; Cancel', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="yatoon_concierge_manage_enabled" value="1" <?php checked( get_option( 'yatoon_concierge_manage_enabled', '1' ), '1' ); ?>>
                                <?php esc_html_e( 'Let returning customers reschedule or cancel from the chat.', 'yatoon-booking-system' ); ?>
                            </label>
                            <p class="description"><?php esc_html_e( 'The customer verifies a one-time code sent to their email or phone first, exactly as in the customer portal. Requires the Customer Portal module.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat: Waitlist', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="yatoon_concierge_waitlist_enabled" value="1" <?php checked( get_option( 'yatoon_concierge_waitlist_enabled', '1' ), '1' ); ?>>
                                <?php esc_html_e( 'Offer the waitlist when the requested day is fully booked.', 'yatoon-booking-system' ); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat: Replace Text Us', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="yatoon_concierge_replace_textus" value="1" <?php checked( get_option( 'yatoon_concierge_replace_textus', '1' ), '1' ); ?>>
                                <?php esc_html_e( 'Let the chat window take over the Text Us button.', 'yatoon-booking-system' ); ?>
                            </label>
                            <p class="description"><?php esc_html_e( 'Recommended - one floating button in the corner instead of two. Leaving a message for a human moves inside the chat and still arrives on the Messages page. Untick to keep both buttons. Your Text Us setting itself is never changed, so turning the chat off brings it straight back.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat: Button Label', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <input type="text" class="regular-text" name="yatoon_concierge_title" value="<?php echo esc_attr( get_option( 'yatoon_concierge_title', '' ) ); ?>" placeholder="<?php esc_attr_e( 'AI Assistant', 'yatoon-booking-system' ); ?>">
                            <p class="description"><?php esc_html_e( 'Shown on the floating button and under your business name in the chat header.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat: Accent Colour', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label style="display:block;margin-bottom:8px;">
                                <input type="checkbox" name="yatoon_concierge_accent_follow" value="1" <?php checked( '1', (string) get_option( 'yatoon_concierge_accent_follow', '1' ) ); ?>>
                                <?php esc_html_e( 'Follow the booking theme colour', 'yatoon-booking-system' ); ?>
                            </label>
                            <input type="color" name="yatoon_concierge_accent_color" value="<?php echo esc_attr( get_option( 'yatoon_concierge_accent_color', '#111827' ) ); ?>">
                            <p class="description"><?php esc_html_e( 'Used for the button, the customer bubbles and the Confirm action. With the box ticked, pages that show the booking form use its live theme colour (including seasonal themes); this colour is used on other pages.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat: Opening Line', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <textarea name="yatoon_concierge_greeting" rows="2" class="large-text" placeholder="<?php echo esc_attr__( "Hi! Tell me what you'd like done and roughly when, and I'll get you booked.", 'yatoon-booking-system' ); ?>"><?php echo esc_textarea( get_option( 'yatoon_concierge_greeting', '' ) ); ?></textarea>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Chat: House Facts', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <textarea name="yatoon_concierge_facts" rows="7" class="large-text" placeholder="<?php echo esc_attr__( "Parking is free behind the building.\nAcrylic Gel suits guests who want added length and durability.\nGel Manicure suits natural nails and a lighter, shorter-wear result.\nWe take walk-ins until 4pm.", 'yatoon-booking-system' ); ?>"><?php echo esc_textarea( get_option( 'yatoon_concierge_facts', '' ) ); ?></textarea>
                            <p class="description"><?php esc_html_e( 'One verified fact per line. Include practical service guidance such as the look, length, durability, maintenance, budget or occasion each service suits, plus policies or details not already on the website. The assistant asks the team to follow up when an answer is not covered rather than guessing.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                </table>

                <?php submit_button( __( 'Save AI Settings', 'yatoon-booking-system' ) ); ?>
            </form>
        </div>

        <div class="yatoon-ai-panel">
            <h2><?php esc_html_e( 'Setup Checklist', 'yatoon-booking-system' ); ?></h2>
            <div class="yatoon-ai-feature">
                <strong><?php esc_html_e( '1. WordPress 7.0 AI Client', 'yatoon-booking-system' ); ?></strong>
                <p><?php esc_html_e( 'WordPress 6.9 remains supported. AI appears as a visible feature panel, but generation requires WordPress 7.0 AI Client support.', 'yatoon-booking-system' ); ?></p>
            </div>
            <div class="yatoon-ai-feature">
                <strong><?php esc_html_e( '2. Connect an AI provider', 'yatoon-booking-system' ); ?></strong>
                <p><?php esc_html_e( 'Use WordPress Settings > Connectors. Yatoon does not store AI API keys or charge for AI usage.', 'yatoon-booking-system' ); ?></p>
            </div>
            <div class="yatoon-ai-feature">
                <strong><?php esc_html_e( '3. Provider priority', 'yatoon-booking-system' ); ?></strong>
                <p><?php esc_html_e( 'Yatoon follows the provider order shown on the left. Temporary overloads and rate limits automatically fall through to another current model or connected provider.', 'yatoon-booking-system' ); ?></p>
            </div>
            <div class="yatoon-ai-feature">
                <strong><?php esc_html_e( '4. Improve service descriptions', 'yatoon-booking-system' ); ?></strong>
                <p><?php esc_html_e( 'Open Services, edit a service, and use Improve with AI so customers and the AI Style Assistant have better service details.', 'yatoon-booking-system' ); ?></p>
            </div>
            <div class="yatoon-ai-feature">
                <strong><?php esc_html_e( '5. Preview the booking page', 'yatoon-booking-system' ); ?></strong>
                <p><?php esc_html_e( 'The AI Style Assistant appears above the service list when the switch is on.', 'yatoon-booking-system' ); ?></p>
            </div>
            <div class="yatoon-ai-actions">
                <a class="button button-primary" href="<?php echo esc_url( $connector_url ); ?>"><?php esc_html_e( 'Open Connectors', 'yatoon-booking-system' ); ?></a>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-booking-system' ) ); ?>"><?php esc_html_e( 'General Settings', 'yatoon-booking-system' ); ?></a>
            </div>
        </div>
    </div>
</div>
