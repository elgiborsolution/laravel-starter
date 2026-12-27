<?php

// Overrides only; every other key comes from the package default (mergeConfigFrom).
// Full reference: vendor/elgibor-solution/laravel-attachments/config/attachments.php
return [
    // Private disk from config/filesystems.php (the package refuses `public` and public-visibility disks).
    'disk' => env('ATTACHMENTS_DISK', 'attachments'),
];
