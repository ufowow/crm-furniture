<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tariffs of the service (spec §10)
    |--------------------------------------------------------------------------
    |
    | The limits are a table, not conditions in the code: LimitService reads
    | them by the tariff key of the workspace (`tenants.plan`). A null limit
    | means «without a limit».
    |
    */

    'default' => 'starter',

    'plans' => [
        'starter' => [
            'name' => 'Старт',
            'price' => 'бесплатно',
            'max_users' => 1,
            'max_orders_per_month' => 20,
            'allow_custom_roles' => false,
        ],
        'workshop' => [
            'name' => 'Мастерская',
            'price' => '990 ₽ в месяц',
            'max_users' => 3,
            'max_orders_per_month' => null,
            'allow_custom_roles' => false,
        ],
        'ceh' => [
            'name' => 'Цех',
            'price' => '1990 ₽ в месяц',
            'max_users' => 10,
            'max_orders_per_month' => null,
            'allow_custom_roles' => true,
        ],
    ],
];
