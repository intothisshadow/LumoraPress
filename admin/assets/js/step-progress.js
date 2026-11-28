/**
 * Runs a form's server-side job in steps, updating a progress bar in place.
 *
 * Markup contract: form[data-lp-step-form] names its progress block's id in that
 * attribute; the block holds [data-lp-step-status], [data-lp-step-bar],
 * [data-lp-step-bar-wrap] and [data-lp-step-error]. Each response is JSON:
 * {done, redirect} when finished, {error} on failure, otherwise
 * {message, percent, continue_form, csrf_token} describing the next request.
 */
(function () {
    'use strict';

    var NEXT_STEP_DELAY_MS = 150;

    function start(form) {
        var root = document.getElementById(form.getAttribute('data-lp-step-form'));
        var progress = root.querySelector('[data-lp-step-progress]');
        var status = root.querySelector('[data-lp-step-status]');
        var bar = root.querySelector('[data-lp-step-bar]');
        var barWrap = root.querySelector('[data-lp-step-bar-wrap]');
        var errorEl = root.querySelector('[data-lp-step-error]');
        var button = form.querySelector('button[type="submit"]');
        var formToken = form.querySelector('input[name="csrf_token"]');

        function fail(message, freshFormToken) {
            if (freshFormToken && formToken) {
                formToken.value = freshFormToken;
            }

            errorEl.textContent = message;
            errorEl.hidden = false;
            progress.hidden = true;
            button.disabled = false;
        }

        function post(body) {
            fetch(form.getAttribute('action'), {
                method: 'POST',
                body: body,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'fetch' },
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data.error) {
                        fail(data.error, data.form_csrf_token);

                        return;
                    }

                    if (data.done) {
                        window.location.href = data.redirect;

                        return;
                    }

                    status.textContent = data.message;
                    bar.style.width = data.percent + '%';
                    barWrap.setAttribute('aria-valuenow', String(data.percent));

                    var next = new FormData();
                    next.append('form', data.continue_form);
                    next.append('csrf_token', data.csrf_token);
                    window.setTimeout(function () { post(next); }, NEXT_STEP_DELAY_MS);
                })
                .catch(function () {
                    fail('This was interrupted. Reload the page and try again.');
                });
        }

        errorEl.hidden = true;
        button.disabled = true;
        status.textContent = 'Starting…';
        progress.hidden = false;
        post(new FormData(form));
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('form[data-lp-step-form]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (typeof fetch !== 'function') {
                    return;
                }

                event.preventDefault();
                start(form);
            });
        });
    });
}());
