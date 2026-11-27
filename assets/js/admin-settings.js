/*!
 * Yatoon admin — Settings screen.
 *
 * 4.6.1 V2: extracted from admin/views/settings.php. It ran as 341 lines of
 * inline <script>, which meant it could not be linted, minified or cached, and
 * it was invisible to any tool that only looks at .js files.
 *
 * PHP-interpolated values now arrive through wp_localize_script as `yatoonSettingsData`.
 */
jQuery(function($) {
    const nonce = yatoonSettingsData.adminNonce;
    const ajaxUrl = yatoonSettingsData.ajaxUrl;

    // Saved Custom themes are represented by a temporary selector value so a
    // merchant can see their name. WordPress still stores the canonical
    // `custom` template after the named snapshot is applied.
    function normalizedTheme(value) {
        return String(value || 'beauty').indexOf('custom-theme-') === 0 ? 'custom' : (value || 'beauty');
    }

    function selectedCustomThemeId($select) {
        return String($select.find('option:selected').data('yatoon-custom-theme-id') || '');
    }

    function setInlineStatus($target, message, color, strong) {
        const $span = $('<span>').css('color', color || '').text(message == null ? '' : String(message));
        if (strong) $span.css('font-weight', '600');
        $target.empty().append($span);
    }

    function showSettingsStatus(message, type, clearAfter) {
        const $status = $('[data-yatoon-settings-save-status]');
        if (!$status.length) return;
        $status.removeClass('is-saving is-success is-error').addClass('is-' + type).text(String(message || ''));
        window.clearTimeout($status.data('yatoon-clear-timer'));
        if (clearAfter) {
            $status.data('yatoon-clear-timer', window.setTimeout(function() {
                $status.removeClass('is-' + type).text('');
            }, clearAfter));
        }
    }

    // Color picker hex input sync
    $('input[type="color"]').on('input', function() {
        $(this).siblings('.color-hex-input, .code').val($(this).val());
        updatePreview();
    });
    $(document).on('input', '.color-hex-input', function() {
        const hex = $(this).val();
        if (/^#[0-9a-fA-F]{6}$/.test(hex)) {
            $('input[type="color"]#' + $(this).data('target')).val(hex);
            updatePreview();
        }
    });

    function updatePreview() {
        const primary = $('#yatoon_primary_color').val() || '#ec4899';
        const secondary = $('#yatoon_secondary_color').val() || '#f9a8d4';
        const text = $('#yatoon_text_color').val() || '#1a1a1a';
        const radius = $('#sbs_button_radius').val() || 8;
        $('#preview-btn-primary').css({background: primary, 'border-radius': radius + 'px', 'border': 'none'});
        $('#preview-btn-outline').css({'border': '2px solid ' + primary, color: primary, 'border-radius': radius + 'px'});
        $('#preview-tag').css({background: secondary, color: primary});
        $('#preview-text').css('color', text);
        if ($('#yatoon-preview-theme').val() === 'custom') {
            syncThemePreview();
        }
    }
    updatePreview();

    // The preview is deliberately unsaved state. Keep it synchronized with
    // the Front-end style field so Save Theme always persists the theme the
    // merchant is actually looking at, without submitting the long form.
    function syncThemeEffectControls() {
        const previewTheme = normalizedTheme($('#yatoon-preview-theme').val());
        const selectedTheme = normalizedTheme($('#yatoon_booking_template').val());
        const previewSnowfallAvailable = previewTheme === 'festive-red';
        const previewBatsAvailable = previewTheme === 'halloween';
        const previewPumpkinsAvailable = previewTheme === 'halloween';
        const previewSparkleAvailable = previewTheme === 'emerald';

        $('[data-yatoon-preview-effect="snowfall"]').prop('hidden', !previewSnowfallAvailable);
        $('[data-yatoon-preview-effect="bats"]').prop('hidden', !previewBatsAvailable);
        $('[data-yatoon-preview-effect="pumpkins"]').prop('hidden', !previewPumpkinsAvailable);
        $('[data-yatoon-preview-effect="sparkle"]').prop('hidden', !previewSparkleAvailable);
        $('[data-yatoon-theme-effect-row="snowfall"]').prop('hidden', selectedTheme !== 'festive-red');
        $('[data-yatoon-theme-effect-row="bats"]').prop('hidden', selectedTheme !== 'halloween');
        $('[data-yatoon-theme-effect-row="pumpkins"]').prop('hidden', selectedTheme !== 'halloween');
        $('[data-yatoon-theme-effect-row="sparkle"]').prop('hidden', selectedTheme !== 'emerald');

        // Preview-only toggles must never suggest that an effect can run on a
        // mismatched theme. Saved settings for the other seasonal theme stay
        // untouched until that theme is explicitly saved again.
        if (!previewSnowfallAvailable) $('#yatoon-preview-snowfall').prop('checked', false);
        if (!previewBatsAvailable) $('#yatoon-preview-bats').prop('checked', false);
        if (!previewPumpkinsAvailable) $('#yatoon-preview-pumpkins').prop('checked', false);
        if (!previewSparkleAvailable) $('#yatoon-preview-sparkle').prop('checked', false);
    }

    function syncThemePreview() {
        const $preview = $('#yatoon-theme-preview');
        if (!$preview.length) return;
        const theme = normalizedTheme($('#yatoon-preview-theme').val());
        const mode = $('#yatoon-preview-mode').val() === 'dark' ? 'dark' : 'light';
        const snowfall = $('#yatoon-preview-snowfall').prop('checked') ? '1' : '0';
        const bats = $('#yatoon-preview-bats').prop('checked') ? '1' : '0';
        const pumpkins = $('#yatoon-preview-pumpkins').prop('checked') ? '1' : '0';
        const sparkle = $('#yatoon-preview-sparkle').prop('checked') ? '1' : '0';
        $preview.attr('data-yatoon-preview-theme', theme).attr('data-yatoon-preview-mode', mode).attr('data-yatoon-preview-snowfall', snowfall).attr('data-yatoon-preview-bats', bats).attr('data-yatoon-preview-pumpkins', pumpkins).attr('data-yatoon-preview-sparkle', sparkle);
        // Custom is a real storefront choice, not an implicit override of a
        // named theme. Its preview uses the saved Color Palette controls.
        const customTheme = theme === 'custom';
        const primary = $('#yatoon_primary_color').val() || '#ec4899';
        const secondary = $('#yatoon_secondary_color').val() || '#f9a8d4';
        const text = $('#yatoon_text_color').val() || '#1a1a1a';
        $preview.css({
            '--preview-accent': customTheme ? primary : '',
            '--preview-accent-hover': customTheme ? secondary : '',
            '--preview-accent-soft': customTheme ? 'color-mix(in srgb, ' + primary + ' 12%, var(--preview-surface))' : '',
            '--preview-text': customTheme && mode !== 'dark' ? text : '',
            '--preview-radius': customTheme ? (($('#sbs_card_radius').val() || 12) + 'px') : ''
        });
    }
    $('#yatoon-preview-theme').on('change', function() {
        $('#yatoon_booking_template').val($(this).val() || 'beauty');
        syncThemeEffectControls();
        syncThemePreview();
    });
    $('#yatoon-preview-mode, #yatoon-preview-snowfall, #yatoon-preview-bats, #yatoon-preview-pumpkins, #yatoon-preview-sparkle').on('change', syncThemePreview);
    $('#yatoon_booking_template').on('change', function() {
        $('#yatoon-preview-theme').val($(this).val() || 'beauty');
        syncThemeEffectControls();
        syncThemePreview();
    });
    $('#yatoon-preview-use-theme').on('click', function() {
        const theme = $('#yatoon-preview-theme').val() || 'beauty';
        $('#yatoon_booking_template').val(theme).trigger('change');
        $('#yatoon-theme-preview-note').text('Preview only. The theme field is updated but not saved until you click Save Theme.');
    });
    if ($('#yatoon-theme-preview').length) {
        $('#yatoon-preview-theme').val($('#yatoon_booking_template').val() || $('#yatoon-theme-preview').attr('data-yatoon-preview-theme') || 'beauty');
        $('#yatoon-preview-mode').val($('#yatoon-theme-preview').attr('data-yatoon-preview-mode') || 'light');
        $('#yatoon-preview-snowfall').prop('checked', $('#yatoon-theme-preview').attr('data-yatoon-preview-snowfall') === '1');
        $('#yatoon-preview-bats').prop('checked', $('#yatoon-theme-preview').attr('data-yatoon-preview-bats') === '1');
        $('#yatoon-preview-pumpkins').prop('checked', $('#yatoon-theme-preview').attr('data-yatoon-preview-pumpkins') === '1');
        $('#yatoon-preview-sparkle').prop('checked', $('#yatoon-theme-preview').attr('data-yatoon-preview-sparkle') === '1');
        syncThemeEffectControls();
        syncThemePreview();
    }

    // Save the selected booking theme and the previewed seasonal effects. This
    // deliberately sends a partial payload through the existing,
    // nonce-protected general-settings handler so unrelated unsaved fields in
    // the long settings form are not persisted. Preview mode remains local.
    $('#sbs-save-theme-btn').on('click', function() {
        const $button = $(this);
        const $status = $('#sbs-theme-save-status');
        const $previewTheme = $('#yatoon-preview-theme');
        const selectedCustomId = selectedCustomThemeId($previewTheme);
        const theme = normalizedTheme($previewTheme.val() || $('#yatoon_booking_template').val());
        const previewTheme = theme;
        $('#yatoon_booking_template').val(theme);
        if (selectedCustomId) {
            $button.prop('disabled', true).text('Applying...');
            setInlineStatus($status, 'Applying saved custom theme...', '#6b7280');
            $.post(ajaxUrl, { action: 'yatoon_apply_custom_theme', nonce: nonce, theme_id: selectedCustomId }).done(function(response) {
                if (response && response.success) {
                    setInlineStatus($status, 'Saved custom theme applied.', '#15803d', true);
                    $('#yatoon-theme-preview-note').text('Saved custom theme applied. Its complete palette and button styling are now active.');
                } else {
                    setInlineStatus($status, response && response.data && response.data.message ? response.data.message : 'Could not apply the saved custom theme.', '#b91c1c');
                }
            }).fail(function() {
                setInlineStatus($status, 'Network error. The saved custom theme was not applied.', '#b91c1c');
            }).always(function() {
                $button.prop('disabled', false).text('Save Theme');
            });
            return;
        }
        const request = {
            action: 'yatoon_save_general_settings',
            nonce: nonce,
            yatoon_booking_template: theme
        };
        if (theme === previewTheme && theme === 'festive-red') {
            request.yatoon_booking_snowfall_enabled = $('#yatoon-preview-snowfall').prop('checked') ? '1' : '';
        }
        if (theme === previewTheme && theme === 'halloween') {
            request.yatoon_booking_bats_enabled = $('#yatoon-preview-bats').prop('checked') ? '1' : '';
            request.yatoon_booking_pumpkins_enabled = $('#yatoon-preview-pumpkins').prop('checked') ? '1' : '';
        }
        if (theme === previewTheme && theme === 'emerald') {
            request.yatoon_booking_emerald_effect_enabled = $('#yatoon-preview-sparkle').prop('checked') ? '1' : '';
        }
        $button.prop('disabled', true).text('Saving...');
        setInlineStatus($status, 'Saving theme and effects...', '#6b7280');

        $.post(ajaxUrl, request).done(function(response) {
            if (response && response.success) {
                if (theme === previewTheme && theme === 'festive-red') $('#yatoon_booking_snowfall_enabled').prop('checked', $('#yatoon-preview-snowfall').prop('checked'));
                if (theme === previewTheme && theme === 'halloween') $('#yatoon_booking_bats_enabled').prop('checked', $('#yatoon-preview-bats').prop('checked'));
                if (theme === previewTheme && theme === 'halloween') $('#yatoon_booking_pumpkins_enabled').prop('checked', $('#yatoon-preview-pumpkins').prop('checked'));
                if (theme === previewTheme && theme === 'emerald') $('#yatoon_booking_emerald_effect_enabled').prop('checked', $('#yatoon-preview-sparkle').prop('checked'));
                setInlineStatus($status, 'Theme and effects saved.', '#15803d', true);
                $('#yatoon-theme-preview-note').text('Theme and seasonal effects saved. Preview mode remains local and is not persisted by this button.');
                setTimeout(function() { $status.empty(); }, 3500);
            } else {
                setInlineStatus($status, response && response.data && response.data.message ? response.data.message : 'Save failed.', '#b91c1c');
            }
        }).fail(function() {
            setInlineStatus($status, 'Network error. Theme and effects were not saved.', '#b91c1c');
        }).always(function() {
            $button.prop('disabled', false).text('Save Theme');
        });
    });

    function customThemeStatus(message, isError) {
        setInlineStatus($('#yatoon-custom-theme-status'), message, isError ? '#b91c1c' : '#15803d', !isError);
    }

    function returnToCustomThemeLibrary(hash) {
        const url = window.location.href.split('#')[0];
        window.location.assign(url + (hash || ''));
    }

    function saveCustomThemeRequest(action, payload, $button, returnHash) {
        $button.prop('disabled', true);
        return $.post(ajaxUrl, $.extend({action: action, nonce: nonce}, payload)).done(function(response) {
            if (response && response.success) {
                customThemeStatus(response.data && response.data.message ? response.data.message : 'Saved.');
                window.setTimeout(function() { returnToCustomThemeLibrary(returnHash); }, 450);
            } else {
                customThemeStatus(response && response.data && response.data.message ? response.data.message : 'Could not save the custom theme.', true);
                $button.prop('disabled', false);
            }
        }).fail(function() {
            customThemeStatus('Network error. The custom theme was not changed.', true);
            $button.prop('disabled', false);
        });
    }

    function syncCustomThemeLibraryControls() {
        const $target = $('#yatoon-custom-theme-target');
        const $name = $('#yatoon-custom-theme-name');
        const $button = $('#yatoon-save-custom-theme');
        if (!$target.length || !$button.length) return;
        const updating = String($target.val() || '') !== '';
        const selectedName = String($target.find('option:selected').text() || '').replace(/^Update saved:\s*/, '');
        $button.text(updating ? 'Update selected theme' : 'Save new custom theme');
        $name.attr('placeholder', updating ? 'Optional new name' : 'Name this custom theme');
        if (updating) $name.val(selectedName);
        else $name.val('');
    }

    // Keep the library in sight. It is rendered after the color controls so
    // it remains within their form, then moved immediately below Business
    // Identity where it is discoverable before a merchant starts editing.
    const $customThemeLibrary = $('#yatoon-custom-theme-library');
    const $brandIdentity = $('#yatoon-brand-identity');
    if ($customThemeLibrary.length && $brandIdentity.length) {
        $customThemeLibrary.insertAfter($brandIdentity);
        syncCustomThemeLibraryControls();
    }

    $('#yatoon-custom-theme-target').on('change', syncCustomThemeLibraryControls);
    $('#yatoon-brand-settings-form').on('input change', '#yatoon-color-palette :input, #yatoon-shape-typography :input', function() {
        $('#yatoon-custom-theme-draft').prop('hidden', false);
    });

    $('#yatoon-save-custom-theme').on('click', function() {
        const $button = $(this);
        const $target = $('#yatoon-custom-theme-target');
        const themeId = String($target.val() || '');
        let name = $.trim($('#yatoon-custom-theme-name').val() || '');
        if (!name && themeId) {
            name = $.trim($target.find('option:selected').text().replace(/^Update saved:\s*/, ''));
        }
        if (!name) {
            customThemeStatus('Enter a name for the new custom theme.', true);
            $('#yatoon-custom-theme-name').trigger('focus');
            return;
        }
        customThemeStatus('Saving custom theme...');
        saveCustomThemeRequest('yatoon_save_custom_theme', {theme_id: themeId, name: name}, $button);
    });

    $(document).on('click', '.yatoon-apply-custom-theme', function() {
        const $button = $(this);
        const $row = $button.closest('[data-yatoon-custom-theme-id]');
        customThemeStatus('Applying custom theme...');
        saveCustomThemeRequest('yatoon_apply_custom_theme', {theme_id: $row.data('yatoon-custom-theme-id')}, $button);
    });

    $(document).on('click', '.yatoon-edit-custom-theme', function() {
        const $button = $(this);
        const $row = $button.closest('[data-yatoon-custom-theme-id]');
        customThemeStatus('Opening this theme for editing...');
        saveCustomThemeRequest('yatoon_apply_custom_theme', {theme_id: $row.data('yatoon-custom-theme-id')}, $button, '#yatoon-color-palette');
    });

    $(document).on('click', '.yatoon-rename-custom-theme', function() {
        const $button = $(this);
        const $row = $button.closest('[data-yatoon-custom-theme-id]');
        const name = window.prompt('Custom theme name', $row.data('yatoon-custom-theme-name') || '');
        if (name === null) return;
        if (!$.trim(name)) {
            customThemeStatus('Enter a theme name.', true);
            return;
        }
        customThemeStatus('Renaming custom theme...');
        saveCustomThemeRequest('yatoon_rename_custom_theme', {theme_id: $row.data('yatoon-custom-theme-id'), name: $.trim(name)}, $button);
    });

    $(document).on('click', '.yatoon-delete-custom-theme', function() {
        const $button = $(this);
        const $row = $button.closest('[data-yatoon-custom-theme-id]');
        const name = $row.data('yatoon-custom-theme-name') || 'this custom theme';
        if (!window.confirm('Delete ' + name + '? This cannot be undone.')) return;
        customThemeStatus('Deleting custom theme...');
        saveCustomThemeRequest('yatoon_delete_custom_theme', {theme_id: $row.data('yatoon-custom-theme-id')}, $button);
    });

    $(document).on('click', '.yatoon-webhook-test', function() {
        const $button = $(this);
        const $status = $button.siblings('.yatoon-webhook-test-status');
        const endpointId = parseInt($button.data('endpoint-id'), 10) || 0;
        $button.prop('disabled', true).text('Sending...');
        $status.css('color', '#64748b').text('Validating and delivering...');
        $.post(ajaxUrl, { action: 'yatoon_webhook_test', nonce: nonce, endpoint_id: endpointId })
            .done(function(response) {
                const message = response && response.data && response.data.message ? response.data.message : (response.success ? 'Test webhook accepted.' : 'Test webhook failed.');
                $status.css('color', response.success ? '#15803d' : '#b91c1c').text(message);
            })
            .fail(function(xhr) {
                const response = xhr.responseJSON;
                const message = response && response.data && response.data.message ? response.data.message : 'Test request failed.';
                $status.css('color', '#b91c1c').text(message);
            })
            .always(function() {
                $button.prop('disabled', false).text('Send test webhook');
            });
    });

    $('#yatoon-add-webhook-endpoint').on('click', function() {
        const $container = $('#yatoon-webhook-endpoints');
        const $source = $container.find('.yatoon-webhook-endpoint').last();
        if (!$source.length) return;
        const index = $container.find('.yatoon-webhook-endpoint').length;
        const $row = $source.clone(false, false);
        $row.find('[name]').each(function() {
            const $field = $(this);
            $field.attr('name', String($field.attr('name')).replace(/yatoon_webhook_endpoints\[\d+\]/, 'yatoon_webhook_endpoints[' + index + ']'));
        });
        $row.find('input[type="hidden"]').val('0');
        $row.find('input[type="text"], input[type="url"], input[type="password"]').val('');
        $row.find('input[type="checkbox"]').prop('checked', false);
        $row.find('input[name$="[is_active]"]').prop('checked', true);
        $row.find('input[value="booking.created"]').prop('checked', true);
        $row.find('label').filter(function() { return $(this).text().trim() === 'Delete'; }).remove();
        $row.find('.yatoon-webhook-test').closest('p').remove();
        $container.append($row);
        $row.find('input[type="text"]').first().trigger('focus');
    });

    // Logo uploader
    $('#sbs-upload-logo').on('click', function(e) {
        e.preventDefault();
        if (typeof wp === 'undefined' || !wp.media) return;
        const frame = wp.media({title:'Select Logo', button:{text:'Use this logo'}, multiple:false});
        frame.on('select', function() {
            const att = frame.state().get('selection').first().toJSON();
            $('#sbs_business_logo').val(att.url);
            $('#sbs_business_logo_id').val(att.id);
            const $preview = $('#sbs_business_logo').closest('td').find('img');
            if ($preview.length) {
                $preview.attr('src', att.url);
            } else {
                $('#sbs_business_logo').before('<img src="' + att.url + '" style="max-height:80px;max-width:200px;display:block;margin-bottom:8px;border:1px solid #ddd;border-radius:4px;">');
            }
            $('#sbs-upload-logo').text('Change Logo');
            if ($('#sbs-remove-logo').length === 0) {
                $('#sbs-upload-logo').after(' <button type="button" id="sbs-remove-logo" class="button" style="margin-left:6px;color:#dc2626;">Remove</button>');
            }
        });
        frame.open();
    });
    $('#sbs-remove-logo').on('click', function() {
        $('#sbs_business_logo,#sbs_business_logo_id').val('');
        $(this).closest('td').find('img').remove();
        $(this).remove();
    });

    // Test Connection handled by admin.js (with token validation)
    // Twilio test
    $('#sbs-twilio-test-btn').on('click', function() {
        const phone = $('#sbs-twilio-test-phone').val().trim();
        if (!phone) { alert('Enter a phone number.'); return; }
        const $btn = $(this).prop('disabled', true).text('Sending...');
        const $res = $('#sbs-twilio-test-result');
        $.post(ajaxUrl, {action: 'yatoon_twilio_test', nonce: nonce, test_phone: phone}, function(resp) {
            $btn.prop('disabled', false).text('Send Test SMS');
            if (resp.success) {
                setInlineStatus($res, resp.data.message, '#10b981', true);
            } else {
                setInlineStatus($res, resp.data && resp.data.message ? resp.data.message : 'Error', '#dc2626');
            }
        }).fail(function() { $btn.prop('disabled', false).text('Send Test SMS'); $res.html('<span style="color:#dc2626;">Network error</span>'); });
    });

    $('#yatoon-whatsapp-test-btn').on('click', function() {
        const phone = $('#yatoon-whatsapp-test-phone').val().trim();
        if (!phone) { alert('Enter a WhatsApp phone number with country code.'); return; }
        const $btn = $(this).prop('disabled', true).text('Sending...');
        const $res = $('#yatoon-whatsapp-test-result');
        $.post(ajaxUrl, {action: 'yatoon_whatsapp_test', nonce: nonce, test_phone: phone}, function(resp) {
            $btn.prop('disabled', false).text('Send Test WhatsApp');
            if (resp.success) {
                $res.html('<span style="color:#10b981;font-weight:600;"></span>').find('span').text(resp.data.message);
            } else {
                $res.html('<span style="color:#dc2626;"></span>').find('span').text(resp.data && resp.data.message ? resp.data.message : 'Error');
            }
        }).fail(function() { $btn.prop('disabled', false).text('Send Test WhatsApp'); $res.html('<span style="color:#dc2626;">Network error</span>'); });
    });

    // Staff CRUD Modal
    function openModal(id, name, email, bio, active, bookable) {
        $('#sbs-staff-id').val(id || 0);
        $('#sbs-staff-name').val(name || '');
        $('#sbs-staff-email').val(email || '');
        $('#sbs-staff-bio').val(bio || '');
        $('#sbs-staff-active').prop('checked', parseInt(active) !== 0);
        $('#sbs-staff-bookable').prop('checked', parseInt(bookable) !== 0);
        $('#sbs-staff-modal-title').text(id ? 'Edit Staff Member' : 'Add Staff Member');
        $('#sbs-staff-save-status').text('');
        $('#sbs-staff-modal').fadeIn(150);
    }

    $('#sbs-add-staff-btn').on('click', function() { openModal(0); });
    $(document).on('click', '.sbs-edit-staff-btn', function() {
        const d = $(this).data();
        openModal(d.id, d.name, d.email, d.bio, d.active, d.bookable);
    });
    $('#sbs-staff-modal-close,#sbs-staff-modal-cancel').on('click', function() { $('#sbs-staff-modal').fadeOut(150); });
    $('#sbs-staff-modal').on('click', function(e) { if (e.target === this) $(this).fadeOut(150); });

    $('#sbs-staff-modal-save').on('click', function() {
        const $btn = $(this).prop('disabled', true).text('Saving...');
        $.post(ajaxUrl, {
            action:      'yatoon_save_staff',
            nonce:       nonce,
            staff_id:    $('#sbs-staff-id').val(),
            name:        $('#sbs-staff-name').val().trim(),
            email:       $('#sbs-staff-email').val().trim(),
            bio:         $('#sbs-staff-bio').val().trim(),
            is_active:   $('#sbs-staff-active').is(':checked') ? 1 : 0,
            is_bookable: $('#sbs-staff-bookable').is(':checked') ? 1 : 0,
        }, function(resp) {
            $btn.prop('disabled', false).text('Save');
            if (resp.success) {
                setInlineStatus($('#sbs-staff-save-status'), 'Staff saved. Reload this page when you are ready to refresh the list.', '#15803d', true);
            } else {
                setInlineStatus($('#sbs-staff-save-status'), resp.data && resp.data.message ? resp.data.message : 'Error', '#dc2626');
            }
        }).fail(function() { $btn.prop('disabled', false).text('Save'); alert('Network error.'); });
    });

    $(document).on('click', '.sbs-delete-staff-btn', function() {
        if (!confirm('Delete this staff member? This cannot be undone.')) return;
        const id = $(this).data('id');
        $.post(ajaxUrl, {action: 'yatoon_delete_staff', nonce: nonce, staff_id: id}, function(resp) {
            if (resp.success) { $('#sbs-staff-row-' + id).fadeOut(200, function() { $(this).remove(); }); }
            else { alert('Delete failed: ' + (resp.data && resp.data.message ? resp.data.message : 'Error')); }
        });
    });

    // Toggle sync interval row based on auto sync checkbox
    function toggleSyncInterval() {
        const enabled = $('input[name="yatoon_auto_sync_enabled"]').is(':checked');
        $('#sbs-sync-interval-row').css({
            'opacity': enabled ? '1' : '0.4',
            'pointer-events': enabled ? '' : 'none'
        });
    }
    $('input[name="yatoon_auto_sync_enabled"]').on('change', toggleSyncInterval);
    toggleSyncInterval();

    function getSettingsForm($el) {
        var $form = $el.closest('form');
        return $form.length ? $form : $('form[action="options.php"]').first();
    }

    function collectSettingsData($form) {
        var data = { action: 'yatoon_save_general_settings', nonce: nonce };
        // Fields named "x[]" (e.g. Square payment methods) carry several
        // values; collect them as an array instead of keeping only the last.
        $.each($form.serializeArray(), function(i, field) {
            if (/\[\]$/.test(field.name)) {
                var listKey = field.name.slice(0, -2);
                if (!$.isArray(data[listKey])) { data[listKey] = []; }
                data[listKey].push(field.value);
            } else {
                data[field.name] = field.value;
            }
        });
        // Preserve an effect belonging to another seasonal theme. Its settings
        // row is intentionally hidden while this theme is active, so a broad
        // General save must not turn it off just because its checkbox was not
        // visible to the merchant.
        $form.find('[data-yatoon-theme-effect-row][hidden] :input[name]').each(function() {
            delete data[this.name];
        });
        $form.find('input[type="checkbox"]').each(function() {
            if ($(this).closest('[data-yatoon-theme-effect-row][hidden]').length) { return; }
            if (/\[\]$/.test(this.name)) {
                // No box in the group ticked: send an empty value so the
                // saved list is cleared instead of left unchanged.
                var listKey = this.name.slice(0, -2);
                if (!$.isArray(data[listKey])) { data[listKey] = ''; }
            } else if (!this.checked) {
                data[this.name] = '';
            }
        });
        return data;
    }

    function submitSettingsFallback($form, $msg, detail) {
        setInlineStatus($msg, detail || 'Saving with WordPress fallback...', '#6b7280');
        if ($form.length && $form[0]) {
            $form[0].submit();
        }
    }

    // AJAX helper 
    function sbsAjaxSave($btn, $msg, extraData, onSuccess) {
        $btn.prop('disabled', true).text('Saving...');
        $msg.html('<span style="color:#6b7280;">Saving...</span>');

        var $form = getSettingsForm($btn);
        var data = collectSettingsData($form);
        $.extend(data, extraData || {});

        $.post(ajaxUrl, data, function(resp) {
            if (resp.success) {
                $msg.html('<span style="color:#10b981;font-weight:600;">Saved!</span>');
                if (onSuccess) onSuccess();
                setTimeout(function() { $msg.html(''); }, 3000);
            } else {
                setInlineStatus($msg, resp.data && resp.data.message ? resp.data.message : 'Save failed', '#ef4444');
            }
        }).fail(function() {
            submitSettingsFallback($form, $msg, 'Network error. Saving with WordPress fallback...');
        }).always(function() {
            $btn.prop('disabled', false);
        });
    }

    // Save Settings (General tab) - AJAX, same handler as Save Square API area button
    function doSaveGeneralSettings() {
        var $btn = $('#sbs-save-settings-btn, #sbs-save-settings-btn-api').prop('disabled', true).text('Saving...');
        showSettingsStatus('Saving settings...', 'saving');

        var $form = $('form[action*="admin-post.php"]').first();
        var submittedFingerprint = generalFormFingerprint();
        var submittedPlatform = $form.find('[name="yatoon_active_platform"]:checked').val();
        var data = { action: 'yatoon_save_general_settings', nonce: nonce };
        // Fields named "x[]" (e.g. Square payment methods) carry several
        // values; collect them as an array instead of keeping only the last.
        $.each($form.serializeArray(), function(i, field) {
            if (/\[\]$/.test(field.name)) {
                var listKey = field.name.slice(0, -2);
                if (!$.isArray(data[listKey])) { data[listKey] = []; }
                data[listKey].push(field.value);
            } else {
                data[field.name] = field.value;
            }
        });
        // Hidden seasonal rows belong to another theme; leave their saved
        // preference intact when the current General form is saved.
        $form.find('[data-yatoon-theme-effect-row][hidden] :input[name]').each(function() {
            delete data[this.name];
        });
        // Unchecked checkboxes are not serialized - send empty string explicitly
        $form.find('input[type="checkbox"]').each(function() {
            if ($(this).closest('[data-yatoon-theme-effect-row][hidden]').length) { return; }
            if (/\[\]$/.test(this.name)) {
                // No box in the group ticked: send an empty value so the
                // saved list is cleared instead of left unchanged.
                var listKey = this.name.slice(0, -2);
                if (!$.isArray(data[listKey])) { data[listKey] = ''; }
            } else if (!this.checked) {
                data[this.name] = '';
            }
        });

        $.post(ajaxUrl, data, function(resp) {
            if (resp.success) {
                savedFingerprint = submittedFingerprint;
                savedPlatform = submittedPlatform;
                updateGeneralSaveState();
                showSettingsStatus(resp.data && resp.data.message ? resp.data.message : 'Settings saved successfully.', 'success', 4500);
            } else {
                showSettingsStatus(resp.data && resp.data.message ? resp.data.message : 'Settings could not be saved.', 'error');
            }
        }).fail(function() {
            showSettingsStatus('Network error. Settings were not saved; please try again.', 'error');
        }).always(function() {
            $btn.prop('disabled', false).each(function() {
                $(this).text($(this).data('yatoon-save-label'));
            });
        });
    }
    $('#sbs-save-settings-btn, #sbs-save-settings-btn-api').each(function() {
        $(this).data('yatoon-save-label', $(this).text());
    }).on('click', doSaveGeneralSettings);

    // Unsaved-change tracking for the partial save actions.
    //
    // "Save Platform" deliberately posts only the platform radio, and the
    // server only writes option keys that are present in the request, so
    // nothing already stored is clobbered. What used to happen instead is
    // quieter and just as damaging: an admin edits three fields, clicks Save
    // Platform, reads "Platform saved!", and navigates away believing the
    // whole page was saved. Those edits were never in the request at all.
    // Compare the form against its last-saved state and make the choice
    // explicit rather than letting the edits disappear.
    var $generalForm = $('form[action*="admin-post.php"]').first();
    function generalFormFingerprint() {
        if (!$generalForm.length) { return ''; }
        // The platform radio is excluded: Save Platform is what persists it.
        return $generalForm.find(':input[name]').not('[name="yatoon_active_platform"]').serialize();
    }
    var savedFingerprint = generalFormFingerprint();
    var savedPlatform = $generalForm.find('[name="yatoon_active_platform"]:checked').val();
    function updateGeneralSaveState() {
        var $indicator = $('#yatoon-settings-dirty');
        if (!$indicator.length) return;
        var dirty = generalFormHasUnsavedChanges() || $generalForm.find('[name="yatoon_active_platform"]:checked').val() !== savedPlatform;
        var label = $indicator.attr(dirty ? 'data-dirty' : 'data-clean');
        $indicator.toggleClass('is-dirty', dirty);
        if ($indicator.text() !== label) $indicator.text(label);
    }
    $generalForm.on('input.yatoonSaveState change.yatoonSaveState', ':input[name]', updateGeneralSaveState);
    updateGeneralSaveState();
    function generalFormHasUnsavedChanges() {
        return !!$generalForm.length && generalFormFingerprint() !== savedFingerprint;
    }

    // Save Platform button (AJAX)
    $('#sbs-save-platform-btn').on('click', function() {
        var platform = $('input[name="yatoon_active_platform"]:checked').val();
        var $btn = $(this);
        var $msg = $('#sbs-platform-save-msg');
        if (!platform) {
            $msg.html('<span style="color:#ef4444;">Please select a platform first.</span>');
            return;
        }
        var hadUnsavedChanges = generalFormHasUnsavedChanges();
        if (hadUnsavedChanges && !window.confirm(
            'Save Platform saves the booking platform only.\n\n' +
            'Your other unsaved changes on this page are not included and stay unsaved. ' +
            'Click Cancel, then Save Settings, to save everything.\n\nSave the platform anyway?'
        )) {
            return;
        }
        $btn.prop('disabled', true).text('Saving...');
        $msg.html('<span style="color:#6b7280;">Saving...</span>');
        $.post(ajaxUrl, {
            action: 'yatoon_save_general_settings',
            nonce: nonce,
            yatoon_active_platform: platform
        }, function(resp) {
            if (resp.success) {
                savedPlatform = platform;
                updateGeneralSaveState();
                // switchPlatform() already updates every platform-dependent
                // section in place. Reloading here discarded unrelated edits.
                $btn.prop('disabled', false).text('Save Platform');
                if (hadUnsavedChanges) {
                    // Persistent on purpose: this one must not fade away.
                    setInlineStatus($msg, 'Platform saved. Your other changes on this page are still unsaved - click Save Settings.', '#b45309', true);
                } else {
                    $msg.html('<span style="color:#10b981;font-weight:600;">Platform saved!</span>');
                    setTimeout(function() { $msg.html(''); }, 3500);
                }
            } else {
                setInlineStatus($msg, resp.data && resp.data.message ? resp.data.message : 'Platform could not be saved.', '#b91c1c', true);
                $btn.prop('disabled', false).text('Save Platform');
            }
        }).fail(function() {
            setInlineStatus($msg, 'Network error. Platform was not saved.', '#b91c1c', true);
            $btn.prop('disabled', false).text('Save Platform');
        });
    });

    // Save Square API settings directly via AJAX (bypass options.php)
    $('#sbs-save-square-api').on('click', function() {
        const $btn = $(this).prop('disabled', true).text('Saving...');
        const token = $('#yatoon_square_access_token').val();
        const locId = $('#yatoon_square_location_id').val();
        const env   = $('select[name="sbs_square_environment"]').val();
        const appId = $('#yatoon_square_application_id').val();
        $.post(ajaxurl, {
            action: 'yatoon_save_square_api_settings',
            nonce:  yatoonSettingsData.squareNonce,
            access_token: token,
            location_id:  locId,
            environment:  env,
            application_id: appId,
        }, function(resp) {
            $btn.prop('disabled', false).text('Save Square API');
            if (resp.success) {
                $('#yatoon_square_access_token').val('');
                $('#yatoon_square_application_id').val('');
                $('#yatoon_square_location_id').attr('data-saved-value', String(locId || ''));
                $('select[name="sbs_square_environment"]').attr('data-saved-value', String(env || ''));
                $('#sbs-connection-status').html('<span class="yatoon-inline-status"><span aria-hidden="true">&#10003;</span> Saved</span>');
                setTimeout(() => $('#sbs-connection-status').html(''), 3000);
            } else {
                setInlineStatus($('#sbs-connection-status'), 'Save failed: ' + (resp.data?.message || 'Unknown error'), '#dc2626');
            }
        }).fail(function() {
            $btn.prop('disabled', false).text('Save Square API');
            $('#sbs-connection-status').html('<span style="color:#dc2626;">Network error</span>');
        });
    });


    // Restore default templates
    $('#sbs-restore-defaults-btn').on('click', function() {
        if (!confirm('This will restore all email/SMS templates to their defaults. Your customizations will be lost. Continue?')) return;
        var $btn = $(this).prop('disabled', true).text('Restoring...');
        $.post(ajaxurl, {
            action: 'yatoon_restore_default_templates',
            nonce: yatoonSettingsData.restoreNonce,
        }, function(resp) {
            $btn.prop('disabled', false).text('\u21BB Restore Default Templates');
            if (resp.success) {
                location.reload();
            }
        });
    });

    // Form submit indicator for hours/email/sms/calendar/colors tabs
    // (general tab Save Settings is handled via AJAX above)
    $('form[action*="admin-post.php"]').on('submit', function() {
        var $btns = $(this).find('[type="submit"]');
        setTimeout(function() {
            $btns.prop('disabled', true).each(function() {
                if ($(this).is('button')) {
                    $(this).text('Saving...');
                } else {
                    $(this).val('Saving...');
                }
            });
        }, 0);
    });

});

/* ------------------------------------------------------------------
 * 4.6.1 V4: the remaining eight inline <script> blocks from
 * admin/views/settings.php. They were conditional fragments printed next to
 * the sections they drive, which is why the first extraction pass left them
 * behind; none of them interpolate PHP, so they move across unchanged.
 * ------------------------------------------------------------------ */

(function() {
    var STORAGE_KEY = 'yatoon_settings_general_subtab';
    var ADVANCED_KEY = 'yatoon_settings_show_advanced';
    var advancedPattern = /webhook|signature key|api secret|client secret|access token|location id|business id|sync interval|debug|oauth|cron|environment/i;
    function markAdvancedSettings() {
        document.querySelectorAll('.yatoon-subtab-panel .form-table tr').forEach(function(row) {
            var heading = row.querySelector('th');
            if (heading && advancedPattern.test(heading.textContent || '')) {
                row.classList.add('yatoon-advanced-setting');
            }
        });
    }
    function setAdvanced(show) {
        document.querySelectorAll('.yatoon-advanced-setting').forEach(function(row) { row.hidden = !show; });
        var toggle = document.getElementById('yatoon-toggle-advanced');
        if (toggle) {
            toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
            toggle.textContent = show ? 'Hide advanced' : 'Show advanced';
        }
        try { localStorage.setItem(ADVANCED_KEY, show ? '1' : '0'); } catch (e) {}
    }
    function activate(slug) {
        document.querySelectorAll('[data-yatoon-subtab-panel]').forEach(function(panel) {
            panel.style.display = (panel.getAttribute('data-yatoon-subtab-panel') === slug) ? '' : 'none';
        });
        document.querySelectorAll('.yatoon-subtab-btn').forEach(function(btn) {
            btn.classList.toggle('is-active', btn.getAttribute('data-yatoon-subtab') === slug);
        });
        try { localStorage.setItem(STORAGE_KEY, slug); } catch (e) {}
    }
    document.querySelectorAll('.yatoon-subtab-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            activate(btn.getAttribute('data-yatoon-subtab'));
            btn.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
        });
    });
    // Restore the last section the user was on (e.g. after clicking Save Settings).
    var requested = null;
    try { requested = new URLSearchParams(window.location.search).get('section'); } catch (e) {}
    var saved = null;
    try { saved = localStorage.getItem(STORAGE_KEY); } catch (e) {}
    if (requested && document.querySelector('[data-yatoon-subtab-panel="' + requested + '"]')) {
        activate(requested);
    } else if (saved && document.querySelector('[data-yatoon-subtab-panel="' + saved + '"]')) {
        activate(saved);
    }
    markAdvancedSettings();
    var showAdvanced = false;
    try { showAdvanced = localStorage.getItem(ADVANCED_KEY) === '1'; } catch (e) {}
    setAdvanced(showAdvanced);
    if (window.location.hash) {
        setTimeout(function() {
            var target = document.getElementById(window.location.hash.slice(1));
            if (target) target.scrollIntoView({ block: 'start' });
        }, 0);
    }
    var advancedToggle = document.getElementById('yatoon-toggle-advanced');
    if (advancedToggle) {
        advancedToggle.addEventListener('click', function() {
            setAdvanced(advancedToggle.getAttribute('aria-pressed') !== 'true');
        });
    }
})();

jQuery(function($){
    $('#yatoon-create-staff-portal-page').on('click', function(){
        const $btn = $(this);
        const $msg = $('#yatoon-create-staff-portal-msg');
        $btn.prop('disabled', true);
        $msg.css('color', '#64748b').text('Creating Staff Portal page...');
        $.post(ajaxurl, {
            action: 'yatoon_create_staff_portal_page',
            nonce: $btn.data('nonce')
        }).done(function(resp){
            if (resp && resp.success && resp.data) {
                const viewUrl = resp.data.view_url || '#';
                const editUrl = resp.data.edit_url || '#';
                const safeUrl = function(raw) {
                    try {
                        const url = new URL(String(raw || ''), window.location.href);
                        return /^(https?:)$/.test(url.protocol) ? url.href : '#';
                    } catch (e) { return '#'; }
                };
                $msg.css('color', '#166534').empty()
                    .append(document.createTextNode(String(resp.data.message || '') + ' '))
                    .append($('<a>').attr({ href: safeUrl(viewUrl), target: '_blank', rel: 'noopener noreferrer' }).text('Open'))
                    .append(document.createTextNode(' · '))
                    .append($('<a>').attr({ href: safeUrl(editUrl), target: '_blank', rel: 'noopener noreferrer' }).text('Edit'));
                $btn.text('Check Staff Portal Page');
            } else {
                $msg.css('color', '#b91c1c').text((resp && resp.data && resp.data.message) ? resp.data.message : 'Could not create Staff Portal page.');
            }
        }).fail(function(){
            $msg.css('color', '#b91c1c').text('Network error while creating Staff Portal page.');
        }).always(function(){
            $btn.prop('disabled', false);
        });
    });
});

jQuery(function($){
    $('#yatoon_phone_mode').on('change',function(){
        $('#yatoon_phone_preset_row').toggle($(this).val()==='intl_preset');
    });
});

jQuery(function($) {
    const platforms = ['square','vagaro','local'];

    function switchPlatform(p) {
        // Update radio
        $('#plat-' + p).prop('checked', true);
        // Update card visuals
        platforms.forEach(function(pl) {
            const active = pl === p;
            $('#plat-card-' + pl).css({
                'border-color': active ? '#ec4899' : '#e5e7eb',
                'background':   active ? '#fff5f9' : '#fafafa'
            });
            // Show/hide active badge
            $('#plat-card-' + pl).find('.plat-active-badge').remove();
            if (active) {
                $('#plat-card-' + pl).append('<div class="plat-active-badge" style="margin-top:8px;background:#d1fae5;color:#059669;border-radius:20px;font-size:11px;font-weight:700;padding:2px 8px;display:inline-block;">ACTIVE</div>');
            }
            // Show/hide config section
            $('#platform-config-' + pl).toggle(active);
        });
    }

    // Card click
    platforms.forEach(function(p) {
        $('#plat-card-' + p).on('click', function() { switchPlatform(p); });
    });

    // On load: ensure correct state
    const current = $('input[name="yatoon_active_platform"]:checked').val() || 'local';
    switchPlatform(current);

    // Vagaro test
    $('#sbs-test-vagaro-connection').on('click', function() {
        const $btn = $(this).prop('disabled', true).text('Testing...');
        const $st  = $('#sbs-vagaro-connection-status').html('<span style="color:#6b7280;">Connecting...</span>');
        $.post(ajaxUrl, {action:'yatoon_test_vagaro_connection', nonce:nonce}, function(r) {
            const success = !!(r && r.success);
            $('<span>')
                .css({ color: success ? '#10b981' : '#ef4444', fontWeight: success ? '600' : '' })
                .text(success ? ((r.data && r.data.message) || 'Connected!') : ((r && r.data && r.data.message) || 'Connection failed'))
                .appendTo($st.empty());
        }).fail(function() {
            $st.html('<span style="color:#ef4444;">Request failed</span>');
        }).always(function() {
            $btn.prop('disabled', false).text('Test Vagaro Connection');
        });
    });
});

(function(){
    var $enable = document.getElementById('yatoon_deposit_enabled');
    var $squareEnable = document.getElementById('yatoon_square_payments_enabled');
    var $ruleRows = document.querySelectorAll('.yatoon-payment-rule-row');
    var $nativeGatewayRows = document.querySelectorAll('.yatoon-native-gateway-row');
    var $stripeRows = document.querySelectorAll('.yatoon-stripe-gateway-row');
    var $paypalRows = document.querySelectorAll('.yatoon-paypal-gateway-row');
    var $squareRows = document.querySelectorAll('.yatoon-square-payment-row');
    var $gateway = document.getElementById('yatoon_deposit_gateway');
    var $nativeModeRows = document.querySelectorAll('.yatoon-native-payment-mode-row');
    var $type   = document.getElementById('yatoon_deposit_type');
    var $unit   = document.getElementById('yatoon-deposit-unit');
    function toggleRows(){
        // $enable only exists on the Settings > General tab (where this
        // whole "Deposit / Prepay Rules" section lives), but this script
        // is loaded on every settings tab and on the locked "-pro" preview
        // pages -- guard every read the same way $squareEnable/$gateway/
        // $type already are, so this doesn't throw everywhere else.
        var enabledOn = !!( $enable && $enable.checked );
        var squareOn = $squareEnable && $squareEnable.checked;
        $ruleRows.forEach(function(r){ r.style.display = (enabledOn || squareOn) ? '' : 'none'; });
        $nativeGatewayRows.forEach(function(r){ r.style.display = !squareOn ? '' : 'none'; });
        var gateway = $gateway ? $gateway.value : 'stripe';
        $nativeModeRows.forEach(function(r){ r.style.display = (enabledOn && !squareOn && (gateway === 'stripe' || gateway === 'paypal')) ? '' : 'none'; });
        $stripeRows.forEach(function(r){ r.style.display = (enabledOn && !squareOn && gateway === 'stripe') ? '' : 'none'; });
        $paypalRows.forEach(function(r){ r.style.display = (enabledOn && !squareOn && gateway === 'paypal') ? '' : 'none'; });
        $squareRows.forEach(function(r){ r.style.display = squareOn ? '' : 'none'; });
    }
    function updateUnit(){
        if ($unit) $unit.textContent = ($type && $type.value === 'percent') ? '%' : '$';
    }
    toggleRows();
    if ($enable) $enable.addEventListener('change', toggleRows);
    if ($squareEnable) $squareEnable.addEventListener('change', toggleRows);
    if ($gateway) $gateway.addEventListener('change', toggleRows);
    if ($type) $type.addEventListener('change', updateUnit);
})();

(function(){
    var cb = document.getElementById('yatoon_multi_appointment_toggle');
    var slider = document.getElementById('sbs-multi-appt-slider');
    var knob = document.getElementById('sbs-multi-appt-knob');
    var label = document.getElementById('sbs-multi-appt-label');
    if (!cb) return;
    cb.addEventListener('change', function(){
        if (cb.checked) {
            slider.style.background = '#16a34a';
            knob.style.left = '25px';
            label.textContent = 'Multiple appointments enabled';
        } else {
            slider.style.background = '#d1d5db';
            knob.style.left = '3px';
            label.textContent = 'Single appointment only';
        }
    });
    slider.addEventListener('click', function(){ cb.click(); });
})();

(function(){
    var cb    = document.getElementById('yatoon_auto_confirm_toggle');
    var track = document.getElementById('yatoon_auto_confirm_track');
    var thumb = document.getElementById('yatoon_auto_confirm_thumb');
    var lbl   = document.getElementById('yatoon_auto_confirm_label');
    if (!cb) return;
    cb.addEventListener('change', function(){
        if (this.checked) {
            track.style.background = '#ec4899';
            thumb.style.left = '23px';
            lbl.textContent = 'Auto-Confirm: ON';
        } else {
            track.style.background = '#d1d5db';
            thumb.style.left = '3px';
            lbl.textContent = 'Auto-Confirm: OFF';
        }
    });
})();

jQuery(function($) {
    // Toggle day open/closed
    $('.sbs-day-toggle').on('change', function() {
        var day    = $(this).data('day');
        var $times = $('.sbs-day-times-' + day);
        if ($(this).is(':checked')) {
            $times.css({ opacity: '', 'pointer-events': '' });
            $(this).closest('.sbs-hours-row').find('.closed-label').remove();
        } else {
            $times.css({ opacity: '.35', 'pointer-events': 'none' });
        }
    });
});

/*
 * Automation API keys (4.7.2).
 *
 * The created key is rendered once and never re-fetched: the server only ever
 * stores its SHA-256 hash, so there is nothing to show on a later page load.
 */
jQuery(function($) {
    const keyNonce = yatoonSettingsData.adminNonce;
    const keyAjaxUrl = yatoonSettingsData.ajaxUrl;

    $('#yatoon-api-key-create').on('click', function() {
        const $button = $(this);
        const $status = $('#yatoon-api-key-status');
        const label = $('#yatoon-api-key-label').val() || '';

        $button.prop('disabled', true);
        $status.css('color', '#64748b').text('Creating...');

        $.post(keyAjaxUrl, {
            action: 'yatoon_api_key_create',
            nonce: keyNonce,
            label: label
        }).done(function(response) {
            if (!response || !response.success || !response.data) {
                const message = response && response.data && response.data.message
                    ? response.data.message
                    : 'The key could not be created.';
                $status.css('color', '#b91c1c').text(message);
                return;
            }
            $('#yatoon-api-key-value').val(response.data.secret);
            $('#yatoon-api-key-created').show();
            $('#yatoon-api-key-rows .yatoon-api-key-empty').remove();

            const $row = $('<tr>').attr('data-key-id', response.data.id);
            $('<td>').text(response.data.label).appendTo($row);
            $('<td>').append($('<code>').text(response.data.prefix + '\u2026')).appendTo($row);
            $('<td>').text('Never').appendTo($row);
            $('<td>').append(
                $('<button type="button" class="button-link yatoon-api-key-revoke">')
                    .css('color', '#b32d2e')
                    .text('Revoke')
            ).appendTo($row);
            $('#yatoon-api-key-rows').append($row);

            $('#yatoon-api-key-label').val('');
            $status.css('color', '#15803d').text('Key created.');
        }).fail(function() {
            $status.css('color', '#b91c1c').text('Network error.');
        }).always(function() {
            $button.prop('disabled', false);
        });
    });

    $(document).on('click', '.yatoon-api-key-revoke', function() {
        if (!window.confirm('Revoke this key? Anything using it stops working immediately.')) {
            return;
        }
        const $row = $(this).closest('tr');
        const $status = $('#yatoon-api-key-status');
        $status.css('color', '#64748b').text('Revoking...');

        $.post(keyAjaxUrl, {
            action: 'yatoon_api_key_revoke',
            nonce: keyNonce,
            key_id: $row.data('key-id')
        }).done(function(response) {
            if (response && response.success) {
                $row.fadeOut(200, function() { $(this).remove(); });
                $status.css('color', '#15803d').text('Key revoked.');
            } else {
                const message = response && response.data && response.data.message
                    ? response.data.message
                    : 'The key could not be revoked.';
                $status.css('color', '#b91c1c').text(message);
            }
        }).fail(function() {
            $status.css('color', '#b91c1c').text('Network error.');
        });
    });
});

/* 4.8.3: the theme preview toggles and the Booking Experience rows control the same options.
   Start the preview toggles from the saved values, then mirror user changes both ways so the
   two copies can never disagree. Programmatic updates (which do not fire change) are left
   alone so another theme's saved choice stays untouched. */
jQuery(function ($) {
    [
        ['#yatoon-preview-snowfall', '#yatoon_booking_snowfall_enabled'],
        ['#yatoon-preview-bats', '#yatoon_booking_bats_enabled'],
        ['#yatoon-preview-pumpkins', '#yatoon_booking_pumpkins_enabled'],
        ['#yatoon-preview-sparkle', '#yatoon_booking_emerald_effect_enabled']
    ].forEach(function (pair) {
        var $preview = $(pair[0]), $row = $(pair[1]), busy = false;
        if (!$preview.length || !$row.length) return;
        if (!$preview.closest('[data-yatoon-preview-effect]').prop('hidden')) {
            $preview.prop('checked', $row.prop('checked'));
        }
        $preview.on('change', function () {
            if (busy) return;
            busy = true; $row.prop('checked', this.checked).trigger('change'); busy = false;
        });
        $row.on('change', function () {
            if (busy) return;
            busy = true; $preview.prop('checked', this.checked).trigger('change'); busy = false;
        });
    });
    $('#yatoon-preview-mode').trigger('change'); // redraw the preview with the starting values
    function syncLeavesRow() {
        var theme = $('#yatoon_booking_template').val() || '';
        $('[data-yatoon-theme-effect-row="leaves"]').prop('hidden', theme !== 'emerald');
    }
    $('#yatoon_booking_template, #yatoon-preview-theme').on('change', syncLeavesRow);
    syncLeavesRow();
});
