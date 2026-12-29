<?php

namespace Tests\Feature;

use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Facades\Inventory;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Services\PostingEngine;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Models\JournalEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * inventory 4.3 (6dp bcmath) -> accounting 3.1 (rounds each line to 2dp, then requires debit == credit).
 * A payload whose lines are derived from each other (supplier return gain/loss = refund - book cost) can
 * round to an unbalanced journal: inventory commits, the journal never posts, accounting_error is set and
 * inventory:accounting:sync fails the same way forever.
 */
class RoundingBridgeTest extends TestCase
{
    private array $m;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccountingSeeder::class);
        $now = ['created_at' => now(), 'updated_at' => now()];
        $wh = DB::table('inv_organizations')->insertGetId(['type' => 'warehouse', 'code' => 'WH-R', 'name' => 'R'] + $now);
        $cat = DB::table('inv_item_categories')->insertGetId(['code' => 'RND', 'name' => 'Rnd'] + $now);
        $pcs = DB::table('inv_uoms')->insertGetId(['code' => 'PCS', 'name' => 'Pcs'] + $now);
        $item = DB::table('inv_items')->insertGetId(['sku' => 'RND-AVG', 'name' => 'RND-AVG', 'item_type' => 'stock', 'item_category_id' => $cat,
            'base_uom_id' => $pcs, 'is_active' => true, 'costing_method' => 'moving_average'] + $now);

        // Host-verified PURCHASE_RETURN gain/loss keys, as docs/ACCOUNTING_BRIDGE.md prescribes. accounting 5: the lines
        // name an account role (no account_id), journalByMapping() books the role's account.
        $service = DB::table('acc_services')->where('service_code', 'PURCHASE_RETURN')->value('id');
        foreach ([['purchase_return_gain_k', 'K', 'pendapatan_lain_lain'], ['purchase_return_loss_d', 'D', 'penyesuaian_persediaan']] as [$key, $pos, $role]) {
            DB::table('acc_service_accounts')->updateOrInsert(['mapping_key' => $key], ['id' => (string) Str::uuid(), 'service_id' => $service,
                'mapping_name' => $key, 'position' => $pos, 'account_id' => null, 'role_key' => $role,
                'is_dynamic' => false, 'is_required' => false] + $now);
        }
        config([
            'inventory.accounting.enabled' => true,
            'inventory.accounting.document_mapping_keys.supplier_return' => [
                'payable_debit' => 'purchase_return_ap_d', 'inventory_credit' => 'purchase_return_inventory_k',
                'gain_credit' => 'purchase_return_gain_k', 'loss_debit' => 'purchase_return_loss_d',
            ],
            'inventory.accounting.document_mapping_keys.negative_adjustment' => [
                'loss_debit' => 'stock_adjustment_minus_loss_d', 'inventory_credit' => 'stock_adjustment_minus_inventory_k',
            ],
        ]);
        foreach ([AccountingBridge::class, PostingEngine::class, InventoryManager::class] as $c) {
            app()->forgetInstance($c);
        }
        Facade::clearResolvedInstance('inventory.manager');
        $this->actingAs($this->userWith([]));
        $this->m = compact('wh', 'pcs', 'item');
    }

    private function receive(string $ref, int $qty, string $total): void
    {
        $doc = Inventory::post(new DocumentData(type: 'purchase_receipt', organizationId: $this->m['wh'], trxDate: now()->toDateString(), externalId: $ref,
            lines: [new LineData($this->m['item'], $this->m['pcs'], $this->m['wh'], $qty, totalCost: $total)],
            additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => $total]]))->refresh();
        $this->assertNull($doc->accounting_error, (string) $doc->accounting_error);
    }

    private function assertPostedBalanced($doc, string $expectedDebit): void
    {
        $doc->refresh();
        $this->assertSame('posted', $doc->status->value);
        $this->assertNull($doc->accounting_error, "journal not posted: {$doc->accounting_error}");
        $j = JournalEntry::where('source_type', $doc->getMorphClass())->where('source_id', (string) $doc->id)->sole();
        $s = DB::table('acc_journal_entry_details')->where('journal_entry_id', $j->id)->selectRaw('SUM(debit) d, SUM(credit) c')->first();
        $this->assertSame(0, bccomp((string) $s->d, (string) $s->c, 2), "unbalanced: {$s->d} vs {$s->c}");
        $this->assertSame(0, bccomp((string) $s->d, $expectedDebit, 2), "journal total {$s->d}");
    }

    private function supplierReturn(string $ref, int $qty, float|string $price, float|string $discount = 0)
    {
        return Inventory::post(new DocumentData(type: 'supplier_return', organizationId: $this->m['wh'], trxDate: now()->toDateString(), externalId: $ref,
            lines: [new LineData($this->m['item'], $this->m['pcs'], $this->m['wh'], $qty, transactionPrice: $price, discountPerUnit: $discount)]));
    }

    /** avg 20001.01/2 = 10000.505; refund 12000 -> AP D 12000.00 vs inventory K 10000.51 + gain K 1999.50 = 12000.01 */
    public function test_supplier_return_gain_at_half_cent_average_cost_posts_balanced(): void
    {
        $this->receive('GR-R1', 2, '20001.01');
        $this->assertPostedBalanced($this->supplierReturn('SR-R1', 1, 12000), '12000.00');
    }

    /** control: avg 10000.505, refund 9000 -> D 9000.00 + loss 1000.51 = K 10000.51 (half-cents carry the same way) */
    public function test_supplier_return_loss_at_half_cent_average_cost_posts_balanced(): void
    {
        $this->receive('GR-R2', 2, '20001.01');
        $this->assertPostedBalanced($this->supplierReturn('SR-R2', 1, 9000), '10000.51');
    }

    /** invoice-level discount allocated per unit: net 7100 - 99.996 = 7000.004; book 20000/3 = 6666.666667 */
    public function test_supplier_return_with_allocated_discount_posts_balanced(): void
    {
        $this->receive('GR-R3', 3, '20000.00');
        // D AP 7000.004 -> 7000.00 vs K inventory 6666.67 + gain 333.337333 -> 333.34 = 7000.01
        $this->assertPostedBalanced($this->supplierReturn('SR-R3', 1, 7100, '99.996'), '7000.00');
    }

    /** control: one line per side derives from the same 6dp total -> always rounds identically */
    public function test_negative_adjustment_at_half_cent_average_cost_posts_balanced(): void
    {
        $this->receive('GR-R4', 2, '20001.01');
        $doc = Inventory::post(new DocumentData(type: 'negative_adjustment', organizationId: $this->m['wh'], trxDate: now()->toDateString(), externalId: 'ADJ-R4',
            lines: [new LineData($this->m['item'], $this->m['pcs'], $this->m['wh'], 1)]));
        $this->assertPostedBalanced($doc, '10000.51');
    }

    /** control: receipt 3 x 3333.335 = 10000.005 with the caller's AP carrying the same 6dp total */
    public function test_receipt_with_fractional_unit_costs_posts_balanced(): void
    {
        $doc = Inventory::post(new DocumentData(type: 'purchase_receipt', organizationId: $this->m['wh'], trxDate: now()->toDateString(), externalId: 'GR-R5',
            lines: array_fill(0, 3, new LineData($this->m['item'], $this->m['pcs'], $this->m['wh'], 1, unitCost: '3333.335')),
            additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => '10000.005']]));
        $this->assertPostedBalanced($doc, '10000.01');
    }
}
