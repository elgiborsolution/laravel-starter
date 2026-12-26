<?php

// Overrides only; every other key comes from the package default (mergeConfigFrom).
// Full reference: vendor/e-solution/laravel-approval-flow/config/approval-flow.php
return [
    // Global: EloquentStateDriver writes the approval state to this column on EVERY approvable model,
    // so each approvable table (inventory documents and your own) needs an `approval_status` column.
    // Inventory requires this name (`php artisan inventory:approval:validate`). Package default: 'status_txt'.
    'default_status_field' => 'approval_status',
];
