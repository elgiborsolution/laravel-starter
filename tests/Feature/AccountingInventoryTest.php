<?php

namespace Tests\Feature;

use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Services\PostingEngine;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\InvalidJournalLineException;
use ESolution\LaravelAccounting\Models\JournalEntry;
use ESolution\LaravelAccounting\Services\JournalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Tests\Concerns\InventoryFixtures;
use Tests\TestCase;

class AccountingInventoryTest extends TestCase
{
    use InventoryFixtures;

    public function test_inventory_accounting_validate_command_passes_with_package_seeders(): void
    {
        config(['inventory.accounting.enabled' => true]);
        $this->seed(AccountingSeeder::class);
        $this->artisan('inventory:accounting:validate')->assertSuccessful();

        // accounting 5 reserves package source types: an app (or the inventory bridge) can never post as one
        $this->expectException(InvalidJournalLineException::class);
        app(JournalService::class)->journalByMapping(['service_code' => 'PURCHASE_CREDIT', 'source_type' => 'opening_balance', 'source_id' => '1',
            'items' => [['mapping_key' => 'purchase_credit_inventory_d', 'amount' => 1], ['mapping_key' => 'purchase_credit_ap_k', 'amount' => 1]]]);
    }

    public function test_goods_receipt_in_non_base_uom_posts_balanced_journal_after_commit_then_reverses(): void
    {
        config(['inventory.accounting.enabled' => true]);
        foreach ([AccountingBridge::class, PostingEngine::class, InventoryManager::class] as $c) {
            app()->forgetInstance($c);
        }
        Facade::clearResolvedInstance('inventory.manager');

        $this->seed(AccountingSeeder::class); // package COA + services + service-account mappings

        $m = $this->inventoryMasterData();
        $accountant = $this->userWith(['Accounting.Journals.View', 'Accounting.Journals.Reverse', 'Accounting.Reports.View']);
        $this->actingAs($accountant);

        // 2 BOX x 120000.10 per box (BOX = 12 PCS) -> 24 PCS, 240000.20
        $doc = app(InventoryManager::class)->post(new DocumentData(
            type: 'purchase_receipt', organizationId: $m['org'], trxDate: now()->toDateString(), externalId: 'GR-ACC-1',
            lines: [new LineData($m['item'], $m['box'], $m['org'], 2, unitCost: 120000.10)],
            additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => '240000.20']],
        ))->refresh();

        $this->assertNull($doc->accounting_error, 'accounting_error: '.$doc->accounting_error);
        $this->assertNotNull($doc->accounting_journal_id);
        $this->assertEquals(24, (float) DB::table('inv_stock_ledgers')->whereIn('document_line_id', DB::table('inv_document_lines')->where('document_id', $doc->id)->select('id'))->sum('qty'), 'base-UoM qty');

        $j = JournalEntry::where('source_type', $doc->getMorphClass())->where('source_id', (string) $doc->id)->where('is_reversal', false)->sole();
        $this->assertIsString($j->source_id);
        $this->assertSame((string) $doc->id, $j->source_id);
        $this->assertSame((string) $j->id, (string) $doc->accounting_journal_id);
        $sums = DB::table('acc_journal_entry_details')->where('journal_entry_id', $j->id)->selectRaw('SUM(debit) d, SUM(credit) c')->first();
        $this->assertSame(0, bccomp((string) $sums->d, (string) $sums->c, 2), "unbalanced: {$sums->d} vs {$sums->c}");
        $this->assertSame(0, bccomp((string) $sums->d, '240000.20', 2), "journal total {$sums->d}");

        // accounting 5: posting maintains acc_daily_balances, which balances and reports read
        $this->assertSame(0, bccomp((string) DB::table('acc_daily_balances')->where('account_id', $this->roleAccount('persediaan'))->sum('debit'), '240000.20', 2));

        $ym = 'year='.now()->year.'&month='.now()->month;
        $bs = $this->as($accountant, 'GET', "api/accounting/reports/balance-sheet?$ym")->assertOk();
        $this->assertEqualsWithDelta(240000.20, (float) $bs->json('data.total_assets'), 0.001);
        $this->assertSame('240000.20', $bs->json('data.total_assets'), 'accounting 3.0: string money');
        $this->assertEqualsWithDelta((float) $bs->json('data.total_assets'), (float) $bs->json('data.total_liabilities_and_equity'), 0.001);

        $this->as($accountant, 'POST', "api/accounting/journals/{$j->id}/reverse", ['reason' => 'integration test'])
            ->assertCreated()->assertJsonPath('data.original_journal_id', (string) $j->id);
        $this->as($accountant, 'POST', "api/accounting/journals/{$j->id}/reverse", ['reason' => 'again'])->assertStatus(409);
        // accounting 5: the reversed original gets status `reversed` (4.x left it `posted`)
        $this->assertSame('reversed', DB::table('acc_journal_entries')->where('id', $j->id)->value('status'));
        $this->as($accountant, 'GET', 'api/accounting/journals?status=reversed')->assertOk()->assertJsonFragment(['id' => (string) $j->id]);
        $this->as($accountant, 'GET', 'api/accounting/journals?status=posted')->assertOk()->assertJsonMissing(['id' => (string) $j->id]);

        $tb = $this->as($accountant, 'GET', "api/accounting/reports/trial-balance?$ym")->assertOk();
        $this->assertEqualsWithDelta((float) $tb->json('data.total_assets'), (float) $tb->json('data.total_liabilities') + (float) $tb->json('data.total_equity'), 0.001);
        $bs = $this->as($accountant, 'GET', "api/accounting/reports/balance-sheet?$ym")->assertOk();
        $this->assertEqualsWithDelta(0.0, (float) $bs->json('data.total_assets'), 0.001);
        $this->assertEqualsWithDelta((float) $bs->json('data.total_assets'), (float) $bs->json('data.total_liabilities_and_equity'), 0.001);
    }
}
