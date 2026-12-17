@if(! empty($job['key']))
    <p class="mb-2"><strong>Job identifier:</strong> <code>{{ $job['key'] }}</code></p>
@endif
@if(! empty($job['purpose']))
    <p class="mb-2"><strong>Purpose:</strong> {{ $job['purpose'] }}</p>
@endif
@if(! empty($job['action']))
    <p class="mb-2"><strong>What it does:</strong> {{ $job['action'] }}</p>
@endif
@if(! empty($job['conditions']))
    <p class="mb-2"><strong>When it runs:</strong> {{ $job['conditions'] }}</p>
@endif
@if(! empty($job['impact']))
    <p class="mb-2"><strong>Who is affected:</strong> {{ $job['impact'] }}</p>
@endif
