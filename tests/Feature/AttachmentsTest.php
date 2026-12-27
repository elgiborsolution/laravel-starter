<?php

namespace Tests\Feature;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Testing\AttachmentsFake;
use ElgiborSolution\Support\Tenancy\TenantResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Tests\Models\Order;
use Tests\Policies\OrderPolicy;
use Tests\TestCase;

/** laravel-attachments wiring: private `attachments` disk + the `attachments.view` Gate in AppServiceProvider. */
class AttachmentsTest extends TestCase
{
    private AttachmentsFake $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->files = AttachmentsFake::fake();
        // What an app adds per model: a policy (downloads follow `view`), the upload API target, who may upload.
        Gate::policy(Order::class, OrderPolicy::class);
        config(['attachments.attachables' => ['order' => Order::class]]);
        Gate::define('attachments.create', fn ($user, Order $order, string $collection) => $collection === 'invoices');
    }

    public function test_upload_then_download_follows_the_record_policy(): void
    {
        $order = Order::create(['invoice_no' => 'INV-1', 'amount' => '100.00', 'tenant_id' => '1']);
        $upload = fn ($user) => $this->upload($user, $order);

        $upload($this->userWith())->assertForbidden();                                                  // no Attachments.Files.Create
        $upload($this->userWith(['Attachments.Files.Create'], ['tenant_id' => '2']))->assertNotFound(); // other tenant's order
        $uploader = $this->userWith(['Attachments.Files.Create']);                                      // may upload, may not view orders
        $res = $upload($uploader)->assertCreated();

        $attachment = Attachment::findOrFail($res->json('id') ?? $res->json('data.id'));
        $this->assertSame(['1', 'attachments'], [$attachment->tenant_id, $attachment->disk]);
        $this->files->assertStored('invoices');
        $url = app(AttachmentManager::class)->temporaryUrl($attachment);

        $this->as($uploader, 'GET', $url)->assertForbidden();                                 // uploading grants nothing
        $this->as($this->userWith(), 'GET', $url)->assertForbidden();                         // same tenant, no access to the order
        $viewer = $this->userWith(['Sales.Orders.View']);
        $this->as($this->userWith(['Sales.Orders.View'], ['tenant_id' => '2']), 'GET', $url)->assertNotFound(); // other tenant
        $this->as($viewer, 'GET', $url.'0')->assertForbidden();                               // tampered signature
        $this->files->assertNothingDownloaded();

        $this->as($viewer, 'GET', $url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->files->assertDownloaded($attachment);
    }

    public function test_gate_keeps_tenant_and_central_files_apart(): void
    {
        $tenantFile = $this->attachTo(Order::create(['invoice_no' => 'INV-1', 'amount' => '1.00', 'tenant_id' => '1']), '1');
        $centralFile = $this->attachTo(Order::create(['invoice_no' => 'INV-1', 'amount' => '1.00']), null);
        $this->assertNull($centralFile->tenant_id);

        $tenantUser = $this->userWith(['Sales.Orders.View']);
        $centralUser = $this->userWith(['Sales.Orders.View'], ['tenant_id' => null]);

        $this->assertTrue(Gate::forUser($tenantUser)->allows('attachments.view', $tenantFile));
        $this->assertFalse(Gate::forUser($tenantUser)->allows('attachments.view', $centralFile)); // no-tenant file, tenant user
        $this->assertFalse(Gate::forUser($centralUser)->allows('attachments.view', $tenantFile)); // tenant file, no-tenant user
    }

    public function test_attachments_disk_is_private_and_outside_public(): void
    {
        $disk = config('attachments.disk');
        $this->assertNull(AttachmentManager::publicDiskProblem($disk));
        $root = rtrim(config("filesystems.disks.$disk.root"), '/').'/';
        $this->assertStringStartsNotWith(rtrim(public_path(), '/').'/', $root);
        $this->assertStringStartsNotWith(rtrim(storage_path('app/public'), '/').'/', $root);
    }

    private function attachTo(Order $order, ?string $tenant): Attachment
    {
        return app(TenantResolver::class)->runAs($tenant, fn () => $order->attach(
            UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n"), 'invoices'));
    }

    private function upload($user, Order $order)
    {
        $this->app['auth']->forgetGuards();

        return $this->post('api/attachments', [
            'file' => UploadedFile::fake()->createWithContent('scan.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n"),
            'attachable_type' => 'order', 'attachable_id' => (string) $order->id, 'collection' => 'invoices',
        ], $this->bearer($user));
    }
}
