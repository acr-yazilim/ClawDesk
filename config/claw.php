<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Self-Hosted Mode
    |--------------------------------------------------------------------------
    |
    | When enabled (default for the open-source edition), subscription gates
    | are bypassed so every account on your instance can run projects and
    | connect desktop runners without billing.
    |
    */
    'self_hosted' => (bool) env('SELF_HOSTED', true),

    /*
    |--------------------------------------------------------------------------
    | Public User Registration
    |--------------------------------------------------------------------------
    |
    | The very first user registered on an empty instance always becomes an
    | administrator. Set ALLOW_REGISTRATION=false after creating your admin
    | account if you want a closed instance.
    |
    */
    'allow_registration' => (bool) env('ALLOW_REGISTRATION', true),

    /*
    |--------------------------------------------------------------------------
    | Optional Runner Download URL
    |--------------------------------------------------------------------------
    |
    | If you host prebuilt macOS/Linux runner archives externally, set the
    | base URL here. Otherwise users can run scripts/ directly from the repo.
    |
    */
    'runner_download_url' => (string) env('RUNNER_DOWNLOAD_URL', ''),
];
