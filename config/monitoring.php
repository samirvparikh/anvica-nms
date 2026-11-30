<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Stale device threshold (minutes)
    |--------------------------------------------------------------------------
    |
    | If a device has not posted to /api/device/data within this many minutes,
    | it is marked Down and a Device Down alert is created.
    |
    */
    'stale_after_minutes' => (int) env('DEVICE_STALE_AFTER_MINUTES', 5),

    /*
    | Live map: start position when no device has GPS coordinates yet.
    */
    'map_center' => [(float) env('NMS_MAP_CENTER_LAT', 22.5), (float) env('NMS_MAP_CENTER_LNG', 72.0)],
    'map_zoom' => (int) env('NMS_MAP_ZOOM', 7),
];
