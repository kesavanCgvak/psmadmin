@php
    $tone = $tone ?? 'secondary';
    $map = [
        'primary' => 'badge-primary',
        'info' => 'badge-info',
        'success' => 'badge-success',
        'warning' => 'badge-warning',
        'danger' => 'badge-danger',
        'secondary' => 'badge-secondary',
    ];
    $class = $map[$tone] ?? 'badge-secondary';
@endphp
<span class="badge {{ $class }}">{{ $label }}</span>
