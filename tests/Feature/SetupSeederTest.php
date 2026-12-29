<?php

namespace Tests\Feature;

use App\Models\User;
use ElgiborSolution\Authentication\Models\MenuItem;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use Tests\TestCase;

/** DatabaseSeeder (run by `composer setup` / `php artisan app:setup`): permissions, menu, Administrator role, admin user. */
class SetupSeederTest extends TestCase
{
    private const ENV = ['ADMIN_EMAIL' => 'admin@example.test', 'ADMIN_PASSWORD' => 'first-password-123'];

    protected function tearDown(): void
    {
        foreach (array_keys(self::ENV) as $k) {
            unset($_SERVER[$k], $_ENV[$k]);
        }
        parent::tearDown();
    }

    public function test_seeder_is_idempotent_and_admin_can_use_package_routes(): void
    {
        $_SERVER = self::ENV + $_SERVER;
        $this->seed();
        $permissions = Permission::count();
        $this->assertGreaterThan(50, $permissions, 'package permissions were not synced');
        $this->assertContains('Accounting.Journals.Reverse', Permission::pluck('name')->all());
        $this->assertTrue(MenuItem::whereNull('tenant_id')->where('key', 'settings.roles')->exists(), 'config menu was not synced');

        // Re-run with a different password: nothing duplicated, password untouched.
        $_SERVER['ADMIN_PASSWORD'] = 'second-password-456';
        $this->seed();
        $this->assertSame($permissions, Permission::count());
        $this->assertSame(1, Role::where('role_name', 'Administrator')->count());
        $admin = User::where('email', 'admin@example.test')->sole();
        $this->assertSame($permissions, $admin->role->permissions()->count());

        $token = $this->postJson('api/login', ['email' => 'admin@example.test', 'password' => 'first-password-123'])->assertOk()->json('token');
        $this->assertIsString($token);
        $this->app['auth']->forgetGuards();
        $this->getJson('api/accounting/accounts', ['Authorization' => "Bearer $token"])->assertOk();
    }

    public function test_seeder_skips_admin_without_env_and_rejects_short_password(): void
    {
        $_SERVER['ADMIN_EMAIL'] = $_SERVER['ADMIN_PASSWORD'] = ''; // shadow any local .env values
        $this->seed();
        $this->assertSame(0, User::count());

        $_SERVER['ADMIN_EMAIL'] = 'admin@example.test';
        $_SERVER['ADMIN_PASSWORD'] = 'short';
        $this->expectExceptionMessage('at least 12 characters');
        $this->seed();
    }

    public function test_app_setup_installs_the_accounting_template_and_the_doctor_passes(): void
    {
        $_SERVER['ADMIN_EMAIL'] = $_SERVER['ADMIN_PASSWORD'] = '';
        // accounting:install publishes config/accounting.php once; keep the repo free of it.
        $published = config_path('accounting.php');
        $existed = file_exists($published);
        try {
            $this->artisan('app:setup')->assertExitCode(0);
            $this->artisan('app:setup')->assertExitCode(0); // idempotent re-run
        } finally {
            if (! $existed && file_exists($published)) {
                unlink($published);
            }
        }

        $this->assertSame([], app(AccountRoleService::class)->missingRequired());
        $this->assertSame(1, \DB::table('acc_services')->where('service_code', 'STOCK_TRANSFER')->count());
        $this->artisan('accounting:doctor')->assertExitCode(0);
    }

    public function test_app_setup_in_production_refuses_to_generate_app_key_or_passport_keys(): void
    {
        $this->app['env'] = 'production';
        $this->app->useStoragePath(sys_get_temp_dir().'/app-setup-'.getmypid()); // no oauth-*.key files here

        config(['app.key' => null]);
        $this->artisan('app:setup')->expectsOutputToContain('APP_KEY is not set')->assertExitCode(1);

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'passport.private_key' => null, 'passport.public_key' => null]);
        $this->artisan('app:setup')->expectsOutputToContain('Passport keys missing')->assertExitCode(1);
        $this->assertFileDoesNotExist(storage_path('oauth-private.key'));
    }
}
