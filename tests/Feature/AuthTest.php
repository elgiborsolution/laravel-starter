<?php

namespace Tests\Feature;

use ElgiborSolution\Authentication\Models\MenuItem;
use ESolution\Laravel2FA\Models\TwoFASetting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthTest extends TestCase
{
    public static function adminRoutes(): array
    {
        return [
            'auth roles' => ['GET', 'api/user/password-status/00000000-0000-0000-0000-000000000000', 'System.Users.View', [200, 404]],
            'accounting accounts' => ['GET', 'api/accounting/accounts', 'Accounting.Accounts.View', [200]],
            'approval workflows' => ['GET', 'api/approval-admin/workflows', 'Approval.Workflows.View', [200]],
            'form-builder data sources' => ['GET', 'api/data-source', 'FormBuilder.DataSources.View', [200]],
            'report-builder sources' => ['GET', 'api/advanced-reports/sources', 'Reports.Sources.View', [200]],
            'whatsapp templates' => ['GET', 'whatsapp/templates', 'WhatsApp.Templates.View', [200]],
            'auth menus' => ['GET', 'api/menus', 'System.Menus.View', [200]],
            'documents branding' => ['GET', 'api/documents/branding', 'Documents.Brandings.View', [200, 404]], // 404: no branding row yet
        ];
    }

    #[DataProvider('adminRoutes')]
    public function test_admin_route_needs_permission(string $method, string $uri, string $perm, array $ok): void
    {
        $this->json($method, $uri)->assertStatus(401);

        $this->as($this->userWith(['System.Users.Edit']), $method, $uri)->assertStatus(403);

        $res = $this->as($this->userWith([$perm]), $method, $uri);
        $this->assertContains($res->status(), $ok, $uri.' => '.$res->status().' '.substr($res->getContent(), 0, 500));
    }

    public function test_login_issues_real_passport_token_usable_as_bearer(): void
    {
        $user = $this->userWith([], ['password' => bcrypt('secret-pass')]);

        $res = $this->postJson('api/login', ['email' => $user->email, 'password' => 'secret-pass'])->assertOk();
        $token = $res->json('token') ?? $res->json('data.token') ?? $res->json('access_token');
        $this->assertIsString($token, $res->getContent());

        $this->app['auth']->forgetGuards();
        $this->getJson('api/me', ['Authorization' => "Bearer $token"])->assertOk()->assertJsonFragment(['email' => $user->email]);
        $this->assertDatabaseHas('oauth_access_tokens', ['user_id' => $user->id, 'revoked' => false]);
    }

    public function test_two_factor_email_challenge_then_token(): void
    {
        config(['2fa.hash_codes' => true]);
        $user = $this->userWith(['Accounting.Accounts.View'], ['password' => bcrypt('secret-pass')]);
        TwoFASetting::create(['user_id' => (string) $user->id, 'enabled' => true, 'method' => 'self']);

        $res = $this->postJson('api/login', ['email' => $user->email, 'password' => 'secret-pass'])->assertOk();
        $res->assertJson(['two_factor_required' => true, 'method' => 'self', 'channel' => 'email']);
        $this->assertNull($res->json('token'));
        $challenge = $res->json('challenge');

        // laravel-2fa sends via Mail::raw (a no-op under Mail::fake), so use the real `array` transport.
        $msgs = app('mail.manager')->mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $msgs);
        $sent = $msgs[0]->getOriginalMessage();
        $this->assertSame($user->email, $sent->getTo()[0]->getAddress());
        preg_match('/\b(\d{6})\b/', $sent->getTextBody() ?? '', $mm);
        $code = $mm[1] ?? null;
        $this->assertNotNull($code, 'no 6-digit code found in 2FA mail');

        $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => '000000'.($code === '000000' ? '1' : '')])->assertStatus(401);
        $ok = $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => $code])->assertOk();
        $token = $ok->json('token') ?? $ok->json('data.token');
        $this->assertIsString($token);

        $this->app['auth']->forgetGuards();
        $this->getJson('api/accounting/accounts', ['Authorization' => "Bearer $token", 'Accept' => 'application/json'])->assertOk();
        // single use
        $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => $code])->assertStatus(401);
    }

    private function lastMailedCode(): ?string
    {
        $msgs = app('mail.manager')->mailer()->getSymfonyTransport()->messages();
        $last = $msgs[count($msgs) - 1] ?? null;
        preg_match('/\b(\d{6})\b/', $last?->getOriginalMessage()->getTextBody() ?? '', $mm);

        return $mm[1] ?? null;
    }

    public function test_two_factor_lockout_persists_across_logins(): void
    {
        $user = $this->userWith([], ['password' => bcrypt('secret-pass')]);
        TwoFASetting::create(['user_id' => (string) $user->id, 'enabled' => true, 'method' => 'self']);
        $login = fn () => $this->postJson('api/login', ['email' => $user->email, 'password' => 'secret-pass']);

        $challenge = $login()->assertOk()->json('challenge');
        $code = $this->lastMailedCode();
        $wrong = $code === '111111' ? '222222' : '111111';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('api/login/two-factor', ['challenge' => $challenge, 'code' => $wrong])->assertStatus(401);
        }
        $this->assertNotNull(TwoFASetting::where('user_id', (string) $user->id)->value('locked_until'), 'user not locked after 5 wrong codes');

        // New login (past resend cooldown + login throttle, inside the 15-min lock): correct fresh code must still fail.
        $this->travel(2)->minutes();
        $res = $login();
        if ($res->status() === 200 && $res->json('challenge')) {
            $fresh = $this->lastMailedCode();
            $this->postJson('api/login/two-factor', ['challenge' => $res->json('challenge'), 'code' => $fresh])->assertStatus(401);
        } else {
            $this->assertContains($res->status(), [401, 403, 423, 429], $res->getContent());
        }
        $this->assertDatabaseMissing('oauth_access_tokens', ['user_id' => $user->id]);

        // After the lock expires a fresh code works again.
        $this->travel(20)->minutes();
        $res = $login()->assertOk();
        $this->postJson('api/login/two-factor', ['challenge' => $res->json('challenge'), 'code' => $this->lastMailedCode()])->assertOk();
    }

    public function test_menu_sync_stores_config_items_and_tree_follows_permissions(): void
    {
        $this->assertSame(0, Artisan::call('authentication:sync-menu'), Artisan::output());
        $this->assertTrue(MenuItem::whereNull('tenant_id')->where('key', 'settings.roles')->exists());

        $this->as($this->userWith(['System.Roles.Edit']), 'GET', 'api/me/menu')->assertOk()
            ->assertJsonFragment(['key' => 'settings.roles'])
            ->assertJsonMissing(['key' => 'settings.menus']);
        $this->as($this->userWith(), 'GET', 'api/me/menu')->assertOk()->assertJsonMissing(['key' => 'settings']);
    }
}
