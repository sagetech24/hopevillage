<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Annual Wallet Points Reset
    |--------------------------------------------------------------------------
    |
    | Controls the timezone used to trigger the January 1 midnight reset of
    | members' spendable wallet points (`users.total_points`) and the chunk
    | size used for bulk database updates.
    |
    */

    'annual_reset_timezone' => env('POINTS_RESET_TIMEZONE', 'Asia/Singapore'),

    'annual_reset_chunk_size' => (int) env('POINTS_RESET_CHUNK_SIZE', 500),

];
