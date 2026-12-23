/*
 * Command select of the detail form: a search field above the select filters its options by command name or
 * namespace (replaces select2 and jQuery).
 *
 * Usage: <select data-command-filter data-filter-placeholder="Filter commands">
 *
 * Options are taken out of the select and put back, instead of hiding them: hidden <option> elements are still
 * shown by some browsers (Safari). The selected option always stays.
 */
(function () {
    'use strict';

    function matches(text, query) {
        return text.toLowerCase().indexOf(query) !== -1;
    }

    function enhance(select) {
        // the original structure: options outside a group (placeholder) and groups with their options
        var entries = Array.prototype.map.call(select.children, function (node) {
            return {
                node: node,
                options: 'OPTGROUP' === node.tagName ? Array.prototype.slice.call(node.children) : null
            };
        });

        var search = document.createElement('input');
        search.type = 'search';
        search.className = 'form-control mb-1';
        search.placeholder = select.getAttribute('data-filter-placeholder') || 'Filter';
        search.setAttribute('aria-label', search.placeholder);
        search.setAttribute('autocomplete', 'off');
        if (select.id) {
            search.setAttribute('aria-controls', select.id);
        }
        select.parentNode.insertBefore(search, select);

        // Enter would submit the form
        search.addEventListener('keydown', function (event) {
            if ('Enter' === event.key) {
                event.preventDefault();
            }
        });

        search.addEventListener('input', function () {
            var query = search.value.trim().toLowerCase();
            var selected = select.value;

            select.textContent = '';

            entries.forEach(function (entry) {
                if (null === entry.options) {
                    if ('' === query || entry.node.value === selected || matches(entry.node.textContent, query)) {
                        select.appendChild(entry.node);
                    }

                    return;
                }

                // a matching namespace shows all of its commands
                var groupMatches = matches(entry.node.label, query);
                var visible = entry.options.filter(function (option) {
                    return '' === query || groupMatches || option.value === selected || matches(option.textContent, query);
                });

                entry.node.textContent = '';
                visible.forEach(function (option) {
                    entry.node.appendChild(option);
                });

                if (visible.length > 0) {
                    select.appendChild(entry.node);
                }
            });

            select.value = selected;
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        Array.prototype.forEach.call(document.querySelectorAll('select[data-command-filter]'), enhance);
    });
})();
