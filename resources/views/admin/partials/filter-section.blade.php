<div class="psm-filter">
    @if (! empty($title))
        <h2 class="h6 mb-3">{{ $title }}</h2>
    @endif
    {{ $slot ?? '' }}
</div>
