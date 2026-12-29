<?php

namespace Tests;

use App\Models\User;
use ElgiborSolution\Authentication\Models\Permission;
use ElgiborSolution\Authentication\Models\Role;
use ESolution\LaravelAccounting\Services\AccountRoleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** @var array{private:string, public:string}|null Passport RSA pair, generated once per test process. */
    private static ?array $passportKeys = null;

    public function createApplication()
    {
        $app = parent::createApplication();
        // Test-only host tables (encrypted columns, report data source) next to the app + package migrations.
        $app->make('migrator')->path(base_path('tests/database/migrations'));

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test reaches a real provider: use the package fakes (BniFake, WhatsAppFake, ...) or Http::fake().
        Http::preventStrayRequests();

        // Throwaway Passport keys: never read from storage/ or .env, never committed.
        if (! self::$passportKeys) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $private);
            self::$passportKeys = ['private' => $private, 'public' => openssl_pkey_get_details($key)['key']];
        }
        config(['passport.private_key' => self::$passportKeys['private'], 'passport.public_key' => self::$passportKeys['public']]);

        // Real Passport personal access client (DB row), not Passport::actingAs().
        app(ClientRepository::class)->createPersonalAccessGrantClient('tests', 'users');
    }

    /** Account id mapped to a laravel-accounting 5 account role (`kas`, `persediaan`, ...; docs/coa.md of the package). */
    protected function roleAccount(string $role): string
    {
        return app(AccountRoleService::class)->resolveOrFail($role);
    }

    protected function driver(): string
    {
        return \DB::connection()->getDriverName();
    }

    /** User whose role holds exactly $permissions (synced via the auth package's command). */
    protected function userWith(array $permissions = [], array $attrs = []): User
    {
        if ($permissions) {
            $this->assertSame(0, Artisan::call('authentication:sync-permissions', ['names' => $permissions]), Artisan::output());
        }
        $role = Role::create(['role_name' => 'r-'.Str::random(6), 'is_active' => true]);
        $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));

        return User::factory()->create($attrs + ['roles_id' => $role->id, 'tenant_id' => '1']);
    }

    /** Bearer headers from a real Passport personal access token. */
    protected function bearer(User $user): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken('t')->accessToken, 'Accept' => 'application/json'];
    }

    /** Request as $user via a real token; forget cached guard user between calls. */
    protected function as(User $user, string $method, string $uri, array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, $uri, $data, $this->bearer($user));
    }
}
