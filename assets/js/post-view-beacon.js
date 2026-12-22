/**
 * Reports one view of a post to the Visitor & Post View Statistics plugin.
 *
 * A cached post page never reaches PHP, so the view is counted by this
 * request instead. The referrer is sent along because the beacon's own
 * Referer header is always the post itself.
 */
(function () {
    'use strict';

    var script = document.currentScript;

    if (!script) {
        return;
    }

    var endpoint = script.getAttribute('data-endpoint');
    var postId = script.getAttribute('data-post-id');

    if (!endpoint || !postId) {
        return;
    }

    var data = new FormData();
    data.append('post_id', postId);
    data.append('referrer', document.referrer || '');

    if (navigator.sendBeacon && navigator.sendBeacon(endpoint, data)) {
        return;
    }

    fetch(endpoint, { method: 'POST', body: data, keepalive: true, credentials: 'same-origin' }).catch(function () {
        // A missed view is not worth surfacing to the visitor.
    });
}());
