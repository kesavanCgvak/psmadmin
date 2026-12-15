@php
    $variant = $variant ?? 'primary';
    $icon = $icon ?? null;
    $label = $label ?? '';
    $type = $type ?? 'button';
    $class = trim('btn btn-'.$variant.' '.($class ?? ''));
@endphp
@if (! empty($href))
    <a href="{{ $href }}" class="{{ $class }}" @if(!empty($title)) title="{{ $title }}" @endif>
        @if ($icon)<i class="fas {{ $icon }}"></i> @endif{{ $label }}
    </a>
@else
    <button type="{{ $type }}" class="{{ $class }}" @if(!empty($title)) title="{{ $title }}" @endif>
        @if ($icon)<i class="fas {{ $icon }}"></i> @endif{{ $label }}
    </button>
@endif
