<?php

return [

    /*
    | Heartbeat age at or under this many seconds is treated as alive.
    | The scheduler is invoked once a minute, so 180 seconds allows two
    | missed minutes before the admin status becomes Down.
    */
    'heartbeat_healthy_seconds' => (int) env('MONITORING_HEARTBEAT_HEALTHY_SECONDS', 180),

    'expected_interval_seconds' => (int) env('MONITORING_EXPECTED_INTERVAL_SECONDS', 60),

    /*
    | A job is overdue only when execution history exists and the last
    | successful run is older than the cadence threshold.
    */
    'overdue' => [
        'every_minute_seconds' => (int) env('MONITORING_OVERDUE_EVERY_MINUTE_SECONDS', 180),
        'hourly_minutes' => (int) env('MONITORING_OVERDUE_HOURLY_MINUTES', 90),
        'daily_hours' => (int) env('MONITORING_OVERDUE_DAILY_HOURS', 26),
    ],

    /*
    | A row left in "started" with no finish is stale after this long.
    | Daily mail tasks can run longer than the queue worker, so they
    | use a wider window.
    */
    'stale_started_seconds' => [
        'every_minute' => (int) env('MONITORING_STALE_EVERY_MINUTE_SECONDS', 180),
        'hourly' => (int) env('MONITORING_STALE_HOURLY_SECONDS', 900),
        'daily' => (int) env('MONITORING_STALE_DAILY_SECONDS', 1800),
    ],

    /*
    | Pending database-queue jobs older than this, while the heartbeat
    | is fresh, mean the worker is not draining the queue.
    */
    'queue_pending_stale_seconds' => (int) env('MONITORING_QUEUE_PENDING_STALE_SECONDS', 180),

];
