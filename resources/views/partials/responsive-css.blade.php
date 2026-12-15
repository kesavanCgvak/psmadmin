{{-- Structural helpers only. Colors live in public/css/psm-admin.css. --}}
<style>
    .content-header h1 {
        word-wrap: break-word;
        overflow-wrap: break-word;
    }

    table.dataTable {
        width: 100% !important;
    }

    @media (max-width: 576px) {
        .form-control,
        .custom-select,
        .btn {
            min-height: 44px;
        }

        table .btn,
        .dtr-data .btn,
        .dtr-details .btn,
        .psm-row-actions .btn,
        .psm-row-action {
            min-height: 35px;
            width: auto;
        }

        .card-footer .btn {
            width: 100%;
            margin-bottom: 0.5rem;
        }
    }

    @media print {
        .main-sidebar,
        .main-header,
        .card-tools,
        .dataTables_filter,
        .dataTables_length,
        .dataTables_paginate,
        .psm-breadcrumbs {
            display: none !important;
        }
    }
</style>
