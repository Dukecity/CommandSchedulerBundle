/*
 * Asks for confirmation before a form is submitted: <form data-confirm="Really delete?">
 * (replaces inline onsubmit handlers, which a Content-Security-Policy without 'unsafe-inline' blocks).
 */
(function () {
    'use strict';

    document.addEventListener('submit', function (event) {
        var form = event.target;
        var message = form instanceof HTMLFormElement ? form.getAttribute('data-confirm') : null;

        if (message !== null && !window.confirm(message)) {
            event.preventDefault();
        }
    });
})();
