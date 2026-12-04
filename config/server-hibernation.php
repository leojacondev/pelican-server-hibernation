<?php

return [
    // Idle minutes for servers that never had the setting saved (0 = never hibernate).
    'default_minutes' => (int) env('SERVER_HIBERNATION_DEFAULT_MINUTES', 0),
    // A server is never put to sleep before it has been up this long, so a fresh start has time to get players.
    'minimum_uptime_minutes' => (int) env('SERVER_HIBERNATION_MINIMUM_UPTIME', 5),
    // After asking the server to stop, kill it if it is still running after this many seconds (0 = never kill).
    'kill_after_seconds' => (int) env('SERVER_HIBERNATION_KILL_AFTER', 90),
    // The waker image the Wakers page deploys, pinned by digest so a moved tag can never change what nodes run.
    // Updated when a new waker is released (see .github/workflows/waker.yml).
    'waker_image' => 'ghcr.io/leojacondev/pelican-hibernation-waker:0.2.2@sha256:3ba261a60985decb6f142a5a85c24493cb8d19c289fa7453a2458b7904712462',
];
