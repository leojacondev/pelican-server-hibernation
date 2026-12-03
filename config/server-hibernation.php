<?php

return [
    // Idle minutes for servers that never had the setting saved (0 = never hibernate).
    'default_minutes' => (int) env('SERVER_HIBERNATION_DEFAULT_MINUTES', 0),
    // A server is never put to sleep before it has been up this long, so a fresh start has time to get players.
    'minimum_uptime_minutes' => (int) env('SERVER_HIBERNATION_MINIMUM_UPTIME', 5),
    // After asking the server to stop, kill it if it is still running after this many seconds (0 = never kill).
    'kill_after_seconds' => (int) env('SERVER_HIBERNATION_KILL_AFTER', 90),
];
