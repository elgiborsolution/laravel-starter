<?php

namespace Tests\Feature;

use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Facades\Inventory;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Services\PostingEngine;
use ESolution\Inventory\Services\TransferReversalService;
use ESolution\Inventory\Support\ApprovalPackageInspector;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Models\JournalEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Tests\TestCase;

class KitAccountingTest extends TestCase
{
    public function test_kit_issue_expands_components_and_posts_one_balanced_journal(): void
    {
        config(['inventory.accounting.enabled' => true]);
        foreach ([AccountingBridge::class, PostingEngine::class, InventoryManager::class] as $c) {
            app()->forgetInstance($c);
        }
        Facade::clearResolvedInstance('inventory.manager');
        $this->seed(AccountingSeeder::class);
        $this->actingAs($this->userWith([]));

        $now = ['created_at' => now(), 'updated_at' => now()];
        $wh = DB::table('inv_organizations')->insertGetId(['type' => 'warehouse', 'code' => 'WH-K', 'name' => 'WH'] + $now);
        $cat = DB::table('inv_item_categories')->insertGetId(['code' => 'GEN', 'name' => 'Gen'] + $now);
        $pcs = DB::table('inv_uoms')->insertGetId(['code' => 'PCS', 'name' => 'Pcs'] + $now);
        $item = fn ($sku, $type) => DB::table('inv_items')->insertGetId(['sku' => $sku, 'name' => $sku, 'item_type' => $type,
            'item_category_id' => $cat, 'base_uom_id' => $pcs, 'is_active' => true] + $now);
        [$a, $b, $kit] = [$item('CMP-A', 'stock'), $item('CMP-B', 'stock'), $item('KIT-1', 'kit')];

        // components in stock: A 10 @ 1000.10, B 10 @ 2500.00 (receipt journal: inventory / AP)
        Inventory::post(new DocumentData(type: 'purchase_receipt', organizationId: $wh, trxDate: now()->toDateString(), externalId: 'GR-K1',
            lines: [new LineData($a, $pcs, $wh, 10, unitCost: 1000.10), new LineData($b, $pcs, $wh, 10, unitCost: 2500.00)],
            additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => '35001.00']]));

        Inventory::defineKit($kit, [['item_id' => $a, 'qty' => 2, 'uom_id' => $pcs], ['item_id' => $b, 'qty' => 1, 'uom_id' => $pcs]]);
        $this->assertSame(5, Inventory::kitAvailability($kit, $wh));

        // issue 3 kits as a cash sale of 15000
        $doc = Inventory::post(new DocumentData(type: 'goods_issue', organizationId: $wh, trxDate: now()->toDateString(), externalId: 'GI-K1',
            lines: [new LineData($kit, $pcs, $wh, 3)], accountingServiceCode: 'SALES_CASH',
            additionalJournalLines: [['mapping_key' => 'sales_cash_cash_d', 'amount' => '15000.00'], ['mapping_key' => 'sales_cash_sales_k', 'amount' => '15000.00']],
        ))->refresh();

        $this->assertNull($doc->accounting_error, (string) $doc->accounting_error);
        $this->assertSame(2, Inventory::kitAvailability($kit, $wh));

        $journals = JournalEntry::where('source_type', $doc->getMorphClass())->where('source_id', (string) $doc->id)->where('is_reversal', false)->get();
        $this->assertCount(1, $journals, 'kit issue must post exactly one journal');
        $j = $journals->first();
        $this->assertSame((string) $j->id, (string) $doc->accounting_journal_id);
        $sums = DB::table('acc_journal_entry_details')->where('journal_entry_id', $j->id)->selectRaw('SUM(debit) d, SUM(credit) c')->first();
        $this->assertSame(0, bccomp((string) $sums->d, (string) $sums->c, 2), "unbalanced {$sums->d}/{$sums->c}");
        // COGS = 3 kits x (2 x 1000.10 + 1 x 2500.00) = 13500.60
        $cogs = DB::table('acc_journal_entry_details')->where('journal_entry_id', $j->id)
            ->where('account_id', $this->roleAccount('beban_pokok_penjualan'))->sum('debit');
        $this->assertSame(0, bccomp((string) $cogs, '13500.60', 2), "COGS $cogs");

        // shortcut: Inventory::syncAccounting() refuses to run inside RefreshDatabase's transaction, so retry idempotency is not exercised here.
    }

    // inventory 4.2: kit transfer with accounting is covered by TransferReversalBridgesTest.

    public function test_kit_transfer_without_accounting_moves_components_and_conserves_value(): void
    {
        // shortcut: approval-flow is installed in this host, which alone blocks transfer(); force the approval bridge off.
        app()->instance(ApprovalPackageInspector::class, new ApprovalPackageInspector(false));
        foreach ([ApprovalBridge::class, AccountingBridge::class, PostingEngine::class, InventoryManager::class, TransferReversalService::class] as $c) {
            app()->forgetInstance($c);
        }
        Facade::clearResolvedInstance('inventory.manager');
        $this->actingAs($this->userWith([]));
        $now = ['created_at' => now(), 'updated_at' => now()];
        $wh1 = DB::table('inv_organizations')->insertGetId(['type' => 'warehouse', 'code' => 'WH-S2', 'name' => 'Source'] + $now);
        $wh2 = DB::table('inv_organizations')->insertGetId(['type' => 'warehouse', 'code' => 'WH-T2', 'name' => 'Target'] + $now);
        $cat = DB::table('inv_item_categories')->insertGetId(['code' => 'GEN', 'name' => 'Gen'] + $now);
        $pcs = DB::table('inv_uoms')->insertGetId(['code' => 'PCS', 'name' => 'Pcs'] + $now);
        $item = fn ($sku, $type) => DB::table('inv_items')->insertGetId(['sku' => $sku, 'name' => $sku, 'item_type' => $type,
            'item_category_id' => $cat, 'base_uom_id' => $pcs, 'is_active' => true] + $now);
        [$a, $kit] = [$item('UA', 'stock'), $item('UKIT', 'kit')];
        Inventory::post(new DocumentData(type: 'purchase_receipt', organizationId: $wh1, trxDate: now()->toDateString(), externalId: 'GR-U1',
            lines: [new LineData($a, $pcs, $wh1, 10, unitCost: 10)]));
        Inventory::defineKit($kit, [['item_id' => $a, 'qty' => 2, 'uom_id' => $pcs]]);

        $doc = Inventory::transfer(new TransferData($wh1, $wh2, now()->toDateString(), 'TR-KIT-2', [new LineData($kit, $pcs, $wh1, 2)]));
        $this->assertSame(3, Inventory::kitAvailability($kit, $wh1));
        $this->assertSame(2, Inventory::kitAvailability($kit, $wh2));
        $led = DB::table('inv_stock_ledgers')->whereIn('document_line_id', DB::table('inv_document_lines')->where('document_id', $doc->id)->select('id'));
        $out = (string) (clone $led)->where('direction', 'out')->sum('amount');
        $in = (string) (clone $led)->where('direction', 'in')->sum('amount');
        $this->assertSame(0, bccomp($out, $in, 6), "out $out vs in $in");
        $this->assertSame(0, bccomp($out, '40', 2), "transfer value $out"); // 2 kits x 2 x 10
    }
}
