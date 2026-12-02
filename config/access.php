<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tab Permission Catalog
    |--------------------------------------------------------------------------
    |
    | Single source of truth for the tab permissions exposed by the API and
    | seeded into the role/permission tables. Each entry maps to a
    | "{key}.view" permission on the "api" guard.
    |
    */
    'catalog' => [
        'main_menu' => [
            ['key' => 'dashboard', 'label' => 'Dashboard'],
            ['key' => 'inventory', 'label' => 'Inventory'],
            ['key' => 'transactions', 'label' => 'Transactions'],
        ],
        'administration' => [
            ['key' => 'api_client', 'label' => 'API / FTP Client'],
            ['key' => 'imports', 'label' => 'CSV Import'],
            ['key' => 'markup', 'label' => 'Customer Markup'],
            ['key' => 'users', 'label' => 'User Management'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Default Customer Tabs
    |--------------------------------------------------------------------------
    |
    | Tabs granted to the "user" and "manager" roles. Administration tabs are
    | only granted explicitly by a Super Admin.
    |
    */
    'customer_defaults' => [
        'inventory',
        'transactions',
        'imports',
    ],

];
