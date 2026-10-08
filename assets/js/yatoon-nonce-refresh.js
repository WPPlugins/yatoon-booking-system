/* Retry only a nonce rejection, before the endpoint has performed any work. */
(function ($, window) {
    'use strict';
    var original = $.ajax;
    var refreshing = null;
    var knownNonces = [window.yatoonData && window.yatoonData.nonce];
    function field(data, key) {
        if (window.FormData && data instanceof window.FormData) return data.get(key);
        if (typeof data === 'string') return new URLSearchParams(data).get(key);
        return data && data[key];
    }
    function setNonce(data, nonce) {
        if (window.FormData && data instanceof window.FormData) { data.set('nonce', nonce); return data; }
        if (typeof data === 'string') { var params = new URLSearchParams(data); params.set('nonce', nonce); return params.toString(); }
        return $.extend({}, data, {nonce: nonce});
    }
    function refresh(url) {
        if (!refreshing) {
            refreshing = original({url: url, type: 'POST', dataType: 'json', cache: false,
                data: {action: 'yatoon_refresh_nonce'}, timeout: 15000}).then(function (response) {
                if (!response || !response.success || !response.data.nonce) throw new Error('Nonce refresh failed');
                knownNonces.push(response.data.nonce);
                window.yatoonData.nonce = response.data.nonce;
                return response.data.nonce;
            });
            var current = refreshing;
            current.always(function () { refreshing = null; });
            return current;
        }
        return refreshing;
    }
    $.ajax = function (url, options) {
        var settings = typeof url === 'string' ? $.extend({}, options, {url: url}) : $.extend({}, url);
        var action = String(field(settings.data, 'action') || '');
        var token = field(settings.data, 'nonce');
        var site = window.yatoonData;
        if (!site || !/^yatoon_/.test(action) || action === 'yatoon_refresh_nonce' || !token ||
            !settings.url || new URL(settings.url, window.location.href).origin !== window.location.origin) {
            return original.apply($, arguments);
        }
        // Staff/admin nonces remain bound to their own actions.
        if (knownNonces.indexOf(token) === -1 && token !== site.nonce) return original.apply($, arguments);
        var deferred = $.Deferred(), request, aborted = false;
        var context = settings.context || settings;
        var success = settings.success, error = settings.error, complete = settings.complete;
        delete settings.success; delete settings.error; delete settings.complete;
        function send(retried) {
            settings.data = setNonce(settings.data, site.nonce);
            request = original(settings);
            request.done(function () { deferred.resolveWith(context, arguments); });
            request.fail(function (xhr, status, cause) {
                if (!retried && !aborted && xhr.status === 403 && String(xhr.responseText).trim() === '-1') {
                    refresh(settings.url).done(function () { if (!aborted) send(true); })
                        .fail(function () { deferred.rejectWith(context, [xhr, status, cause]); });
                } else deferred.rejectWith(context, arguments);
            });
        }
        if (success) deferred.done(success);
        if (error) deferred.fail(error);
        if (complete) deferred.always(function (a, b, c) { complete.call(context, c && c.readyState !== undefined ? c : a, b); });
        var promise = deferred.promise();
        promise.abort = function () {
            aborted = true;
            if (request) request.abort();
            if (deferred.state() === 'pending') deferred.rejectWith(context, [request, 'abort', 'abort']);
            return promise;
        };
        send(false);
        return promise;
    };
})(jQuery, window);
