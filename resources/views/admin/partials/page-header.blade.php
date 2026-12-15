<div class="psm-page-header d-flex flex-wrap align-items-start justify-content-between">
    <div>
        <h1 class="m-0">{{ $title }}</h1>
        @if (! empty($subtitle))
            <p class="text-muted mb-0 mt-1">{{ $subtitle }}</p>
        @endif
    </div>
    @if (! empty($actions))
        <div class="psm-page-actions mt-2 mt-md-0">{!! $actions !!}</div>
    @endif
</div>
