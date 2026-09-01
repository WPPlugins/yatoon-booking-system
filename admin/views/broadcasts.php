<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
if ( ! defined( 'ABSPATH' ) ) { exit;
}
$nonce = wp_create_nonce( 'yatoon_admin_nonce' );
$segment_types = YATOON_Broadcasts::get_segment_types();
?>
<div class="wrap sbs-admin-page" id="yatoon-broadcasts-wrap">
    <h1><?php esc_html_e( 'Broadcasts', 'yatoon-booking-system' ); ?></h1>
    <p class="yatoon-admin-subtitle"><?php esc_html_e( 'Send a one-off email or SMS to a group of clients - win back lapsed clients, promote a new service, or reach everyone who\'s booked something specific.', 'yatoon-booking-system' ); ?></p>

    <div class="yb-toolbar">
        <button type="button" class="button button-primary" id="yb-add-btn" style="height:38px;padding:0 20px;"><?php esc_html_e( '+ New Broadcast', 'yatoon-booking-system' ); ?></button>
    </div>

    <div id="yb-list">
        <?php if ( empty( $broadcasts ) ) : ?>
            <div class="yb-empty">
                <p style="font-size:15px;font-weight:600;color:#111827;"><?php esc_html_e( 'No broadcasts yet', 'yatoon-booking-system' ); ?></p>
                <p><?php esc_html_e( 'Try one: "It\'s been a while! Come back for 15% off your next Gel Manicure."', 'yatoon-booking-system' ); ?></p>
            </div>
        <?php else : foreach ( $broadcasts as $b ) :
            $badge_class = 'yb-badge-' . ( $b->status === 'sent' ? 'sent' : ( $b->status === 'sending' ? 'sending' : 'draft' ) );
            $segment_label = $segment_types[ $b->segment_type ] ?? $b->segment_type;
        ?>
        <div class="yb-row" data-id="<?php echo intval( $b->id ); ?>">
            <div class="yb-row-main">
                <div class="yb-row-name"><?php echo esc_html( $b->name ); ?> <span class="yb-badge <?php echo esc_attr( $badge_class ); ?>"><?php echo esc_html( $b->status ); ?></span></div>
                <div class="yb-row-detail">
                    <?php echo esc_html( ucfirst( $b->channel ) ); ?> - <?php echo esc_html( $segment_label ); ?> - <?php echo intval( $b->recipient_count ); ?> recipients
                    <?php if ( $b->status === 'sent' ) : ?>
                        - sent <?php echo intval( $b->sent_count ); ?><?php echo $b->failed_count ? ' (' . intval( $b->failed_count ) . ' failed)' : ''; ?> on <?php echo esc_html( mysql2date( 'M j, Y g:ia', $b->sent_at ) ); ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ( $b->status !== 'sent' ) : ?>
                <button type="button" class="button button-primary yb-resume-send" data-id="<?php echo intval( $b->id ); ?>" data-remaining="<?php echo intval( $b->recipient_count - $b->sent_count - $b->failed_count ); ?>"><?php esc_html_e( 'Send', 'yatoon-booking-system' ); ?></button>
            <?php endif; ?>
            <button type="button" class="button yb-delete" style="color:#dc2626;margin-left:8px;"><?php esc_html_e( 'Delete', 'yatoon-booking-system' ); ?></button>
        </div>
        <?php endforeach;
endif; ?>
    </div>
</div>

<div id="yb-modal-overlay">
    <div id="yb-modal">
        <button type="button" id="yb-modal-close"><?php esc_html_e( '&times;', 'yatoon-booking-system' ); ?></button>
        <h2><?php esc_html_e( 'New Broadcast', 'yatoon-booking-system' ); ?></h2>

        <label for="yb-field-name"><?php esc_html_e( 'Name (for your reference)', 'yatoon-booking-system' ); ?></label>
        <input type="text" id="yb-field-name" placeholder="<?php echo esc_attr__( 'e.g. Win-back 60 days', 'yatoon-booking-system' ); ?>">

        <label for="yb-field-segment"><?php esc_html_e( 'Send to', 'yatoon-booking-system' ); ?></label>
        <select id="yb-field-segment">
            <?php foreach ( $segment_types as $slug => $label ) : ?>
                <option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></option>
            <?php endforeach; ?>
        </select>

        <div id="yb-field-days-wrap" style="display:none;">
            <label for="yb-field-days"><?php esc_html_e( 'Days since last visit', 'yatoon-booking-system' ); ?></label>
            <input type="number" id="yb-field-days" min="1" value="60">
        </div>
        <div id="yb-field-service-wrap" style="display:none;">
            <label for="yb-field-service"><?php esc_html_e( 'Service', 'yatoon-booking-system' ); ?></label>
            <select id="yb-field-service">
                <?php foreach ( $services as $s ) : ?>
                    <option value="<?php echo intval( $s->id ); ?>"><?php echo esc_html( $s->name ); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div id="yb-field-tag-wrap" style="display:none;">
            <label for="yb-field-tag"><?php esc_html_e( 'Tag', 'yatoon-booking-system' ); ?></label>
            <input type="text" id="yb-field-tag" placeholder="<?php echo esc_attr__( 'e.g. VIP', 'yatoon-booking-system' ); ?>">
        </div>
        <div id="yb-segment-preview"><?php esc_html_e( 'Recipients:', 'yatoon-booking-system' ); ?> <strong id="yb-segment-count">-</strong></div>

        <label for="yb-field-channel"><?php esc_html_e( 'Channel', 'yatoon-booking-system' ); ?></label>
        <select id="yb-field-channel">
            <option value="email"><?php esc_html_e( 'Email', 'yatoon-booking-system' ); ?></option>
            <option value="sms">SMS</option>
        </select>

        <div id="yb-field-subject-wrap">
            <label for="yb-field-subject"><?php esc_html_e( 'Subject (for emails)', 'yatoon-booking-system' ); ?></label>
            <input type="text" id="yb-field-subject" placeholder="<?php echo esc_attr__( 'e.g. We miss you!', 'yatoon-booking-system' ); ?>">
        </div>

        <label for="yb-field-message"><?php esc_html_e( 'Message', 'yatoon-booking-system' ); ?></label>
        <textarea id="yb-field-message" placeholder="Hi {customer_first_name}, it's been a while! Come back this month for 15% off..."></textarea>
        <p style="font-size:11.5px;color:#6b7280;margin-top:4px;">
            Click to insert:
            <?php foreach ( array( '{customer_first_name}', '{business_name}' ) as $tag ) : ?>
                <code class="yb-tag-insert" style="background:#f3f4f6;padding:1px 5px;border-radius:4px;cursor:pointer;"><?php echo esc_html( $tag ); ?></code>
            <?php endforeach; ?>
        </p>

        <div id="yb-progress-wrap">
            <div id="yb-progress-bar-track"><div id="yb-progress-bar-fill"></div></div>
            <div id="yb-progress-text"><?php esc_html_e( 'Sending...', 'yatoon-booking-system' ); ?></div>
        </div>

        <div style="margin-top:20px;display:flex;justify-content:space-between;align-items:center;">
            <span id="yb-modal-msg" style="font-size:13px;color:#dc2626;"></span>
            <div>
                <button type="button" class="button" id="yb-modal-cancel"><?php esc_html_e( 'Cancel', 'yatoon-booking-system' ); ?></button>
                <button type="button" class="button button-primary" id="yb-save-send"><?php esc_html_e( 'Review & Send', 'yatoon-booking-system' ); ?></button>
            </div>
        </div>
    </div>
</div>

<script>
jQuery(function($) {
    const nonce = '<?php echo esc_js( $nonce ); ?>';
    let currentBroadcastId = null;

    function openModal() {
        $('#yb-field-name').val('');
        $('#yb-field-segment').val('all');
        $('#yb-field-days').val(60);
        $('#yb-field-tag').val('');
        $('#yb-field-channel').val('email');
        $('#yb-field-subject').val('');
        $('#yb-field-message').val('');
        $('#yb-modal-msg').text('');
        $('#yb-progress-wrap').hide();
        $('#yb-save-send').show().prop('disabled', false).text('Review & Send');
        syncSegmentFields();
        refreshSegmentCount();
        $('#yb-modal-overlay').addClass('is-open');
    }
    function closeModal() { $('#yb-modal-overlay').removeClass('is-open'); }

    function syncSegmentFields() {
        const seg = $('#yb-field-segment').val();
        $('#yb-field-days-wrap').toggle(seg === 'inactive_days');
        $('#yb-field-service-wrap').toggle(seg === 'service_history');
        $('#yb-field-tag-wrap').toggle(seg === 'tag');
    }

    function refreshSegmentCount() {
        $('#yb-segment-count').text('...');
        $.post(ajaxurl, {
            action: 'yatoon_broadcast_segment_count',
            nonce: nonce,
            segment_type: $('#yb-field-segment').val(),
            days: $('#yb-field-days').val(),
            service_id: $('#yb-field-service').val(),
            tag: $('#yb-field-tag').val(),
        }, function(resp) {
            $('#yb-segment-count').text(resp.success ? resp.data.count : '?');
        });
    }

    $('#yb-add-btn').on('click', openModal);
    $('#yb-modal-close, #yb-modal-cancel').on('click', closeModal);
    $('#yb-modal-overlay').on('click', function(e) { if (e.target === this) closeModal(); });
    $('#yb-field-segment, #yb-field-days, #yb-field-service, #yb-field-tag').on('change input', function() {
        syncSegmentFields();
        refreshSegmentCount();
    });

    $(document).on('click', '.yb-tag-insert', function() {
        const $ta = $('#yb-field-message');
        const tag = $(this).text();
        const el = $ta.get(0);
        const start = el.selectionStart || $ta.val().length;
        const val = $ta.val();
        $ta.val(val.slice(0, start) + tag + val.slice(start));
        el.focus();
    });

    function sendNextBatch(broadcastId, totalCount) {
        $.post(ajaxurl, {
            action: 'yatoon_broadcast_send_batch',
            nonce: nonce,
            broadcast_id: broadcastId,
        }, function(resp) {
            if (!resp.success) {
                $('#yb-progress-text').text(<?php echo wp_json_encode( __( 'Error sending - stopped.', 'yatoon-booking-system' ) ); ?>);
                return;
            }
            const sentSoFar = resp.data.sent_count + resp.data.failed_count;
            const pct = totalCount ? Math.round((sentSoFar / totalCount) * 100) : 100;
            $('#yb-progress-bar-fill').css('width', pct + '%');
            $('#yb-progress-text').text(`Sent ${resp.data.sent_count} of ${totalCount}${resp.data.failed_count ? ', ' + resp.data.failed_count + ' failed' : ''}...`);
            if (resp.data.done) {
                $('#yb-progress-text').text(`Done - sent ${resp.data.sent_count} of ${totalCount}${resp.data.failed_count ? ', ' + resp.data.failed_count + ' failed' : ''}.`);
                setTimeout(() => location.reload(), 1200);
            } else {
                sendNextBatch(broadcastId, totalCount);
            }
        });
    }

    $('#yb-save-send').on('click', function() {
        const $btn = $(this);
        const name = $('#yb-field-name').val().trim();
        const message = $('#yb-field-message').val().trim();
        if (!name || !message) {
            $('#yb-modal-msg').text(<?php echo wp_json_encode( __( 'Please fill in a name and message.', 'yatoon-booking-system' ) ); ?>);
            return;
        }
        const count = parseInt($('#yb-segment-count').text(), 10) || 0;
        if (!confirm(`Send this to ${count} recipient(s)? This can't be undone.`)) return;

        $btn.prop('disabled', true).text('Sending...');
        $.post(ajaxurl, {
            action: 'yatoon_broadcast_save_draft',
            nonce: nonce,
            name: name,
            channel: $('#yb-field-channel').val(),
            subject: $('#yb-field-subject').val(),
            message: message,
            segment_type: $('#yb-field-segment').val(),
            days: $('#yb-field-days').val(),
            service_id: $('#yb-field-service').val(),
            tag: $('#yb-field-tag').val(),
        }, function(resp) {
            if (!resp.success) {
                $('#yb-modal-msg').text((resp.data && resp.data.message) || <?php echo wp_json_encode( __( 'Could not save.', 'yatoon-booking-system' ) ); ?>);
                $btn.prop('disabled', false).text('Review & Send');
                return;
            }
            $btn.hide();
            $('#yb-progress-wrap').show();
            sendNextBatch(resp.data.broadcast_id, resp.data.recipient_count);
        });
    });

    $(document).on('click', '.yb-resume-send', function() {
        const id = $(this).data('id');
        const remaining = $(this).data('remaining');
        if (!confirm(`Resume sending to the remaining ${remaining} recipient(s)?`)) return;
        openModal();
        $('#yb-modal h2').text('Sending...');
        $('#yb-save-send').hide();
        $('#yb-progress-wrap').show();
        sendNextBatch(id, remaining);
    });

    $(document).on('click', '.yb-delete', function() {
        if (!confirm(<?php echo wp_json_encode( __( 'Delete this broadcast? This cannot be undone.', 'yatoon-booking-system' ) ); ?>)) return;
        const $row = $(this).closest('.yb-row');
        $.post(ajaxurl, {
            action: 'yatoon_broadcast_delete',
            nonce: nonce,
            id: $row.data('id'),
        }, function(resp) {
            if (resp.success) $row.remove();
        });
    });
});
</script>
