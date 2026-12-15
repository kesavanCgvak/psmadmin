@php
    $panelId = 'psm-filter-panel-'.uniqid();
@endphp
<div {{ $attributes->merge(['class' => 'psm-filter-shell']) }}>
    <div class="psm-filter-shell__header">
        <button type="button"
                class="psm-filter-shell__toggle"
                aria-expanded="false"
                aria-controls="{{ $panelId }}">
            <span class="psm-filter-shell__title">
                <i class="fas fa-filter" aria-hidden="true"></i>
                <span>Filters</span>
            </span>
            <span class="psm-filter-shell__aside">
                <span class="psm-filter-shell__badge" hidden></span>
                <i class="fas fa-chevron-down psm-filter-shell__chevron" aria-hidden="true"></i>
            </span>
        </button>
    </div>
    <div class="psm-filter-shell__body" id="{{ $panelId }}">
        <div class="psm-filter-shell__inner">
            {{ $slot }}
        </div>
    </div>
</div>
