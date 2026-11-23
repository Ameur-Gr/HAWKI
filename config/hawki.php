<?php


return [
    /*
    |--------------------------------------------------------------------------
    | HAWKI Configuration Attributes
    |--------------------------------------------------------------------------
    |
    | HAWKI Attributes can be set in the .env file.
    |
    |
    |
    | !!! YOU CAN NOT CHANGE THE MIGRATION ATTRIBUTES AFTER MIGRATING THE DATABASE !!!
    */

    'migration' => [
        'name' => env('HAWKI_NAME', 'Blablador'),
        'username' => env('HAWKI_USERNAME', 'Blablador'),
        'email' => 'blablador@fz-juelich.de',
        'employeetype' => 'system',
        'avatar_id' => env('HAWKI_AVATAR', 'blablador-icon.svg'),
    ],

    'aiHandle' => '@'. env('AI_MENTION_HANDLE', 'Blablador'),

    'security' => [
        'passkey' => [
            'allow_paste' => filter_var(env('APP_SECURITY_PASSKEY_ALLOW_PASTE', true), FILTER_VALIDATE_BOOLEAN),
            'char_limitation'=> filter_var(env('APP_SECURITY_PASSKEY_CHAR_LIMITATION', true), FILTER_VALIDATE_INT),
        ],
    ],
];
