<?php

// Overrides only; every other key comes from the package default (mergeConfigFrom).
// Full reference: vendor/elgibor-solution/laravel-authentication/config/authentication.php
return [
    // The app's navigation (laravel-authentication menu). Packages add theirs through their own `menu` config key.
    // `php artisan authentication:sync-menu` (run by db:seed / app:setup) stores the items; GET api/me/menu returns
    // each user the items their role's permissions allow. A hidden item is not authorization: guard every route.
    'menu' => [
        ['key' => 'settings', 'label' => 'Settings', 'icon' => 'settings', 'order' => 900],
        ['key' => 'settings.roles', 'label' => 'Roles', 'parent' => 'settings', 'url' => '/settings/roles',
            'permission' => 'System.Roles.Edit'],
        ['key' => 'settings.menus', 'label' => 'Menus', 'parent' => 'settings', 'url' => '/settings/menus',
            'permission' => ['System.Menus.View', 'System.Menus.Edit', 'System.Menus.Manage']],
    ],
];
