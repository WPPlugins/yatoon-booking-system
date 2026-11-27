<?php
/** Centered confirmation windows: marked forms (recovery page) and every browser confirm() call. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class YATOON_Confirm_Dialog {
    private static $global_printed = false;

    /**
     * Replaces the browser's confirm() box everywhere in the plugin's admin
     * pages and on front-end pages that load the plugin's scripts.
     *
     * confirm() must answer immediately, so the replacement answers "no" at
     * once, shows the centered window, and when the person presses OK it
     * repeats the click or form submit that asked, letting that confirm() answer
     * "yes". A confirm() that is not caused by a click or a form submit (for
     * example after a server reply) keeps using the browser's own box.
     */
    public static function init() {
        add_action( 'admin_head', array( __CLASS__, 'print_admin' ), 1 );
        add_action( 'wp_footer', array( __CLASS__, 'print_front' ), 1 );
    }

    public static function print_admin() {
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check.
        if ( 0 === strpos( $page, 'sbs-' ) || 0 === strpos( $page, 'yatoon' ) ) {
            self::print_global();
        }
    }

    public static function print_front() {
        $scripts = wp_scripts();
        // Footer scripts are queued but not printed yet at this point.
        foreach ( array_merge( (array) $scripts->queue, (array) $scripts->done ) as $handle ) {
            if ( 0 === strpos( (string) $handle, 'yatoon' ) || 0 === strpos( (string) $handle, 'sbs-' ) ) {
                self::print_global();
                return;
            }
        }
    }

    private static function print_global() {
        if ( self::$global_printed ) { return; }
        self::$global_printed = true;
        $labels = array(
            'cancel' => __( 'Cancel', 'yatoon-booking-system' ),
            'ok'     => __( 'OK', 'yatoon-booking-system' ),
        );
        echo '<style id="yatoon-confirm-global-css">'
            . '.yatoon-cf-backdrop{position:fixed;inset:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(15,23,42,.55)}'
            . '.yatoon-cf-box{box-sizing:border-box;width:100%;max-width:440px;max-height:90vh;overflow:auto;padding:24px;border-radius:12px;background:#fff;color:#1d2327;box-shadow:0 20px 50px rgba(0,0,0,.3);font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}'
            . '.yatoon-cf-box p{margin:0 0 20px;font-size:15px;line-height:1.5;white-space:pre-line;overflow-wrap:anywhere}'
            . '.yatoon-cf-actions{display:flex;justify-content:flex-end;gap:8px}'
            . '.yatoon-cf-actions button{min-height:36px;padding:0 16px;border-radius:6px;border:1px solid #8c8f94;background:#f6f7f7;color:#2c3338;font:inherit;font-size:14px;cursor:pointer}'
            . '.yatoon-cf-actions button.yatoon-cf-ok{border-color:#2271b1;background:#2271b1;color:#fff}'
            . '.yatoon-cf-actions button.yatoon-cf-ok.is-danger{border-color:#b32d2e;background:#b32d2e}'
            . '.yatoon-cf-actions button:focus-visible{outline:2px solid #2271b1;outline-offset:2px}'
            . '</style>';
        ?>
<script id="yatoon-confirm-global-js">
(function () {
    if (window.__yatoonConfirmInstalled) { return; }
    window.__yatoonConfirmInstalled = true;
    var labels = <?php echo wp_json_encode( $labels ); ?>;
    var nativeConfirm = window.confirm ? window.confirm.bind(window) : function () { return true; };
    var trigger = null;
    var chain = null; // { info, approved } while a confirmed action is being repeated
    var open = false;
    var clearTimer = 0;

    function remember(info) {
        trigger = info;
        clearTimeout(clearTimer);
        clearTimer = setTimeout(function () { trigger = null; }, 0);
    }
    document.addEventListener('click', function (event) {
        if (!event.isTrusted || event.button) { return; }
        remember({ type: 'click', el: event.target });
    }, true);
    document.addEventListener('submit', function (event) {
        if (!event.isTrusted) { return; }
        remember({ type: 'submit', el: event.target, submitter: event.submitter || null });
    }, true);

    function replay(info, approved) {
        chain = { info: info, approved: approved };
        try {
            if (info.type === 'submit' && info.el && info.el.isConnected) {
                if (info.el.requestSubmit) { info.el.requestSubmit(info.submitter || undefined); } else { info.el.submit(); }
            } else if (info.el && info.el.isConnected) {
                if (typeof info.el.click === 'function') { info.el.click(); }
                else { info.el.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, view: window })); }
            }
        } finally {
            chain = null;
        }
    }

    function show(message, info, approved) {
        open = true;
        var previous = document.activeElement;
        var backdrop = document.createElement('div');
        backdrop.className = 'yatoon-cf-backdrop';
        var box = document.createElement('div');
        box.className = 'yatoon-cf-box';
        box.setAttribute('role', 'alertdialog');
        box.setAttribute('aria-modal', 'true');
        var text = document.createElement('p');
        text.textContent = message;
        var actions = document.createElement('div');
        actions.className = 'yatoon-cf-actions';
        var cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.textContent = labels.cancel;
        var ok = document.createElement('button');
        ok.type = 'button';
        ok.className = 'yatoon-cf-ok';
        ok.textContent = labels.ok;
        var danger = /\b(delete|remove|void|revoke|discard|permanent(ly)?|undo|can.?t be undone|cannot be undone)\b/i.test(message);
        if (danger) { ok.classList.add('is-danger'); }
        actions.appendChild(cancel);
        actions.appendChild(ok);
        box.appendChild(text);
        box.appendChild(actions);
        backdrop.appendChild(box);
        document.body.appendChild(backdrop);
        (danger ? cancel : ok).focus();

        function close() {
            document.removeEventListener('keydown', onKey, true);
            backdrop.remove();
            open = false;
            if (previous && previous.isConnected && previous.focus) { previous.focus(); }
        }
        function onKey(event) {
            if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); }
            else if (event.key === 'Tab') {
                event.preventDefault();
                (document.activeElement === cancel ? ok : cancel).focus();
            }
        }
        document.addEventListener('keydown', onKey, true);
        cancel.addEventListener('click', function (event) { event.stopPropagation(); close(); });
        backdrop.addEventListener('mousedown', function (event) { if (event.target === backdrop) { close(); } });
        ok.addEventListener('click', function (event) {
            event.stopPropagation();
            close();
            approved = approved.concat([message]);
            replay(info, approved);
        });
    }

    window.confirm = function (message) {
        var text = String(message === undefined || message === null ? '' : message);
        if (chain) {
            if (chain.approved.indexOf(text) !== -1) { return true; }
            show(text, chain.info, chain.approved);
            return false;
        }
        if (open) { return false; }
        if (!trigger || !trigger.el || !document.body) { return nativeConfirm(message); }
        var info = trigger;
        trigger = null;
        show(text, info, []);
        return false;
    };
})();
</script>
        <?php
    }

    public static function print_script() {
        static $printed = false;
        if ( $printed ) { return; }
        $printed = true;
        ?>
        <style>
            .yatoon-confirm-backdrop{position:fixed;inset:0;z-index:100000;display:flex;align-items:center;justify-content:center;padding:16px;background:rgba(15,23,42,.55)}
            .yatoon-confirm-backdrop[hidden]{display:none}
            .yatoon-confirm-box{box-sizing:border-box;width:100%;max-width:440px;max-height:90vh;overflow:auto;padding:24px;border-radius:12px;background:#fff;color:#1d2327;box-shadow:0 20px 50px rgba(0,0,0,.3)}
            .yatoon-confirm-box p{margin:0 0 20px;white-space:pre-line;overflow-wrap:anywhere}
            .yatoon-confirm-actions{display:flex;justify-content:flex-end;gap:8px}
        </style>
        <div class="yatoon-confirm-backdrop" id="yatoon-confirm-backdrop" hidden>
            <div class="yatoon-confirm-box" role="alertdialog" aria-modal="true" aria-labelledby="yatoon-confirm-text">
                <p id="yatoon-confirm-text"></p>
                <div class="yatoon-confirm-actions">
                    <button type="button" class="button" id="yatoon-confirm-cancel"><?php esc_html_e( 'Cancel', 'yatoon-booking-system' ); ?></button>
                    <button type="button" class="button button-primary" id="yatoon-confirm-ok"><?php esc_html_e( 'OK', 'yatoon-booking-system' ); ?></button>
                </div>
            </div>
        </div>
        <script id="yatoon-confirm-js">
        (function () {
            'use strict';
            const backdrop = document.getElementById('yatoon-confirm-backdrop');
            const text = document.getElementById('yatoon-confirm-text');
            const ok = document.getElementById('yatoon-confirm-ok');
            const cancel = document.getElementById('yatoon-confirm-cancel');
            const defaultLabel = ok.textContent;
            let pending = null;
            let approved = null;

            function close() {
                const request = pending;
                pending = null;
                backdrop.hidden = true;
                if (request && request.opener && request.opener.isConnected) request.opener.focus();
                return request;
            }

            document.addEventListener('submit', function (event) {
                const form = event.target;
                if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-yatoon-confirm') || form === approved || event.defaultPrevented) return;
                const message = form.getAttribute('data-yatoon-confirm');
                if (!HTMLFormElement.prototype.requestSubmit) {
                    if (!window.confirm(message)) event.preventDefault();
                    return;
                }
                // Other submit listeners run only on the approved submission.
                event.preventDefault();
                event.stopImmediatePropagation();
                if (pending) return;
                pending = { form, submitter: event.submitter, opener: document.activeElement };
                text.textContent = message;
                ok.textContent = form.getAttribute('data-yatoon-confirm-ok') || defaultLabel;
                backdrop.hidden = false;
                cancel.focus();
            }, true);
            ok.addEventListener('click', function () {
                const request = close();
                if (!request || !request.form.isConnected) return;
                approved = request.form;
                try {
                    const submitter = request.submitter;
                    HTMLFormElement.prototype.requestSubmit.call(approved, submitter && submitter.form === approved ? submitter : undefined);
                } finally {
                    approved = null;
                }
            });
            cancel.addEventListener('click', close);
            backdrop.addEventListener('click', function (event) { if (event.target === backdrop) close(); });
            document.addEventListener('keydown', function (event) {
                if (!pending) return;
                if (event.key === 'Escape') {
                    event.preventDefault();
                    event.stopPropagation();
                    close();
                } else if (event.key === 'Tab') {
                    event.preventDefault();
                    (document.activeElement === cancel ? ok : cancel).focus();
                }
            }, true);
        }());
        </script>
        <?php
    }
}

YATOON_Confirm_Dialog::init();
