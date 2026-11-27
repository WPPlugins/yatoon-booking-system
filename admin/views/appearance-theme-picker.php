<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
                <tr>
                    <th><label for="yatoon_booking_template"><?php esc_html_e( 'Front-end style', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <?php
                        $yatoon_selected_booking_template = sanitize_key( (string) get_option( 'yatoon_booking_template', 'beauty' ) );
                        $yatoon_active_custom_theme_id = sanitize_key( (string) get_option( 'yatoon_active_custom_theme_id', '' ) );
                        $yatoon_saved_custom_themes = get_option( 'yatoon_custom_themes', array() );
                        $yatoon_saved_custom_themes = is_array( $yatoon_saved_custom_themes ) ? $yatoon_saved_custom_themes : array();
                        $yatoon_saved_custom_themes = array_slice( $yatoon_saved_custom_themes, 0, ybs_is_pro() ? 5 : 1 );
                        ?>
                        <select name="yatoon_booking_template" id="yatoon_booking_template" class="regular-text">
                            <optgroup label="<?php esc_attr_e( 'Core Themes', 'yatoon-booking-system' ); ?>">
                                <option value="custom" <?php selected( $yatoon_selected_booking_template, 'custom' ); ?>><?php esc_html_e( 'Custom - use current saved color palette', 'yatoon-booking-system' ); ?></option>
                                <option value="beauty" <?php selected( $yatoon_selected_booking_template, 'beauty' ); ?>><?php esc_html_e( 'Beauty - soft salon polish', 'yatoon-booking-system' ); ?></option>
                                <option value="clean" <?php selected( $yatoon_selected_booking_template, 'clean' ); ?>><?php esc_html_e( 'Clean - minimal and fast', 'yatoon-booking-system' ); ?></option>
                                <option value="luxury" <?php selected( $yatoon_selected_booking_template, 'luxury' ); ?>><?php esc_html_e( 'Luxury - premium spa feel', 'yatoon-booking-system' ); ?></option>
                                <option value="modern" <?php selected( $yatoon_selected_booking_template, 'modern' ); ?>><?php esc_html_e( 'Modern - contemporary salon SaaS', 'yatoon-booking-system' ); ?></option>
                            </optgroup>
                            <?php if ( ! empty( $yatoon_saved_custom_themes ) ) : ?>
                                <optgroup label="<?php esc_attr_e( 'Saved Custom Themes', 'yatoon-booking-system' ); ?>">
                                <?php foreach ( $yatoon_saved_custom_themes as $yatoon_saved_custom_theme ) :
                                    $yatoon_saved_custom_theme_id = isset( $yatoon_saved_custom_theme['id'] ) ? sanitize_key( $yatoon_saved_custom_theme['id'] ) : '';
                                    $yatoon_saved_custom_theme_name = isset( $yatoon_saved_custom_theme['name'] ) ? sanitize_text_field( $yatoon_saved_custom_theme['name'] ) : __( 'Custom theme', 'yatoon-booking-system' );
                                    if ( $yatoon_saved_custom_theme_id === '' ) { continue; }
                                ?>
                                    <option value="custom-theme-<?php echo esc_attr( $yatoon_saved_custom_theme_id ); ?>" data-yatoon-custom-theme-id="<?php echo esc_attr( $yatoon_saved_custom_theme_id ); ?>" <?php selected( $yatoon_selected_booking_template === 'custom' && $yatoon_active_custom_theme_id === $yatoon_saved_custom_theme_id ); ?>><?php echo esc_html( $yatoon_saved_custom_theme_name ); ?></option>
                                <?php endforeach; ?>
                                </optgroup>
                            <?php endif; ?>
                            <optgroup label="<?php esc_attr_e( 'Seasonal Themes', 'yatoon-booking-system' ); ?>">
                                <option value="festive-red" <?php selected( $yatoon_selected_booking_template, 'festive-red' ); ?>><?php esc_html_e( 'Festive Red - warm seasonal polish', 'yatoon-booking-system' ); ?></option>
                                <option value="halloween" <?php selected( $yatoon_selected_booking_template, 'halloween' ); ?>><?php esc_html_e( 'Halloween - polished pumpkin and plum', 'yatoon-booking-system' ); ?></option>
                                <option value="emerald" <?php selected( $yatoon_selected_booking_template, 'emerald' ); ?>><?php esc_html_e( 'Emerald - refined forest green', 'yatoon-booking-system' ); ?></option>
                            </optgroup>
                        </select>
                        <span class="yatoon-settings-theme-save">
                            <button type="button" class="button button-primary" id="sbs-save-theme-btn"><?php esc_html_e( 'Save Theme', 'yatoon-booking-system' ); ?></button>
                            <span id="sbs-theme-save-status" class="yatoon-settings-theme-save-status" role="status" aria-live="polite"></span>
                        </span>
                        <?php
                        $yatoon_preview_theme = $yatoon_selected_booking_template;
                        if ( ! in_array( $yatoon_preview_theme, array( 'custom', 'beauty', 'clean', 'luxury', 'modern', 'festive-red', 'halloween', 'emerald' ), true ) ) {
                            $yatoon_preview_theme = 'beauty';
                        }
                        $yatoon_preview_mode = get_option( 'yatoon_booking_color_scheme', 'follow-system' ) === 'dark' ? 'dark' : 'light';
                        $yatoon_snowfall_enabled = get_option( 'yatoon_booking_snowfall_enabled', '0' ) === '1';
                        $yatoon_bats_enabled = get_option( 'yatoon_booking_bats_enabled', '0' ) === '1';
                        $yatoon_pumpkins_enabled = get_option( 'yatoon_booking_pumpkins_enabled', '0' ) === '1';
                        $yatoon_emerald_effect_enabled = get_option( 'yatoon_booking_emerald_effect_enabled', '0' ) === '1';
                        ?>
                        <div id="yatoon-theme-preview" class="yatoon-theme-preview" data-yatoon-preview-theme="<?php echo esc_attr( $yatoon_preview_theme ); ?>" data-yatoon-preview-mode="<?php echo esc_attr( $yatoon_preview_mode ); ?>" data-yatoon-preview-snowfall="<?php echo $yatoon_snowfall_enabled ? '1' : '0'; ?>" data-yatoon-preview-bats="<?php echo $yatoon_bats_enabled ? '1' : '0'; ?>" data-yatoon-preview-pumpkins="<?php echo $yatoon_pumpkins_enabled ? '1' : '0'; ?>" data-yatoon-preview-sparkle="<?php echo $yatoon_emerald_effect_enabled ? '1' : '0'; ?>">
                            <div class="yatoon-theme-preview-toolbar">
                                <label><?php esc_html_e( 'Preview theme', 'yatoon-booking-system' ); ?>
                                    <select id="yatoon-preview-theme">
                                        <optgroup label="<?php esc_attr_e( 'Core Themes', 'yatoon-booking-system' ); ?>">
                                            <option value="custom"><?php esc_html_e( 'Custom', 'yatoon-booking-system' ); ?></option>
                                            <option value="beauty"><?php esc_html_e( 'Beauty', 'yatoon-booking-system' ); ?></option>
                                            <option value="clean"><?php esc_html_e( 'Clean', 'yatoon-booking-system' ); ?></option>
                                            <option value="luxury"><?php esc_html_e( 'Luxury', 'yatoon-booking-system' ); ?></option>
                                            <option value="modern"><?php esc_html_e( 'Modern', 'yatoon-booking-system' ); ?></option>
                                        </optgroup>
                                        <?php if ( ! empty( $yatoon_saved_custom_themes ) ) : ?>
                                            <optgroup label="<?php esc_attr_e( 'Saved Custom Themes', 'yatoon-booking-system' ); ?>">
                                            <?php foreach ( $yatoon_saved_custom_themes as $yatoon_saved_custom_theme ) :
                                                $yatoon_saved_custom_theme_id = isset( $yatoon_saved_custom_theme['id'] ) ? sanitize_key( $yatoon_saved_custom_theme['id'] ) : '';
                                                $yatoon_saved_custom_theme_name = isset( $yatoon_saved_custom_theme['name'] ) ? sanitize_text_field( $yatoon_saved_custom_theme['name'] ) : __( 'Custom theme', 'yatoon-booking-system' );
                                                if ( $yatoon_saved_custom_theme_id === '' ) { continue; }
                                            ?>
                                                <option value="custom-theme-<?php echo esc_attr( $yatoon_saved_custom_theme_id ); ?>" data-yatoon-custom-theme-id="<?php echo esc_attr( $yatoon_saved_custom_theme_id ); ?>"><?php echo esc_html( $yatoon_saved_custom_theme_name ); ?></option>
                                            <?php endforeach; ?>
                                            </optgroup>
                                        <?php endif; ?>
                                        <optgroup label="<?php esc_attr_e( 'Seasonal Themes', 'yatoon-booking-system' ); ?>">
                                            <option value="festive-red"><?php esc_html_e( 'Festive Red', 'yatoon-booking-system' ); ?></option>
                                            <option value="halloween"><?php esc_html_e( 'Halloween', 'yatoon-booking-system' ); ?></option>
                                            <option value="emerald"><?php esc_html_e( 'Emerald', 'yatoon-booking-system' ); ?></option>
                                        </optgroup>
                                    </select>
                                </label>
                                <label><?php esc_html_e( 'Preview mode', 'yatoon-booking-system' ); ?>
                                    <select id="yatoon-preview-mode">
                                        <option value="light"><?php esc_html_e( 'Light', 'yatoon-booking-system' ); ?></option>
                                        <option value="dark"><?php esc_html_e( 'Dark', 'yatoon-booking-system' ); ?></option>
                                    </select>
                                </label>
                                <label class="yatoon-preview-toggle" data-yatoon-preview-effect="snowfall"><input type="checkbox" id="yatoon-preview-snowfall" aria-label="<?php esc_attr_e( 'Preview Seasonal Snowfall', 'yatoon-booking-system' ); ?>"> <?php esc_html_e( 'Seasonal Snowfall', 'yatoon-booking-system' ); ?></label>
                                <label class="yatoon-preview-toggle" data-yatoon-preview-effect="bats"><input type="checkbox" id="yatoon-preview-bats" aria-label="<?php esc_attr_e( 'Preview Halloween Bats', 'yatoon-booking-system' ); ?>"> <?php esc_html_e( 'Halloween Bats', 'yatoon-booking-system' ); ?></label>
                                <label class="yatoon-preview-toggle" data-yatoon-preview-effect="pumpkins"><input type="checkbox" id="yatoon-preview-pumpkins" aria-label="<?php esc_attr_e( 'Preview Halloween Pumpkins', 'yatoon-booking-system' ); ?>"> <?php esc_html_e( 'Halloween Pumpkins', 'yatoon-booking-system' ); ?></label>
                                <label class="yatoon-preview-toggle" data-yatoon-preview-effect="sparkle"><input type="checkbox" id="yatoon-preview-sparkle" aria-label="<?php esc_attr_e( 'Preview Emerald Sparkle', 'yatoon-booking-system' ); ?>"> <?php esc_html_e( 'Emerald Sparkle', 'yatoon-booking-system' ); ?></label>
                                <button type="button" class="button" id="yatoon-preview-use-theme"><?php esc_html_e( 'Use this theme', 'yatoon-booking-system' ); ?></button>
                            </div>
                            <p class="yatoon-theme-preview-note" id="yatoon-theme-preview-note"><?php esc_html_e( 'Preview only. Snowfall is available with Festive Red, Bats and Pumpkins with Halloween, and Sparkle with Emerald. Choosing a preview updates the unsaved Front-end style; Save Theme saves that selected theme and matching seasonal effects. Preview mode stays local.', 'yatoon-booking-system' ); ?></p>
                            <div class="yatoon-theme-preview-stage" aria-label="<?php esc_attr_e( 'Booking theme preview', 'yatoon-booking-system' ); ?>">
                                <div class="yatoon-preview-snowfall-layer" aria-hidden="true">
                                    <span class="yatoon-preview-snowflake">❄</span><span class="yatoon-preview-snowflake">❅</span><span class="yatoon-preview-snowflake">❄</span><span class="yatoon-preview-snowflake">❆</span><span class="yatoon-preview-snowflake">❅</span><span class="yatoon-preview-snowflake">❄</span><span class="yatoon-preview-snowflake">❆</span>
                                </div>
                                <div class="yatoon-preview-bats-layer" aria-hidden="true">
                                    <span class="yatoon-preview-bat"></span><span class="yatoon-preview-bat"></span><span class="yatoon-preview-bat"></span><span class="yatoon-preview-bat"></span><span class="yatoon-preview-bat"></span>
                                </div>
                                <div class="yatoon-preview-pumpkin-layer" aria-hidden="true">
                                    <span class="yatoon-preview-pumpkin"></span><span class="yatoon-preview-pumpkin"></span><span class="yatoon-preview-pumpkin"></span><span class="yatoon-preview-pumpkin"></span>
                                </div>
                                <div class="yatoon-preview-sparkle-layer" aria-hidden="true">
                                    <span class="yatoon-preview-sparkle">✦</span><span class="yatoon-preview-sparkle">·</span><span class="yatoon-preview-sparkle">✦</span><span class="yatoon-preview-sparkle">·</span><span class="yatoon-preview-sparkle">✦</span><span class="yatoon-preview-sparkle">·</span>
                                </div>
                                <div class="yatoon-preview-flow" aria-hidden="true">
                                    <span class="is-active"><?php esc_html_e( '1 Services', 'yatoon-booking-system' ); ?></span>
                                    <span><?php esc_html_e( '2 Staff', 'yatoon-booking-system' ); ?></span>
                                    <span><?php esc_html_e( '3 Date & time', 'yatoon-booking-system' ); ?></span>
                                    <span><?php esc_html_e( '4 Confirm', 'yatoon-booking-system' ); ?></span>
                                </div>
                                <div class="yatoon-preview-grid">
                                    <section class="yatoon-preview-main">
                                        <p class="yatoon-preview-kicker"><?php esc_html_e( 'Featured services', 'yatoon-booking-system' ); ?></p>
                                        <h3><?php esc_html_e( 'Choose your appointment', 'yatoon-booking-system' ); ?></h3>
                                        <p><?php esc_html_e( 'A compact sample of the selected booking theme.', 'yatoon-booking-system' ); ?></p>
                                        <div class="yatoon-preview-service-list">
                                            <article class="yatoon-preview-service is-selected">
                                                <span class="yatoon-preview-thumb" aria-hidden="true">✦</span>
                                                <span><strong><?php esc_html_e( 'Signature Gel Set', 'yatoon-booking-system' ); ?></strong><small><?php esc_html_e( '60 min · from $58', 'yatoon-booking-system' ); ?></small></span>
                                                <span class="yatoon-preview-chip"><?php esc_html_e( 'Selected', 'yatoon-booking-system' ); ?></span>
                                            </article>
                                            <article class="yatoon-preview-service">
                                                <span class="yatoon-preview-thumb" aria-hidden="true">◌</span>
                                                <span><strong><?php esc_html_e( 'Express Manicure', 'yatoon-booking-system' ); ?></strong><small><?php esc_html_e( '35 min · from $36', 'yatoon-booking-system' ); ?></small></span>
                                                <span class="yatoon-preview-chip"><?php esc_html_e( 'Available', 'yatoon-booking-system' ); ?></span>
                                            </article>
                                        </div>
                                        <div class="yatoon-preview-fields">
                                            <label><?php esc_html_e( 'Professional', 'yatoon-booking-system' ); ?><select aria-label="<?php esc_attr_e( 'Professional', 'yatoon-booking-system' ); ?>"><option><?php esc_html_e( 'Alex Morgan', 'yatoon-booking-system' ); ?></option></select></label>
                                            <label><?php esc_html_e( 'Date', 'yatoon-booking-system' ); ?><input type="text" value="Jun 18, 2026" readonly aria-label="<?php esc_attr_e( 'Date', 'yatoon-booking-system' ); ?>"></label>
                                        </div>
                                        <div class="yatoon-preview-slots" aria-label="<?php esc_attr_e( 'Available times', 'yatoon-booking-system' ); ?>">
                                            <button type="button" class="yatoon-preview-slot">9:30 AM</button>
                                            <button type="button" class="yatoon-preview-slot is-selected">11:00 AM</button>
                                            <button type="button" class="yatoon-preview-slot">2:30 PM</button>
                                            <button type="button" class="yatoon-preview-slot">4:00 PM</button>
                                        </div>
                                        <div class="yatoon-preview-actions">
                                            <button type="button" class="yatoon-preview-button"><?php esc_html_e( 'Continue', 'yatoon-booking-system' ); ?></button>
                                            <button type="button" class="yatoon-preview-button is-secondary"><?php esc_html_e( 'Back', 'yatoon-booking-system' ); ?></button>
                                            <button type="button" class="yatoon-preview-button is-disabled" disabled><?php esc_html_e( 'Unavailable', 'yatoon-booking-system' ); ?></button>
                                        </div>
                                        <div class="yatoon-preview-notice is-success"><?php esc_html_e( 'Great choice — this time is available.', 'yatoon-booking-system' ); ?></div>
                                        <div class="yatoon-preview-notice is-error"><?php esc_html_e( 'Example error: please choose another time.', 'yatoon-booking-system' ); ?></div>
                                    </section>
                                    <aside class="yatoon-preview-summary">
                                        <h4><?php esc_html_e( 'Your summary', 'yatoon-booking-system' ); ?></h4>
                                        <div class="yatoon-preview-summary-row"><span><?php esc_html_e( 'Service', 'yatoon-booking-system' ); ?></span><strong><?php esc_html_e( 'Signature Gel Set', 'yatoon-booking-system' ); ?></strong></div>
                                        <div class="yatoon-preview-summary-row"><span><?php esc_html_e( 'Professional', 'yatoon-booking-system' ); ?></span><strong><?php esc_html_e( 'Alex Morgan', 'yatoon-booking-system' ); ?></strong></div>
                                        <div class="yatoon-preview-summary-row"><span><?php esc_html_e( 'When', 'yatoon-booking-system' ); ?></span><strong><?php esc_html_e( 'Jun 18 · 11:00 AM', 'yatoon-booking-system' ); ?></strong></div>
                                        <div class="yatoon-preview-total"><span><?php esc_html_e( 'Estimated total', 'yatoon-booking-system' ); ?></span><strong>$58</strong></div>
                                    </aside>
                                </div>
                            </div>
                        </div>
                    </td>
                </tr>
