<?php

namespace Tests\Feature;

use ESolution\ApprovalFlow\Contracts\ApproverResolver;
use ESolution\ApprovalFlow\Models\ApprovalInstance;
use ESolution\ApprovalFlow\Models\ApprovalRule;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Enums\DocumentStatus;
use ESolution\Inventory\Facades\Inventory;
use Tests\Concerns\InventoryFixtures;
use Tests\TestCase;

class ApprovalInventoryTest extends TestCase
{
    use InventoryFixtures;

    public function test_inventory_receipt_needs_approval_from_another_user_and_status_is_written_back(): void
    {
        // Host-provided approver resolver: the package ships only a role resolver that expects User::roles().
        app()->bind('test.user-resolver', fn () => new class implements ApproverResolver {
            public function resolve(array $params, ?string $tenantId = null): array
            {
                return array_map(fn ($id) => ['type' => 'user', 'id' => (string) $id], $params['user_ids'] ?? []);
            }
        });
        config(['approval-flow.approver_resolvers.user' => 'test.user-resolver']);

        $m = $this->inventoryMasterData();
        $tenant = (string) $m['org']; // approval tenant == inventory organization_id
        $admin = $this->userWith(['Approval.Workflows.Create', 'Approval.Workflows.Publish', 'Approval.Rules.Create',
            'Approval.Settings.Edit', 'Approval.Requests.Create', 'Approval.Rules.Activate'], ['tenant_id' => $tenant]);
        $maker = $this->userWith(['Approval.Requests.Create'], ['tenant_id' => $tenant]);
        $checker = $this->userWith([], ['tenant_id' => $tenant]);

        $wf = $this->as($admin, 'POST', 'api/approval-admin/workflows', [
            'slug' => 'purchase_receipt', 'name' => 'GR approval', 'rejection_target' => 'draft',
            'steps' => [['name' => 'Manager', 'resolver_key' => 'user', 'resolver_params' => ['user_ids' => [$checker->id]], 'approval_type' => 'any']],
        ])->assertCreated()->json('data.id');
        $this->as($admin, 'POST', "api/approval-admin/workflows/$wf/publish")->assertOk();
        $rule = $this->as($admin, 'POST', 'api/approval-admin/rules', [
            'module' => 'purchase_receipt', 'slug' => 'gr-all', 'name' => 'GR', 'condition_type' => 'action',
            'conditions' => ['action' => 'create'], 'workflow_id' => $wf, 'priority' => 1,
        ])->assertCreated()->json('data.id');
        $this->as($admin, 'POST', "api/approval-admin/rules/$rule/activate")->assertOk();
        $this->as($admin, 'PUT', 'api/approval-admin/settings', ['key' => 'approval_flow', 'value' => 'regular'])->assertOk();

        $this->actingAs($maker);
        $doc = Inventory::post(new DocumentData(
            type: 'purchase_receipt', organizationId: $m['org'], trxDate: now()->toDateString(), externalId: 'GR-APR-1',
            lines: [new LineData($m['item'], $m['box'], $m['org'], 2, unitCost: 120)], tenantIdentity: $tenant,
        ));
        $this->assertSame(DocumentStatus::WAITING_APPROVAL, $doc->status);
        $this->assertSame('pending_approval', $doc->approval_status);

        $inst = ApprovalInstance::where('approvable_id', (string) $doc->id)->sole();
        $task = $inst->tasks()->sole();
        $this->assertSame((string) $checker->id, (string) $task->assignee_id);

        // HTTP submit of the same document must not create a second pending instance.
        $dup = $this->as($maker, 'POST', 'api/approval/submit', [
            'module' => 'purchase_receipt', 'approvable_type' => $doc->getMorphClass(), 'approvable_id' => (string) $doc->id,
        ]);
        $this->assertGreaterThanOrEqual(400, $dup->status(), $dup->getContent());
        $this->assertSame(1, ApprovalInstance::where('approvable_id', (string) $doc->id)->count());

        $this->as($maker, 'POST', "api/approval/{$inst->id}/approve", ['task_id' => $task->id])->assertForbidden();
        $this->as($checker, 'POST', "api/approval/{$inst->id}/approve", ['task_id' => $task->id, 'comment' => 'ok'])->assertOk();

        $doc->refresh();
        $this->assertSame('approved', $doc->approval_status);
        $this->assertSame(DocumentStatus::POSTED, $doc->status);
        $this->assertSame('approved', ApprovalInstance::find($inst->id)->state);
    }

    public function test_amount_threshold_rule_uses_exact_decimal_comparison(): void
    {
        app()->bind('test.user-resolver', fn () => new class implements ApproverResolver {
            public function resolve(array $params, ?string $tenantId = null): array
            {
                return array_map(fn ($id) => ['type' => 'user', 'id' => (string) $id], $params['user_ids'] ?? []);
            }
        });
        config(['approval-flow.approver_resolvers.user' => 'test.user-resolver']);
        $m = $this->inventoryMasterData();
        $tenant = (string) $m['org'];
        $admin = $this->userWith(['Approval.Workflows.Create', 'Approval.Workflows.Publish', 'Approval.Rules.Create',
            'Approval.Rules.Activate', 'Approval.Settings.Edit'], ['tenant_id' => $tenant]);
        $checker = $this->userWith([], ['tenant_id' => $tenant]);

        $wf = $this->as($admin, 'POST', 'api/approval-admin/workflows', [
            'slug' => 'purchase_receipt', 'name' => 'Big GR', 'rejection_target' => 'draft',
            'steps' => [['name' => 'CFO', 'resolver_key' => 'user', 'resolver_params' => ['user_ids' => [$checker->id]], 'approval_type' => 'any']],
        ])->assertCreated()->json('data.id');
        $this->as($admin, 'POST', "api/approval-admin/workflows/$wf/publish")->assertOk();
        $rule = $this->as($admin, 'POST', 'api/approval-admin/rules', [
            'module' => 'purchase_receipt', 'slug' => 'gr-over-100m', 'name' => 'GR > 100M', 'condition_type' => 'field',
            'conditions' => ['field' => 'amount', 'operator' => '>', 'value' => '100000000'], 'workflow_id' => $wf, 'priority' => 1,
        ])->assertCreated()->json('data.id');
        $this->as($admin, 'POST', "api/approval-admin/rules/$rule/activate")->assertOk();
        $this->as($admin, 'PUT', 'api/approval-admin/settings', ['key' => 'approval_flow', 'value' => 'regular'])->assertOk();

        $this->actingAs($this->userWith([], ['tenant_id' => $tenant]));
        $post = fn (string $ext, string $amount) => Inventory::post(new DocumentData(
            type: 'purchase_receipt', organizationId: $m['org'], trxDate: now()->toDateString(), externalId: $ext,
            lines: [new LineData($m['item'], $m['pcs'], $m['org'], 1, unitCost: 1)], tenantIdentity: $tenant,
            approvalData: ['amount' => $amount],
        ));

        $over = $post('GR-BIG-1', '100000000.01');
        $this->assertSame(DocumentStatus::WAITING_APPROVAL, $over->status, "'100000000.01' must match > '100000000'");
        $this->assertSame(1, ApprovalInstance::where('approvable_id', (string) $over->id)->count());

        $equal = $post('GR-BIG-2', '100000000.00');
        $this->assertSame(DocumentStatus::POSTED, $equal->status, "'100000000.00' must not match > '100000000'");
        $this->assertSame(0, ApprovalInstance::where('approvable_id', (string) $equal->id)->count());
    }
}
