<?php

return [
    'requests_per_minute' => (int) env('MUSIC_REQUESTS_PER_MINUTE', 30),
    'calculations_per_hour' => (int) env('MUSIC_CALCULATIONS_PER_HOUR', 6),
    'provider_calls_per_day' => (int) env('MUSIC_PROVIDER_CALLS_PER_DAY', 900),
    'context_minutes' => (int) env('MUSIC_CONTEXT_MINUTES', 120),
];
