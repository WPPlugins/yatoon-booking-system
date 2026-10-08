<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Simplified booking form - uses Square native booking widget
 */
?>

<?php
$yatoon_booking_template = sanitize_key((string) get_option('yatoon_booking_template', 'beauty'));
if (!in_array($yatoon_booking_template, array('clean', 'beauty', 'luxury', 'modern', 'festive-red', 'halloween', 'emerald'), true)) {
    $yatoon_booking_template = 'beauty';
}
$yatoon_booking_color_scheme = sanitize_key((string) get_option('yatoon_booking_color_scheme', 'follow-system'));
if (!in_array($yatoon_booking_color_scheme, array('follow-system', 'light', 'dark'), true)) {
    $yatoon_booking_color_scheme = 'follow-system';
}
$yatoon_snowfall_enabled = get_option('yatoon_booking_snowfall_enabled', '0') === '1';
$yatoon_bats_enabled = get_option('yatoon_booking_bats_enabled', '0') === '1';
$yatoon_pumpkins_enabled = get_option('yatoon_booking_pumpkins_enabled', '0') === '1';
$yatoon_emerald_effect_enabled = get_option('yatoon_booking_emerald_effect_enabled', '0') === '1';
$yatoon_leaves_enabled = get_option('yatoon_booking_leaves_enabled', '0') === '1';
YATOON_Service_Pricing::preload( $services );
?>
<div class="sbs-booking-container sbs-hybrid-mode yatoon-template-<?php echo esc_attr($yatoon_booking_template); ?><?php echo $yatoon_snowfall_enabled && 'festive-red' === $yatoon_booking_template ? ' yatoon-festive-snowfall' : ''; ?><?php echo $yatoon_bats_enabled && 'halloween' === $yatoon_booking_template ? ' yatoon-halloween-bats' : ''; ?><?php echo $yatoon_pumpkins_enabled && 'halloween' === $yatoon_booking_template ? ' yatoon-halloween-pumpkins' : ''; ?><?php echo $yatoon_emerald_effect_enabled && 'emerald' === $yatoon_booking_template ? ' yatoon-emerald-sparkles' : ''; ?><?php echo $yatoon_leaves_enabled && 'emerald' === $yatoon_booking_template ? ' yatoon-emerald-leaves' : ''; ?>" data-yatoon-color-scheme="<?php echo esc_attr($yatoon_booking_color_scheme); ?>">
    <?php if ($yatoon_snowfall_enabled && 'festive-red' === $yatoon_booking_template) : ?>
    <div class="yatoon-snowfall-layer" aria-hidden="true">
        <span class="yatoon-snowflake">❄</span><span class="yatoon-snowflake">❅</span><span class="yatoon-snowflake">❄</span><span class="yatoon-snowflake">❆</span><span class="yatoon-snowflake">❅</span><span class="yatoon-snowflake">❄</span><span class="yatoon-snowflake">❆</span>
    </div>
    <?php endif; ?>
    <?php if ($yatoon_bats_enabled && 'halloween' === $yatoon_booking_template) : ?>
    <div class="yatoon-bat-layer" aria-hidden="true">
        <span class="yatoon-bat"></span><span class="yatoon-bat"></span><span class="yatoon-bat"></span><span class="yatoon-bat"></span><span class="yatoon-bat"></span>
    </div>
    <?php endif; ?>
    <?php if ($yatoon_pumpkins_enabled && 'halloween' === $yatoon_booking_template) : ?>
    <div class="yatoon-pumpkin-layer" aria-hidden="true">
        <span class="yatoon-pumpkin-emoji">🎃</span><span class="yatoon-pumpkin-emoji">🎃</span><span class="yatoon-pumpkin-emoji">🎃</span><span class="yatoon-pumpkin-emoji">🎃</span>
    </div>
    <?php endif; ?>
    <?php if ($yatoon_emerald_effect_enabled && 'emerald' === $yatoon_booking_template) : ?>
    <div class="yatoon-sparkle-layer" aria-hidden="true">
        <span class="yatoon-sparkle">✦</span><span class="yatoon-sparkle">·</span><span class="yatoon-sparkle">✦</span><span class="yatoon-sparkle">·</span><span class="yatoon-sparkle">✦</span><span class="yatoon-sparkle">·</span><span class="yatoon-sparkle">✦</span>
    </div>
    <?php endif; ?>
    <?php if ($yatoon_leaves_enabled && 'emerald' === $yatoon_booking_template) : ?>
    <div class="yatoon-leaf-layer" aria-hidden="true">
        <span class="yatoon-leaf">🍂</span><span class="yatoon-leaf">🍁</span><span class="yatoon-leaf">🍂</span><span class="yatoon-leaf">🍁</span><span class="yatoon-leaf">🍂</span><span class="yatoon-leaf">🍁</span><span class="yatoon-leaf">🍂</span>
    </div>
    <?php endif; ?>
    <!-- Services Section - managed by WordPress -->
    <section class="sbs-services-section">
        <h2 class="sbs-section-title"><?php esc_html_e('Services', 'yatoon-booking-system'); ?></h2>

        <?php if (get_option('yatoon_ai_service_helper_enabled', '0') === '1') : ?>
            <?php
            $yatoon_ai_available = class_exists('YATOON_AI') && YATOON_AI::is_text_available();
            $yatoon_ai_status    = class_exists('YATOON_AI') ? YATOON_AI::status_message() : __('AI requires WordPress 7.0 or newer.', 'yatoon-booking-system');
                $yatoon_ai_display_mode = get_option('yatoon_ai_display_mode', 'collapsed');
                $yatoon_ai_frontend_title = trim((string) get_option('yatoon_ai_frontend_title', __('Not sure what to book?', 'yatoon-booking-system')));
                // Exact historical option values; comparison keys are intentionally not translated.
                if (in_array($yatoon_ai_frontend_title, array('AI Style Assistant', 'Need help choosing?', 'Need Help Booking? Let AI Help'), true)) { $yatoon_ai_frontend_title = __('Not sure what to book?', 'yatoon-booking-system'); }
                if ($yatoon_ai_frontend_title === '') { $yatoon_ai_frontend_title = __('Not sure what to book?', 'yatoon-booking-system'); }
                $yatoon_ai_font_size = min(24, max(11, absint(get_option('yatoon_ai_frontend_font_size', 14))));
                $yatoon_ai_text_color = sanitize_hex_color(get_option('yatoon_ai_frontend_text_color', '#111827')) ?: '#111827';
                $yatoon_ai_bg_color = sanitize_hex_color(get_option('yatoon_ai_frontend_bg_color', '#f8fafc')) ?: '#f8fafc';
                $yatoon_ai_privacy_note = trim((string) get_option('yatoon_ai_privacy_note', __('Please do not include medical, payment, or other sensitive information.', 'yatoon-booking-system')));
                if (in_array($yatoon_ai_privacy_note, array('Privacy note: Please avoid sensitive, medical, or payment details.', 'For your privacy, please avoid sharing sensitive or payment information.'), true)) { $yatoon_ai_privacy_note = __('Please do not include medical, payment, or other sensitive information.', 'yatoon-booking-system'); }
                $yatoon_ai_style_attr = sprintf('--yatoon-ai-title-size:%dpx;--yatoon-ai-title-color:%s;--yatoon-ai-toggle-bg:%s;', $yatoon_ai_font_size, $yatoon_ai_text_color, $yatoon_ai_bg_color);
            ?>
            <div class="yatoon-ai-helper yatoon-ai-collapsible <?php echo $yatoon_ai_display_mode === 'collapsed' ? 'is-collapsed' : 'is-expanded'; ?>" id="yatoon-ai-service-helper" style="<?php echo esc_attr($yatoon_ai_style_attr); ?>">
                <div class="yatoon-ai-helper-header">
                    <strong><?php echo esc_html($yatoon_ai_frontend_title); ?></strong>
                        <button type="button" class="yatoon-ai-collapse" aria-label="<?php esc_attr_e('Collapse AI Assistant', 'yatoon-booking-system'); ?>"><?php esc_html_e( '&times;', 'yatoon-booking-system' ); ?></button>
                    <span><?php esc_html_e('Describe the look you want, your occasion, length, budget, or concerns. We will match you with services from this menu.', 'yatoon-booking-system'); ?></span>
                </div>
                    <?php if ($yatoon_ai_display_mode === 'collapsed') : ?>
                    <button type="button" class="yatoon-ai-toggle" aria-expanded="false"><?php echo esc_html($yatoon_ai_frontend_title); ?></button>
                    <?php endif; ?>
                    <div class="yatoon-ai-helper-body">
                <?php if (!$yatoon_ai_available) : ?>
                    <p class="yatoon-ai-notice"><?php echo esc_html($yatoon_ai_status); ?></p>
                <?php endif; ?>
                <textarea id="yatoon-ai-service-need" rows="2" placeholder="<?php esc_attr_e('Example: soft pink almond nails for a wedding, medium length, with simple nail art', 'yatoon-booking-system'); ?>" <?php disabled(!$yatoon_ai_available); ?>></textarea>
                    <?php if ($yatoon_ai_privacy_note !== '') : ?>
                        <p class="yatoon-ai-privacy-note"><?php echo esc_html($yatoon_ai_privacy_note); ?></p>
                    <?php endif; ?>
                    <p class="yatoon-ai-provider-consent"><label><input type="checkbox" id="yatoon-ai-provider-consent" value="1"> <?php esc_html_e('I agree that this request may be sent to the AI provider configured by this site. I have not included medical, payment, or account details.', 'yatoon-booking-system'); ?></label></p>
                <div class="yatoon-ai-helper-actions">
                    <button type="button" class="sbs-btn" id="yatoon-ai-service-submit" <?php disabled(!$yatoon_ai_available); ?>><?php esc_html_e('Find My Best Match', 'yatoon-booking-system'); ?></button>
                    <span id="yatoon-ai-service-status" aria-live="polite"></span>
                </div>
                <div class="yatoon-ai-result" id="yatoon-ai-service-result" style="display:none;"></div>
                                </div>
                </div>
        <?php endif; ?>
        
        <?php
        // Get all unique categories
        $categories = array('Featured');
        $service_categories = array();
        foreach ($services as $service) {
            if ($service->category && !in_array($service->category, $service_categories, true)) {
                $service_categories[] = $service->category;
            }
        }
        if ( class_exists( 'YATOON_Service_Categories' ) ) {
            $service_categories = YATOON_Service_Categories::ordered( $service_categories );
        }
        $categories = array_merge( $categories, $service_categories );
        ?>
        
        <div class="sbs-category-tabs">
            <?php foreach ($categories as $index => $category) : ?>
                <button type="button" 
                        class="sbs-category-tab <?php echo $index === 0 ? 'active' : ''; ?>" 
                        data-category="<?php echo esc_attr($category); ?>">
                    <?php echo esc_html( class_exists( 'YATOON_Service_Categories' ) ? YATOON_Service_Categories::label( $category ) : $category ); ?>
                </button>
            <?php endforeach; ?>
        </div>
        
        <div class="sbs-services-list">
            <?php if (!empty($services)) : ?>
                <?php foreach ($services as $service) :
                    $category = $service->category ?: 'Featured';
                ?>
                    <div class="sbs-service-item"
                         data-category="<?php echo esc_attr($category); ?>"
                         data-service-id="<?php echo esc_attr($service->id); ?>"
                         data-square-id="<?php echo esc_attr($service->square_id); ?>">
                        <div class="sbs-service-content">
                            <div class="sbs-service-info">
                                <h3 class="sbs-service-name"><?php echo esc_html($service->name); ?></h3>
                                <div class="sbs-service-meta">
                                    <span class="sbs-duration"><?php echo esc_html($service->duration_minutes); ?> min</span>
                                </div>
                                <div class="sbs-service-price">
                                    <?php echo esc_html( YATOON_Service_Pricing::summary( $service )['price_label'] ); ?>
                                </div>
                            </div>
                            <button type="button" class="sbs-book-btn" data-square-id="<?php echo esc_attr($service->square_id); ?>">
                                <?php esc_html_e('Book', 'yatoon-booking-system'); ?>
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else : ?>
                <p class="sbs-no-services"><?php esc_html_e('No services available.', 'yatoon-booking-system'); ?></p>
            <?php endif; ?>
        </div>
    </section>

    <!-- Square Native Booking Widget -->
    <div id="sbs-square-widget-container" style="display: none;">
        <button type="button" class="sbs-back-to-services">← <?php esc_html_e('Back to Services', 'yatoon-booking-system'); ?></button>
        <div id="square-appointments-widget"></div>
    </div>
</div>

<style>
/* Fresha-style Services List */
.sbs-hybrid-mode {
    max-width: 1200px;
    margin: 0 auto;
    padding: 20px;
}

.sbs-section-title {
    font-size: 28px;
    font-weight: 700;
    margin-bottom: 20px;
    color: #000;
}

.sbs-category-tabs {
    display: flex;
    gap: 10px;
    margin-bottom: 30px;
    padding-bottom: 15px;
    border-bottom: 1px solid #e5e7eb;
    overflow-x: auto;
    -webkit-overflow-scrolling: touch;
}

.sbs-category-tab {
    padding: 8px 20px;
    background: #fff;
    border: 1px solid #d1d5db;
    border-radius: 20px;
    font-size: 14px;
    font-weight: 500;
    color: #374151;
    cursor: pointer;
    transition: all 0.2s;
    white-space: nowrap;
    flex-shrink: 0;
}

.sbs-category-tab:hover {
    background: #f3f4f6;
}

.sbs-category-tab.active {
    background: #000;
    border-color: #000;
    color: #fff;
}

.sbs-services-list {
    display: flex;
    flex-direction: column;
}

.sbs-service-item {
    border-bottom: 1px solid #e5e7eb;
    padding: 20px 0;
    transition: background 0.2s;
}

.sbs-service-item:first-child {
    border-top: 1px solid #e5e7eb;
}

.sbs-service-item:hover {
    background: #f9fafb;
}

.sbs-service-content {
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.sbs-service-info {
    flex: 1;
}

.sbs-service-name {
    font-size: 16px;
    font-weight: 600;
    color: #000;
    margin: 0 0 8px 0;
}

.sbs-service-meta {
    font-size: 14px;
    color: #6b7280;
    margin-bottom: 4px;
}

.sbs-service-price {
    font-size: 14px;
    color: #6b7280;
}

.sbs-book-btn {
    padding: 8px 24px;
    background: #fff;
    border: 1px solid #d1d5db;
    border-radius: 20px;
    font-size: 14px;
    font-weight: 500;
    color: #000;
    cursor: pointer;
    transition: all 0.2s;
}

.sbs-book-btn:hover {
    background: #FF69B4;
    border-color: #FF69B4;
    color: #fff;
}

.sbs-back-to-services {
    margin-bottom: 20px;
    padding: 10px;
    background: none;
    border: none;
    font-size: 16px;
    color: #6b7280;
    cursor: pointer;
}

.sbs-back-to-services:hover {
    color: #000;
}

/* Square Widget Container */
#square-appointments-widget {
    min-height: 600px;
}

@media (max-width: 768px) {
    .sbs-service-content {
        flex-direction: column;
        align-items: flex-start;
        gap: 15px;
    }

    .sbs-book-btn {
        width: 100%;
    }
}
</style>

<script>
jQuery(document).ready(function($) {
    // Category filtering
    $('.sbs-category-tab').on('click', function() {
        $('.sbs-category-tab').removeClass('active');
        $(this).addClass('active');
        
        const category = $(this).data('category');
        
        $('.sbs-service-item').each(function() {
            if (category === 'Featured' || $(this).data('category') === category) {
                $(this).show();
            } else {
                $(this).hide();
            }
        });
    });
    
    // Book button - Open Square widget
    $('.sbs-book-btn').on('click', function() {
        const serviceSquareId = $(this).data('square-id');
        
        // Hide services list
        $('.sbs-services-section').hide();
        
        // Show Square widget
        $('#sbs-square-widget-container').show();
        
        // Initialize Square widget with pre-selected service
        // Note: Square widget URL format
        const widgetUrl = 'https://square.site/book/<?php echo esc_js(get_option('yatoon_square_booking_widget_id', 's5gplmudidnxck')); ?>/<?php echo esc_js(get_option('yatoon_square_location_id')); ?>';
        
        // Load Square widget iframe
        $('#square-appointments-widget').html(
            '<iframe src="' + widgetUrl + '" style="width: 100%; height: 800px; border: none;"></iframe>'
        );
    });
    
    // Back to services
    $('.sbs-back-to-services').on('click', function() {
        $('#sbs-square-widget-container').hide();
        $('.sbs-services-section').show();
    });
});
</script>
