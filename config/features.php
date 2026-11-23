<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Application Features
    |--------------------------------------------------------------------------
    |
    | Optional features can be enabled or disabled without removing their
    | implementation. Disabled features are hidden from the UI and their
    | backend routes are blocked.
    |
    */

    'rooms' => filter_var(env('FEATURE_ROOMS', false), FILTER_VALIDATE_BOOLEAN),
];
