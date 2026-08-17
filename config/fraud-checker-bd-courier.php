<?php

return [
    'steadfast' => [
        'user' => env('STEADFAST_USER'),
        'password' => env('STEADFAST_PASSWORD'),
        'api_key' => env('STEADFAST_API_KEY'),
        'secret_key' => env('STEADFAST_SECRET_KEY'),
    ],
    'pathao' => [
        'client_id' => env('PATHAO_CLIENT_ID'),
        'client_secret' => env('PATHAO_CLIENT_SECRET'),
        'username' => env('PATHAO_USER'),
        'password' => env('PATHAO_PASSWORD'),
    ],
    'redx' => [
        'phone' => env('REDX_PHONE'),
        'password' => env('REDX_PASSWORD'),
        'token' => env('REDX_TOKEN'),
    ],
    'carrybee' => [
        'phone' => env('CARRYBEE_PHONE'),
        'password' => env('CARRYBEE_PASSWORD'),
        'api_key' => env('CARRYBEE_API_KEY'),
    ],
    'paperfly' => [
        'user' => env('PAPERFLY_USER'),
        'password' => env('PAPERFLY_PASSWORD'),
        'api_key' => env('PAPERFLY_API_KEY'),
    ],
    'parceldex' => [
        'user' => env('PARCELDEX_USER'),
        'password' => env('PARCELDEX_PASSWORD'),
        'api_key' => env('PARCELDEX_API_KEY'),
    ],
];

