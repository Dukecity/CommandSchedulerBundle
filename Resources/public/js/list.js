/*
 * List page: DataTables setup, CSV export without formula injection, tag filter.
 */
(function () {
    'use strict';

    // CSV/formula injection: prefix cells that a spreadsheet would interpret as a formula
    function dukecityCsvSafe(data)
    {
        // DOMParser does not execute scripts, unlike assigning innerHTML of a live element
        var text = new DOMParser().parseFromString(String(data), 'text/html').body.textContent.trim();

        // plain numbers (e.g. a negative priority) stay untouched
        if (/^-?\d+(\.\d+)?$/.test(text)) {
            return text;
        }

        return /^[=+\-@\t\r]/.test(text) ? "'" + text : text;
    }

    document.addEventListener("DOMContentLoaded", function ()
    {
        var tableDuketownCronjobs = new DataTable('#duketown-cronjobs', {
            stateSave: true,
            dom: 'Bfrtip',
            buttons: [
                'colvis',
                {
                    extend: 'csv',
                    exportOptions: {
                        format: {
                            body: function (data) { return dukecityCsvSafe(data); },
                            header: function (data) { return dukecityCsvSafe(data); }
                        }
                    }
                },
                //'print',
                //'excel',
            ],
            /*rowGroup: {
                dataSrc: 1
            },*/
            order: [[ 8, "desc" ], [ 9, "desc" ]],
            columnDefs: [
                {
                    target: [2, 3, 9],
                    columnControl: {
                        target: 0,
                        content: [['searchList']]
                    }
                }
            ],
            paging: false,
            ordering: true,
            info: false,
            search: false,
            responsive: true,
            // remember the selected tag together with the rest of the table state
            stateSaveParams: function (settings, data) {
                var tagFilter = document.getElementById('duketown-cronjobs-tag-filter');
                data.dukecityTag = tagFilter ? tagFilter.value : '';
            }
        } );

        dukecityTagFilter(tableDuketownCronjobs, 4, document.getElementById('duketown-cronjobs-tag-filter'));
    } );

    // filter the list by exactly one tag (a cell can hold several tags, so the column search list can't be used)
    function dukecityTagFilter(table, column, select)
    {
        if (!select) {
            return;
        }

        var rowTags = {};
        table.rows().indexes().each(function (rowIdx) {
            try {
                rowTags[rowIdx] = JSON.parse(table.cell(rowIdx, column).node().dataset.tags || '[]');
            } catch (e) {
                rowTags[rowIdx] = [];
            }
        });

        var apply = function () {
            var tag = select.value;
            table.column(column).search.fixed('dukecity-tag', tag === '' ? '' : function (cellData, rowData, rowIdx) {
                return (rowTags[rowIdx] || []).indexOf(tag) !== -1;
            });
            table.draw();
        };

        var saved = table.state.loaded();
        if (saved && saved.dukecityTag && Array.prototype.some.call(select.options, function (o) { return o.value === saved.dukecityTag; })) {
            select.value = saved.dukecityTag;
        }

        select.addEventListener('change', apply);
        apply();
    }
})();
