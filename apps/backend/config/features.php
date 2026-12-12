<?php

return [

    /*
    |--------------------------------------------------------------------------
    | In-app feedback & bug reports (staff portal)
    |--------------------------------------------------------------------------
    |
    | When false, feedback API returns 404 and the frontend should not show
    | the floating action button (mirror with VITE_ENABLE_FEEDBACK_SYSTEM).
    |
    */

    'feedback_system' => env('ENABLE_FEEDBACK_SYSTEM', false),

];
