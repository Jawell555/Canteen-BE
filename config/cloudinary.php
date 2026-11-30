<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cloudinary Credentials & Profile Media Settings
    |--------------------------------------------------------------------------
    |
    | Credentials are read strictly from environment variables and kept
    | exclusively on the backend. Missing credentials do not break unrelated
    | endpoints, and upload/delete actions fail safely when unconfigured.
    |
    */

    'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
    'api_key' => env('CLOUDINARY_API_KEY'),
    'api_secret' => env('CLOUDINARY_API_SECRET'),

    'profile_folder' => env('CLOUDINARY_PROFILE_FOLDER', 'canteena/profile-photos'),
    'menu_folder' => env('CLOUDINARY_MENU_FOLDER', 'canteena/menu-items'),
    'secure' => true,

];
