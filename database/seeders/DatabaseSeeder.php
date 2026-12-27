<?php

namespace Database\Seeders;

use App\Models\User;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

class DatabaseSeeder extends Seeder
{
    /**
     * Idempotent: safe to run after every deploy / package upgrade.
     * 1. Create every package permission (Module.Resource.Action) and store the config menu items
     *    (authentication.menu + every package's `menu` key) via laravel-authentication.
     * 2. "Administrator" role holding all permissions.
     * 3. Admin user from ADMIN_EMAIL / ADMIN_PASSWORD (skipped when unset; password never overwritten).
     */
    public function run(): void
    {
        if (Artisan::call('authentication:sync-permissions') !== 0) {
            throw new RuntimeException('authentication:sync-permissions failed: '.Artisan::output());
        }
        $this->command?->info(trim(Artisan::output()));
        if (Artisan::call('authentication:sync-menu') !== 0) {
            throw new RuntimeException('authentication:sync-menu failed: '.Artisan::output());
        }
        $this->command?->info(trim(Artisan::output()));

        $role = Role::firstOrCreate(
            ['role_name' => 'Administrator'],
            ['role_description' => 'All permissions', 'is_active' => true, 'can_delete' => false],
        );
        $role->permissions()->sync(Permission::pluck('id'));

        // Read from .env at seed time (not via config) so the password never sits in cached config.
        $email = env('ADMIN_EMAIL');
        $password = env('ADMIN_PASSWORD');
        if (! $email || ! $password) {
            $this->command?->warn('ADMIN_EMAIL / ADMIN_PASSWORD not set: no admin user created.');

            return;
        }
        if (strlen($password) < 12) {
            throw new RuntimeException('ADMIN_PASSWORD must be at least 12 characters.');
        }

        $user = User::firstOrCreate(
            ['email' => $email],
            ['name' => env('ADMIN_NAME', 'Administrator'), 'password' => $password, 'roles_id' => $role->id],
        );
        $this->command?->info("Admin user: {$user->email} (role Administrator)");
    }
}
