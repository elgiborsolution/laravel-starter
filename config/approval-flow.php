<?php

// Overrides only; every other key comes from the package default (mergeConfigFrom).
// Full reference: vendor/e-solution/laravel-approval-flow/config/approval-flow.php
return [
    // laravel-inventory documents keep their approval state in `approval_status`
    // (checked by `php artisan inventory:approval:validate`). Package default: 'status_txt'.
    'default_status_field' => 'approval_status',
];
