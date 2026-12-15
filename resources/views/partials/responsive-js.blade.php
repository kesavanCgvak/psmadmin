@include('partials.admin-all-batches-js')
<script>
function initResponsiveDataTable(tableId, options) {
    options = options || {};
    var skipLargeAllMode = !!options.skipLargeAllMode;
    if (options.skipLargeAllMode) {
        delete options.skipLargeAllMode;
    }

    var defaultOptions = {
        responsive: true,
        lengthChange: true,
        autoWidth: false,
        scrollX: false,
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
        order: [[0, "desc"]],
        language: {
            search: "Search:",
            lengthMenu: "Show _MENU_",
            info: "Showing _START_ to _END_ of _TOTAL_ entries",
            infoEmpty: "No entries available",
            infoFiltered: "(filtered from _MAX_ total)",
            zeroRecords: "No matching entries found",
            paginate: {
                first: "First",
                last: "Last",
                next: "Next",
                previous: "Prev"
            }
        },
        pagingType: "simple_numbers",
        stateSave: true,
        stateSaveCallback: function (settings, data) {
            localStorage.setItem('DataTables_psm2_' + settings.nTable.id, JSON.stringify(data));
        },
        stateLoadCallback: function (settings) {
            var raw = localStorage.getItem('DataTables_psm2_' + settings.nTable.id);
            if (!raw) {
                return null;
            }
            var state = JSON.parse(raw);
            if (state && Number(state.length) === -1) {
                $(settings.nTable).data('adminRestoreAll', true);
                state.length = 25;
            }
            return state;
        },
        drawCallback: function () {
            if (window.jQuery && jQuery.fn.tooltip) {
                jQuery('#' + tableId + ' [title]').tooltip({ container: 'body', trigger: 'hover' });
            }
        }
    };

    var tableEl = document.getElementById(tableId);
    var firstHeader = tableEl ? tableEl.querySelector('thead th') : null;
    if (!options.order && firstHeader && firstHeader.querySelector('input[type="checkbox"]')) {
        defaultOptions.order = [[1, "desc"]];
    }
    if (!options.columnDefs) {
        defaultOptions.columnDefs = [
            { responsivePriority: 1, targets: -1 },
            { responsivePriority: 2, targets: 1 }
        ];
    }

    var mergedOptions = $.extend(true, {}, defaultOptions, options);
    var table = $('#' + tableId).DataTable(mergedOptions);

    if (!skipLargeAllMode && typeof attachAdminAllBatches === 'function') {
        attachAdminAllBatches(table);
    }

    var resizeTimer;
    $(window).on('resize.psm-' + tableId, function () {
        window.clearTimeout(resizeTimer);
        resizeTimer = window.setTimeout(function () {
            table.columns.adjust().responsive.recalc();
        }, 150);
    });

    $('#' + tableId + ' tbody').on('mouseenter', 'td', function () {
        if (this.offsetWidth < this.scrollWidth && !this.getAttribute('title')) {
            this.setAttribute('title', $(this).text());
        }
    });

    return table;
}
</script>
