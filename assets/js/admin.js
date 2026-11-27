(function($) {
    'use strict';

    // -- Shared notify-method popup ------------------------------------------
    // Square-style choice, asked fresh each time an admin action might reach the
    // customer through enabled email, SMS and WhatsApp channels.
    // Usage: yatoonPromptNotifyMethod({title, message}, function(method){ ... });
    // `method` is one of the supported channel combinations. The callback is never
    // invoked if the admin dismisses the popup (Cancel / click-away) - callers
    // should treat that as "don't proceed with the action at all".
    window.yatoonPromptNotifyMethod = function(options, callback) {
        options = options || {};
        var title      = options.title || 'Notify the customer?';
        var message    = options.message || '';
        var smsEnabled = !!(window.sbsAdmin && sbsAdmin.sms_enabled);
        var whatsappEnabled = !!(window.sbsAdmin && sbsAdmin.whatsapp_enabled);

        $('#yatoon-notify-method-modal').remove();

        var buttons = '';
        buttons += '<button type="button" class="button yatoon-notify-btn" data-method="none">Don&rsquo;t notify</button>';
        buttons += '<button type="button" class="button button-primary yatoon-notify-btn" data-method="email">Email</button>';
        if (smsEnabled) {
            buttons += '<button type="button" class="button button-primary yatoon-notify-btn" data-method="sms">Text message</button>';
            buttons += '<button type="button" class="button button-primary yatoon-notify-btn" data-method="both">Email &amp; Text</button>';
        }
        if (whatsappEnabled) {
            buttons += '<button type="button" class="button button-primary yatoon-notify-btn" data-method="whatsapp">WhatsApp</button>';
            buttons += '<button type="button" class="button button-primary yatoon-notify-btn" data-method="email_whatsapp">Email &amp; WhatsApp</button>';
        }
        if (smsEnabled && whatsappEnabled) {
            buttons += '<button type="button" class="button button-primary yatoon-notify-btn" data-method="all">Email, Text &amp; WhatsApp</button>';
        }

        var html = '<div id="yatoon-notify-method-modal" style="position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:100000;display:flex;align-items:center;justify-content:center;padding:20px;">' +
            '<div style="background:#fff;border-radius:10px;max-width:360px;width:100%;box-shadow:0 12px 30px rgba(0,0,0,.25);padding:24px;">' +
            '<h3 class="yatoon-notify-title" style="margin:0 0 8px;font-size:17px;"></h3>' +
            (message ? '<p class="yatoon-notify-message" style="margin:0 0 16px;color:#555;font-size:13px;"></p>' : '') +
            '<div style="display:flex;flex-direction:column;gap:8px;margin-top:10px;">' + buttons + '</div>' +
            '<div style="text-align:right;margin-top:16px;">' +
            '<button type="button" class="button" id="yatoon-notify-cancel">Cancel</button>' +
            '</div></div></div>';

        var $modal = $(html);
        $modal.find('.yatoon-notify-title').text(title);
        $modal.find('.yatoon-notify-message').text(message);
        $('body').append($modal);

        $modal.on('click', function(e) { if (e.target === this) { $modal.remove(); } });
        $modal.find('#yatoon-notify-cancel').on('click', function() { $modal.remove(); });
        $modal.find('.yatoon-notify-btn').on('click', function() {
            var method = $(this).data('method');
            $modal.remove();
            callback(method);
        });
    };

    $(document).ready(function() {

        // Some browsers ignore autocomplete="off" on admin search fields and
        // inject the logged-in username (often "admin"). Keep these fields
        // readonly until the user intentionally focuses one.
        $(document).on('focus', '[data-yatoon-search-guard]', function() {
            this.removeAttribute('readonly');
        });
        
        // Test Connection
        $('#sbs-test-connection').on('click', function() {
            const $button = $(this);
            const $status = $('#sbs-connection-status');
            
            // The password field is intentionally blank after saving. The API
            // endpoint tests the saved token; a typed replacement must be saved
            // first so the result cannot silently describe the old token.
            const $token = $('#yatoon_square_access_token');
            const $location = $('#yatoon_square_location_id');
            const $environment = $('select[name="sbs_square_environment"]');
            const hasUnsavedChanges = String($token.val() || '').trim() !== ''
                || String($location.val() || '') !== String($location.attr('data-saved-value') || '')
                || String($environment.val() || '') !== String($environment.attr('data-saved-value') || '');
            if (hasUnsavedChanges) {
                $status.removeClass('loading success').addClass('error')
                    .text('Save Square API settings before testing the saved connection.');
                return;
            }
            
            $button.prop('disabled', true).text('Testing...');
            $status.removeClass('success error').addClass('loading').html('<span class="sbs-spinner"></span> Testing connection...');
            
            $.ajax({
                url: sbsAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'yatoon_test_connection',
                    nonce: sbsAdmin.nonce
                },
                success: function(response) {
                    if (response && response.success && response.data) {
                        const message = response.data.message || '';
                        $status.removeClass('loading error').addClass('success').empty().append(document.createTextNode(message));
                        if (response.data.locations && response.data.locations.length > 0) {
                            const locationText = response.data.locations.map(function(loc) {
                                return String(loc.name || '') + ' (' + String(loc.id || '') + ')';
                            }).join(', ');
                            $status.append('<br>').append($('<small>').text('Locations found: ' + locationText));
                        }
                    } else {
                        const errorMsg = 'No ' + (response && response.data && response.data.message ? response.data.message : 'Connection test failed');
                        $status.removeClass('loading success').addClass('error').empty().append(document.createTextNode(errorMsg));
                        if (response && response.data && response.data.details) {
                            $status.append('<br>').append($('<small>').text('Error code: ' + response.data.details));
                        }
                    }
                },
                error: function(xhr, status, error) {
                    let errorMsg = 'No Connection test failed';
                    if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
                        errorMsg = 'No ' + xhr.responseJSON.data.message;
                    }
                    $status.removeClass('loading success').addClass('error').empty()
                        .append(document.createTextNode(errorMsg))
                        .append('<br>')
                        .append($('<small>').text('Network error: ' + error));
                },
                complete: function() {
                    $button.prop('disabled', false).text('Test manual token');
                }
            });
        });
        
        // Square sync is available from Settings, Services, and Staff. Use a
        // delegated listener so the action survives app-shell view refreshes.
        const squareSyncSelector = '#sbs-sync-now, #sbs-sync-services, #sbs-sync-staff';
        $(document)
            .off('click.yatoonSquareSync', squareSyncSelector)
            .on('click.yatoonSquareSync', squareSyncSelector, function(event) {
                event.preventDefault();

                const $button      = $(this);
                const originalHtml = $button.html();
                const config       = window.sbsAdmin || {};
                const strings      = config.strings || {};
                let $status        = $('#sbs-sync-status');

                // Services does not have the Settings status container. Always
                // add visible feedback there instead of failing silently.
                if (!$status.length) {
                    $status = $('<span class="yatoon-square-sync-status" role="status" aria-live="polite"></span>');
                    $status.css({ display: 'inline-block', marginInlineStart: '10px', verticalAlign: 'middle' });
                    $button.after($status);
                }

                const responseMessage = function(response, fallback) {
                    if (!response || typeof response.data === 'undefined') {
                        return fallback;
                    }
                    if (typeof response.data === 'string') {
                        return response.data || fallback;
                    }
                    return response.data && response.data.message ? response.data.message : fallback;
                };

                if (!config.ajax_url || !config.nonce) {
                    const configError = 'Square sync could not start because the admin security data is missing. Reload this page and try again.';
                    $status.removeClass('success').addClass('error').css('color', '#ef4444').text(configError);
                    showNotice('error', configError);
                    return;
                }

                $button.prop('disabled', true).text('Syncing...');
                $status.removeClass('success error').css('color', '#6b7280').text('⏳ Pulling data from Square...');

                $.ajax({
                    url: config.ajax_url,
                    type: 'POST',
                    timeout: 120000,
                    data: { action: 'yatoon_sync_now', nonce: config.nonce },
                    success: function(response) {
                        if (response && response.success) {
                            const message = responseMessage(response, 'Sync complete!');
                            const hasWarnings = !!(response.data && response.data.data && Array.isArray(response.data.data.warnings) && response.data.data.warnings.length);
                            $status.removeClass('error success warning').addClass(hasWarnings ? 'warning' : 'success')
                                .css('color', hasWarnings ? '#92400e' : '#10b981').text((hasWarnings ? '⚠ ' : '✓ ') + message + ' · Just now');
                            showNotice(hasWarnings ? 'warning' : 'success', message);
                            setTimeout(function() { window.location.reload(); }, 1500);
                            return;
                        }

                        const message = responseMessage(response, strings.sync_error || 'Sync failed. Please check your settings.');
                        $status.removeClass('success').addClass('error').css('color', '#ef4444').text('❌ ' + message);
                        showNotice('error', message);
                    },
                    error: function(xhr) {
                        let message = strings.sync_error || 'Sync failed. Please check your settings.';
                        if (xhr.responseJSON) {
                            message = responseMessage(xhr.responseJSON, message);
                        }
                        $status.removeClass('success').addClass('error').css('color', '#ef4444').text('❌ ' + message);
                        showNotice('error', message);
                    },
                    complete: function() {
                        $button.prop('disabled', false).html(originalHtml);
                    }
                });
            });
        
        // Archive Service; preserve booking history and allow reactivation.
        $(document).on('click', '.sbs-delete-service', function() {
            if (!confirm('Archive this service? Existing bookings and options will be preserved. You can reactivate it by editing the service.')) {
                return;
            }
            
            const $button = $(this);
            const serviceId = $button.data('id');
            const $row = $button.closest('tr');
            
            $button.prop('disabled', true).text('Archiving...');
            
            $.ajax({
                url: sbsAdmin.ajax_url,
                type: 'POST',
                data: {
                    action: 'yatoon_delete_service',
                    nonce: sbsAdmin.nonce,
                    service_id: serviceId
                },
                success: function(response) {
                    if (response.success) {
                        showNotice('success', response.data.message);
                        window.location.reload();
                    } else {
                        showNotice('error', response.data.message);
                        $button.prop('disabled', false).text('Archive');
                    }
                },
                error: function() {
                    showNotice('error', 'Failed to archive service');
                    $button.prop('disabled', false).text('Archive');
                }
            });
        });

        enhanceResizableTables();
        $(window).on('resize', function() {
            $('.sbs-admin-page table.yatoon-resizable-table').each(function() {
                syncResizableTableWidth($(this));
            });
        });

        function enhanceResizableTables() {
            $('.sbs-admin-page table.wp-list-table, .sbs-admin-page table.widefat').not('.form-table').each(function(tableIndex) {
                const $table = $(this);
                if ($table.attr('id') === 'sbs-services-table') {
                    return;
                }
                if ($table.data('yatoonResizableReady') || !$table.find('thead th').length) {
                    return;
                }

                $table.data('yatoonResizableReady', true).addClass('yatoon-resizable-table');
                if (!$table.parent().hasClass('yatoon-admin-table-scroll') && !$table.parent().hasClass('sbs-admin-table-wrap')) {
                    $table.wrap('<div class="yatoon-admin-table-scroll"></div>');
                }

                const storageKey = 'yatoon-admin-table-widths:v2:' + location.pathname + ':' + (new URLSearchParams(location.search).get('page') || 'page') + ':' + ($table.attr('id') || tableIndex);
                let savedWidths = {};
                try {
                    savedWidths = JSON.parse(localStorage.getItem(storageKey) || '{}');
                } catch (err) {
                    savedWidths = {};
                }

                $table.find('thead th').each(function() {
                    const $th = $(this);
                    if ($th.attr('colspan')) {
                        return;
                    }
                    // Real cell position in the row (a leading checkbox <td> counts).
                    const colIndex = $th.index();
                    const minWidth = getColumnMinWidth($table, colIndex);
                    const saved = parseInt(savedWidths[colIndex], 10);
                    const defaultWidth = getColumnDefaultWidth($table, colIndex);
                    const current = Math.max(minWidth, saved || defaultWidth || Math.round($th.outerWidth()));
                    setColumnWidth($table, colIndex, current);
                    $('<span class="yatoon-col-resizer" aria-hidden="true"></span>').appendTo($th).on('mousedown touchstart', function(e) {
                        const point = e.originalEvent.touches ? e.originalEvent.touches[0] : e;
                        const startX = point.pageX;
                        const startWidth = $th.outerWidth();
                        const $handle = $(this).addClass('is-dragging');
                        $('body').addClass('yatoon-table-resizing');
                        e.preventDefault();

                        $(document).on('mousemove.yatoonResize touchmove.yatoonResize', function(moveEvent) {
                            const movePoint = moveEvent.originalEvent.touches ? moveEvent.originalEvent.touches[0] : moveEvent;
                            const nextWidth = Math.max(getColumnMinWidth($table, colIndex), Math.round(startWidth + movePoint.pageX - startX));
                            setColumnWidth($table, colIndex, nextWidth);
                            savedWidths[colIndex] = nextWidth;
                            syncResizableTableWidth($table);
                        });

                        $(document).on('mouseup.yatoonResize touchend.yatoonResize touchcancel.yatoonResize', function() {
                            localStorage.setItem(storageKey, JSON.stringify(savedWidths));
                            $handle.removeClass('is-dragging');
                            $('body').removeClass('yatoon-table-resizing');
                            $(document).off('.yatoonResize');
                        });
                    });
                });

                $table.find('tbody td').each(function() {
                    const $cell = $(this);
                    const text = $.trim($cell.text());
                    if (text && !$cell.attr('title')) {
                        $cell.attr('title', text);
                    }
                });
                attachTableScrollbar($table);
                syncResizableTableWidth($table);
            });
        }

        function setColumnWidth($table, colIndex, width) {
            width = Math.max(getColumnMinWidth($table, colIndex), width);
            $table.find('tr').each(function() {
                $(this).children('th,td').eq(colIndex).css({
                    width: width + 'px',
                    minWidth: width + 'px',
                    maxWidth: width + 'px'
                });
            });
        }

        function syncResizableTableWidth($table) {
            let total = 0;
            $table.find('thead th').each(function() {
                total += Math.max(44, Math.round($(this).outerWidth()));
            });
            if (total > 0) {
                $table.css('min-width', Math.max(total, $table.attr('id') === 'sbs-bookings-table' ? 0 : 1180) + 'px');
            }
            syncTableScrollbar($table);
        }

        function attachTableScrollbar($table) {
            const $wrap = $table.closest('.sbs-admin-table-wrap, .yatoon-admin-table-scroll');
            if ($table.attr('id') === 'sbs-staff-table') {
                // The Staff table already has the wrapper's native horizontal
                // scrollbar. Do not append a second synchronized scrollbar.
                $wrap.children('.yatoon-table-x-scrollbar').remove();
                return;
            }
            if (!$wrap.length || $wrap.children('.yatoon-table-x-scrollbar').length) {
                return;
            }

            const $bar = $('<div class="yatoon-table-x-scrollbar" aria-hidden="true"><div class="yatoon-table-x-scrollbar-inner"></div></div>');
            $wrap.append($bar);

            let syncing = false;
            $wrap.on('scroll.yatoonTableX', function() {
                if (syncing) {
                    return;
                }
                syncing = true;
                $bar.scrollLeft($wrap.scrollLeft());
                syncing = false;
            });
            $bar.on('scroll.yatoonTableX', function() {
                if (syncing) {
                    return;
                }
                syncing = true;
                $wrap.scrollLeft($bar.scrollLeft());
                syncing = false;
            });
            syncTableScrollbar($table);
        }

        function syncTableScrollbar($table) {
            const $wrap = $table.closest('.sbs-admin-table-wrap, .yatoon-admin-table-scroll');
            const $bar = $wrap.children('.yatoon-table-x-scrollbar');
            if (!$wrap.length || !$bar.length) {
                return;
            }

            const scrollWidth = Math.max($table.outerWidth(), $table[0] ? $table[0].scrollWidth : 0, $wrap[0] ? $wrap[0].scrollWidth : 0);
            $bar.children('.yatoon-table-x-scrollbar-inner').width(scrollWidth);
            $bar.toggle(scrollWidth > Math.ceil($wrap.innerWidth()) + 2);
            $bar.scrollLeft($wrap.scrollLeft());
        }

        function getColumnDefaultWidth($table, colIndex) {
            if ($table.attr('id') === 'sbs-staff-table') {
                // Services & Duration is a primary staff action. Keep its
                // label visible even when another visit saved narrow columns.
                // Checkbox, ID, Photo, Name, Priority, Email, Status, Show Online,
                // Services, Time Off, Portal Access, PIN, Actions.
                const staffDefaults = [36, 40, 56, 130, 64, 120, 70, 110, 220, 90, 120, 90, 120];
                return staffDefaults[colIndex] || 0;
            }
            if ($table.attr('id') === 'sbs-services-table') {
                const defaults = [44, 34, 76, 0, 520, 90, 88, 0, 0, 86, 0];
                return defaults[colIndex] || 0;
            }
            if ($table.attr('id') === 'sbs-bookings-table') {
                // Checkbox, ID, Customer, Service, Staff, Date, Price, Status, Payment, Sync, Actions:
                // sized so Status, Payment and Actions fit without sideways scrolling.
                const bookingDefaults = [36, 60, 150, 130, 100, 130, 70, 120, 120, 80, 100];
                return bookingDefaults[colIndex] || 0;
            }
            return 0;
        }

        function getColumnMinWidth($table, colIndex) {
            if ($table.attr('id') === 'sbs-staff-table') {
                return colIndex === 8 ? 220 : 56;
            }
            if ($table.attr('id') === 'sbs-services-table') {
                const mins = [44, 30, 64, 0, 240, 72, 70, 0, 0, 70, 0];
                return mins[colIndex] || 56;
            }
            return 56;
        }
        
        // Helper function to show admin notices
        function showNotice(type, message) {
            const noticeClass = type === 'success' ? 'notice-success' : (type === 'warning' ? 'notice-warning' : 'notice-error');
            const $notice = $('<div class="notice ' + noticeClass + ' is-dismissible sbs-notice"><p></p></div>');
            $notice.find('p').text(message == null ? '' : String(message));
            
            $('.wrap h1').after($notice);
            
            // Auto-dismiss after 5 seconds
            setTimeout(function() {
                $notice.fadeOut(300, function() {
                    $(this).remove();
                });
            }, 5000);
            
            // Handle dismiss button
            $notice.on('click', '.notice-dismiss', function() {
                $notice.fadeOut(300, function() {
                    $(this).remove();
                });
            });
        }
    });

})(jQuery);
