@if($chart['empty'])
    <p class="psm-empty">{{ $empty }}</p>
@else
    <div @class(['psm-chart', 'is-tall' => !empty($tall)])>
        <canvas id="{{ $chartId }}" role="img" aria-label="{{ $empty }}"></canvas>
    </div>
@endif
