{{-- Filled from the active sidebar item by public/js/psm-admin.js unless items are passed. --}}
<nav class="psm-breadcrumbs" aria-label="Breadcrumb">
    @isset($items)
        @foreach ($items as $item)
            @if (! $loop->last && ! empty($item['url']))
                <a href="{{ $item['url'] }}">{{ $item['label'] }}</a>
            @else
                <span @if($loop->last) aria-current="page" @endif>{{ $item['label'] }}</span>
            @endif
            @if (! $loop->last)
                <span class="psm-crumb-sep" aria-hidden="true">/</span>
            @endif
        @endforeach
    @endisset
</nav>
