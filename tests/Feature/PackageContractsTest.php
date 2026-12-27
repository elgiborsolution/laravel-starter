<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Cross-package contracts of the Phase B majors that the app relies on (envelope, tenancy, install commands). */
class PackageContractsTest extends TestCase
{
    public function test_every_package_has_its_install_command(): void
    {
        $commands = Artisan::all();
        foreach (['2fa', 'accounting', 'approval', 'authentication', 'botpress', 'chatwoot', 'database-encryption',
            'gosend', 'laravel-email', 'datasources', 'inventory', 'loki', 'bca', 'bni', 'bri', 'advanced-reports',
            'whatsapp', 'attachments', 'documents'] as $name) {
            $this->assertArrayHasKey("$name:install", $commands);
        }
    }

    public function test_response_envelope_is_opt_in(): void
    {
        $user = $this->userWith(['Approval.Workflows.View']);

        $this->assertFalse(config('elgibor.responses.envelope')); // ELGIBOR_RESPONSE_ENVELOPE, default off
        $this->as($user, 'GET', 'api/approval-admin/workflows')->assertOk()->assertJsonMissingPath('status');

        config(['elgibor.responses.envelope' => true]);
        $this->as($user, 'GET', 'api/approval-admin/workflows')->assertOk()
            ->assertJsonPath('status', 200)->assertJsonStructure(['status', 'message', 'data']);
        $this->as($this->userWith(), 'GET', 'api/approval-admin/workflows')->assertForbidden()
            ->assertJsonPath('status', 403)->assertJsonStructure(['status', 'message']);
    }

    public function test_package_routes_reject_a_tenant_the_user_does_not_belong_to(): void
    {
        $user = $this->userWith(['Approval.Workflows.View']); // users.tenant_id = '1'
        $headers = $this->bearer($user);

        $this->getJson('api/approval-admin/workflows', $headers + ['X-Tenant' => '1'])->assertOk();
        $this->app['auth']->forgetGuards();
        // No elgibor.tenant-access Gate defined: the user's tenant_id (ELGIBOR_TENANT_USER_ATTRIBUTE) must match.
        $this->getJson('api/approval-admin/workflows', $headers + ['X-Tenant' => '2'])->assertForbidden();
    }
}
