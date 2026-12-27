<?php

namespace Tests\Feature;

use ElgiborSolution\Attachments\AttachmentManager;
use ElgiborSolution\Attachments\Models\Attachment;
use ElgiborSolution\Attachments\Testing\AttachmentsFake;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Tests\Models\Order;
use Tests\TestCase;

/** laravel-attachments wiring: private `attachments` disk + the `attachments.view` Gate in AppServiceProvider. */
class AttachmentsTest extends TestCase
{
    public function test_upload_then_download_needs_signature_same_tenant_and_the_gate(): void
    {
        $files = AttachmentsFake::fake();
        // What an app adds per model: the upload API target and who may upload to it (here: anyone allowed in).
        config(['attachments.attachables' => ['order' => Order::class]]);
        Gate::define('attachments.create', fn ($user, Order $order, string $collection) => $collection === 'invoices');

        $order = Order::create(['invoice_no' => 'INV-1', 'amount' => '100.00', 'tenant_id' => '1']);
        $upload = fn ($user) => $this->upload($user, $order);

        $upload($this->userWith())->assertForbidden();                                         // no Attachments.Files.Create
        $upload($this->userWith(['Attachments.Files.Create'], ['tenant_id' => '2']))->assertNotFound(); // other tenant's order
        $owner = $this->userWith(['Attachments.Files.Create']);
        $res = $upload($owner)->assertCreated();

        $attachment = Attachment::findOrFail($res->json('id') ?? $res->json('data.id'));
        $this->assertSame(['1', 'attachments', (string) $owner->id], [$attachment->tenant_id, $attachment->disk, $attachment->uploaded_by]);
        $files->assertStored('invoices');
        $url = app(AttachmentManager::class)->temporaryUrl($attachment);

        $this->as($this->userWith(), 'GET', $url)->assertForbidden();                         // same tenant, the Gate denies
        $this->as($this->userWith([], ['tenant_id' => '2']), 'GET', $url)->assertNotFound(); // other tenant
        $this->as($owner, 'GET', $url.'0')->assertForbidden();                                // tampered signature
        $files->assertNothingDownloaded();

        $this->as($owner, 'GET', $url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $files->assertDownloaded($attachment);
    }

    public function test_attachments_disk_is_private(): void
    {
        $this->assertNull(AttachmentManager::publicDiskProblem(config('attachments.disk')));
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
