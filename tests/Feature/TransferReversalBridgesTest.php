<?php

namespace Tests\Feature;

use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\Contracts\ApprovalBridge;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\DTO\ReversalRequest;
use ESolution\Inventory\DTO\TransferData;
use ESolution\Inventory\Facades\Inventory;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Services\PostingEngine;
use ESolution\Inventory\Services\TransferReversalService;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Models\JournalEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use Tests\TestCase;

/** inventory 4.2: transfers/reversals with laravel-accounting + approval-flow installed (no transfer workflow). */
class TransferReversalBridgesTest extends TestCase
{
    private array $m;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AccountingSeeder::class);
        $now = ['created_at' => now(), 'updated_at' => now()];
        $wh1 = DB::table('inv_organizations')->insertGetId(['type' => 'warehouse', 'code' => 'WH-A', 'name' => 'A'] + $now);
        $wh2 = DB::table('inv_organizations')->insertGetId(['type' => 'warehouse', 'code' => 'WH-B', 'name' => 'B'] + $now);
        $cat = DB::table('inv_item_categories')->insertGetId(['code' => 'GEN', 'name' => 'Gen'] + $now);
        $pcs = DB::table('inv_uoms')->insertGetId(['code' => 'PCS', 'name' => 'Pcs'] + $now);
        $item = fn ($sku, $type) => DB::table('inv_items')->insertGetId(['sku' => $sku, 'name' => $sku, 'item_type' => $type,
            'item_category_id' => $cat, 'base_uom_id' => $pcs, 'is_active' => true] + $now);
        [$a, $b, $kit] = [$item('RA', 'stock'), $item('RB', 'stock'), $item('RKIT', 'kit')];

        // Host setup per docs/TRANSFER_REVERSAL.md: STOCK_TRANSFER dynamic mapping keys + a second inventory account.
        $invCat = DB::table('acc_accounts')->where('code', '1201')->value('category_id');
        $branch = (string) Str::uuid();
        DB::table('acc_accounts')->insert(['id' => $branch, 'category_id' => $invCat, 'code' => '1210B', 'name' => 'Inventory - branch'] + $now);
        $service = DB::table('acc_services')->where('service_code', 'STOCK_TRANSFER')->value('id');
        $this->assertNotNull($service, 'accounting seeder has no STOCK_TRANSFER service');
        foreach ([['stock_transfer_inventory_d', 'D'], ['stock_transfer_inventory_k', 'K']] as [$key, $pos]) {
            DB::table('acc_service_accounts')->updateOrInsert(['mapping_key' => $key], ['id' => (string) Str::uuid(), 'service_id' => $service,
                'mapping_name' => $key, 'position' => $pos, 'account_id' => null, 'is_dynamic' => true] + $now);
        }
        config([
            'inventory.accounting.enabled' => true,
            'inventory.accounting.warehouse_inventory_accounts' => [$wh1 => (string) DB::table('acc_accounts')->where('code', '1201')->value('id'), $wh2 => $branch],
            'inventory.accounting.document_mapping_keys.warehouse_transfer' => ['inventory_debit' => 'stock_transfer_inventory_d', 'inventory_credit' => 'stock_transfer_inventory_k'],
        ]);
        foreach ([AccountingBridge::class, ApprovalBridge::class, PostingEngine::class, InventoryManager::class, TransferReversalService::class] as $c) {
            app()->forgetInstance($c);
        }
        Facade::clearResolvedInstance('inventory.manager');
        $this->actingAs($this->userWith([]));

        Inventory::post(new DocumentData(type: 'purchase_receipt', organizationId: $wh1, trxDate: now()->toDateString(), externalId: 'GR-TRB',
            lines: [new LineData($a, $pcs, $wh1, 10, unitCost: 1000.10), new LineData($b, $pcs, $wh1, 10, unitCost: 2500.00)],
            additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => '35001.00']]));
        Inventory::defineKit($kit, [['item_id' => $a, 'qty' => 2, 'uom_id' => $pcs], ['item_id' => $b, 'qty' => 1, 'uom_id' => $pcs]]);
        $this->m = compact('wh1', 'wh2', 'pcs', 'a', 'b', 'kit', 'branch');
    }

    private function journalsFor($doc)
    {
        return JournalEntry::where('source_type', $doc->getMorphClass())->where('source_id', (string) $doc->id)->get();
    }

    private function sums(string $journalId): object
    {
        return DB::table('acc_journal_entry_details')->where('journal_entry_id', $journalId)->selectRaw('SUM(debit) d, SUM(credit) c')->first();
    }

    public function test_kit_transfer_between_inventory_accounts_posts_one_balanced_journal(): void
    {
        $m = $this->m;
        $this->assertInstanceOf(\ESolution\Inventory\Bridges\ExternalApprovalBridge::class, app(ApprovalBridge::class), 'approval-flow bridge active');

        $doc = Inventory::transfer(new TransferData($m['wh1'], $m['wh2'], now()->toDateString(), 'TR-KIT-ACC', [new LineData($m['kit'], $m['pcs'], $m['wh1'], 3)]))->refresh();

        // approval-flow installed, no transfer workflow -> posts directly
        $this->assertSame('posted', $doc->status->value);
        $this->assertNull($doc->accounting_error, (string) $doc->accounting_error);
        $this->assertSame(3, Inventory::kitAvailability($m['kit'], $m['wh2']));

        $journals = $this->journalsFor($doc);
        $this->assertCount(1, $journals);
        $j = $journals->first();
        $this->assertSame((string) $j->id, (string) $doc->accounting_journal_id);
        $s = $this->sums($j->id);
        $this->assertSame(0, bccomp((string) $s->d, (string) $s->c, 2));
        $this->assertSame(0, bccomp((string) $s->d, '13500.60', 2), "transfer journal {$s->d}"); // 3 x (2x1000.10 + 2500)
        $d = DB::table('acc_journal_entry_details')->where('journal_entry_id', $j->id)->get();
        $this->assertSame(0, bccomp((string) $d->firstWhere('account_id', $m['branch'])->debit, '13500.60', 2), 'destination debited');
    }

    public function test_transfer_within_one_inventory_account_posts_no_journal(): void
    {
        $m = $this->m;
        config(['inventory.accounting.warehouse_inventory_accounts' => ['default' => (string) DB::table('acc_accounts')->where('code', '1201')->value('id')]]);
        $before = JournalEntry::count();

        $doc = Inventory::transfer(new TransferData($m['wh1'], $m['wh2'], now()->toDateString(), 'TR-SAME', [new LineData($m['kit'], $m['pcs'], $m['wh1'], 1)]))->refresh();

        $this->assertSame('posted', $doc->status->value);
        $this->assertNotNull($doc->accounting_synced_at);
        $this->assertNull($doc->accounting_journal_id);
        $this->assertSame($before, JournalEntry::count());
    }

    public function test_receipt_reversal_posts_reversal_journal_and_keeps_original_immutable(): void
    {
        $m = $this->m;
        $gr = Inventory::post(new DocumentData(type: 'purchase_receipt', organizationId: $m['wh1'], trxDate: now()->toDateString(), externalId: 'GR-REV',
            lines: [new LineData($m['a'], $m['pcs'], $m['wh1'], 5, unitCost: 100.10)],
            additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => '500.50']]))->refresh();
        $orig = $this->journalsFor($gr)->sole();
        $origDetails = DB::table('acc_journal_entry_details')->where('journal_entry_id', $orig->id)->orderBy('id')->get(['account_id', 'debit', 'credit'])->toJson();
        $origRow = DB::table('acc_journal_entries')->where('id', $orig->id)->first(['status', 'trx_date', 'is_reversal', 'source_id']);

        $rev = Inventory::reverse(new ReversalRequest($gr->id, 'Wrong supplier'))->refresh();

        $this->assertSame('posted', $rev->status->value);
        $this->assertSame('reversed', $gr->refresh()->status->value);
        $reversing = DB::table('acc_journal_entries')->where('is_reversal', true)->where('reversal_of_id', $orig->id)->sole();
        $this->assertSame((string) $reversing->id, (string) $rev->accounting_journal_id);

        // original untouched (except the accounting package's own reversed marker)
        $this->assertSame($origDetails, DB::table('acc_journal_entry_details')->where('journal_entry_id', $orig->id)->orderBy('id')->get(['account_id', 'debit', 'credit'])->toJson());
        $now = DB::table('acc_journal_entries')->where('id', $orig->id)->first(['status', 'trx_date', 'is_reversal', 'source_id']);
        $this->assertSame([$origRow->trx_date, $origRow->is_reversal, $origRow->source_id], [$now->trx_date, $now->is_reversal, $now->source_id]);

        // net zero per account across original + reversal
        $net = DB::table('acc_journal_entry_details')->whereIn('journal_entry_id', [$orig->id, $reversing->id])
            ->groupBy('account_id')->selectRaw('account_id, SUM(debit) - SUM(credit) n')->pluck('n');
        foreach ($net as $n) {
            $this->assertSame(0, bccomp((string) $n, '0', 2), "account not netted: $n");
        }
        $this->assertSame(1, DB::table('acc_journal_entries')->where('reversal_of_id', $orig->id)->count());
    }

    public function test_inter_account_transfer_with_pre_4_2_published_config_uses_documented_default_service(): void
    {
        $m = $this->m;
        // A config/inventory.php published before 4.2 has no service_code_map.warehouse_transfer (CHANGELOG: "default STOCK_TRANSFER").
        $map = config('inventory.accounting.service_code_map');
        unset($map['warehouse_transfer']);
        config(['inventory.accounting.service_code_map' => $map]);
        // re-run the provider's boot-time default merge, as a fresh boot with that config file would
        (fn () => $this->mergeNestedDefaults())->call(app()->getProvider(\ESolution\Inventory\InventoryServiceProvider::class));

        $doc = Inventory::transfer(new TransferData($m['wh1'], $m['wh2'], now()->toDateString(), 'TR-OLDCFG', [new LineData($m['a'], $m['pcs'], $m['wh1'], 1)]))->refresh();
        $this->assertCount(1, $this->journalsFor($doc));
    }

    public function test_batch_tracked_moving_average_transfer_between_inventory_accounts_posts_exact_value(): void
    {
        $m = $this->m;
        $now = ['created_at' => now(), 'updated_at' => now()];
        $cat = DB::table('inv_items')->where('id', $m['a'])->value('item_category_id');
        $avg = DB::table('inv_items')->insertGetId(['sku' => 'RAVGB', 'name' => 'RAVGB', 'item_type' => 'stock', 'item_category_id' => $cat,
            'base_uom_id' => $m['pcs'], 'is_active' => true, 'costing_method' => 'moving_average',
            'tracking' => json_encode(['batch_required_on_receipt' => true])] + $now);
        $bA = \ESolution\Inventory\Models\Batch::create(['item_id' => $avg, 'batch_no' => 'MA-A', 'expires_at' => now()->addYear()->toDateString()]);
        $bB = \ESolution\Inventory\Models\Batch::create(['item_id' => $avg, 'batch_no' => 'MA-B', 'expires_at' => now()->addYear()->toDateString()]);
        // pool avg = 300.01 / 6 = 50.0016666.. (non-terminating)
        Inventory::post(new DocumentData(type: 'purchase_receipt', organizationId: $m['wh1'], trxDate: now()->toDateString(), externalId: 'GR-MAB',
            lines: [new LineData($avg, $m['pcs'], $m['wh1'], 3, totalCost: '100.00', batchId: $bA->id),
                new LineData($avg, $m['pcs'], $m['wh1'], 3, totalCost: '200.01', batchId: $bB->id)],
            additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => '300.01']]));

        $doc = Inventory::transfer(new TransferData($m['wh1'], $m['wh2'], now()->toDateString(), 'TR-MAB',
            [new LineData($avg, $m['pcs'], $m['wh1'], 2, batchId: $bA->id)]))->refresh();
        $this->assertSame('posted', $doc->status->value);
        $this->assertNull($doc->accounting_error, (string) $doc->accounting_error);

        $led = fn ($dir) => (string) DB::table('inv_stock_ledgers as l')->join('inv_document_lines as dl', 'dl.id', '=', 'l.document_line_id')
            ->where('dl.document_id', $doc->id)->where('l.direction', $dir)->sum('l.amount');
        $out = $led('out');
        $this->assertSame(0, bccomp($out, $led('in'), 6), "value not conserved: out $out in {$led('in')}");
        $this->assertSame(0, bccomp($out, bcdiv(bcmul('300.01', '2', 12), '6', 12), 5), "not pool avg value: $out");
        $this->assertSame('2', (string) (int) DB::table('inv_cost_layers')->where('item_id', $avg)->where('scope_id', $m['wh2'])
            ->where('batch_id', $bA->id)->sum('remaining_qty'), 'batch not carried to destination');

        $j = $this->journalsFor($doc)->sole();
        $s = $this->sums($j->id);
        $this->assertSame(0, bccomp((string) $s->d, (string) $s->c, 2));
        $exact = number_format(round((float) $out, 2), 2, '.', ''); // ledger is 6dp, GL is 2dp
        $this->assertSame('100.00', $exact);
        $this->assertSame(0, bccomp((string) $s->d, $exact, 2), "transfer journal {$s->d} vs ledger $out");
        $d = DB::table('acc_journal_entry_details')->where('journal_entry_id', $j->id)->get();
        $this->assertSame(0, bccomp((string) $d->firstWhere('account_id', $m['branch'])->debit, $exact, 2), 'destination debited');
    }
}
