<?php

namespace Tests\Feature;

use ESolution\Inventory\Contracts\AccountingBridge;
use ESolution\Inventory\DTO\DocumentData;
use ESolution\Inventory\DTO\LineData;
use ESolution\Inventory\Models\Document;
use ESolution\Inventory\Services\InventoryManager;
use ESolution\Inventory\Services\PostingEngine;
use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Tests\Concerns\InventoryFixtures;
use Tests\TestCase;

/** Runs OUTSIDE the RefreshDatabase transaction: syncAccounting refuses to run inside one. */
class AccountingRetryIdempotencyTest extends TestCase
{
    use InventoryFixtures;

    public function beginDatabaseTransaction(): void
    {
        // non-transactional: data is committed; tearDown forces the next test class to re-migrate
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false; // manual cleanup: next test runs migrate:fresh
        parent::tearDown();
    }

    public function test_failed_journal_is_recorded_and_sync_twice_posts_exactly_one(): void
    {
        $this->assertSame(0, DB::transactionLevel(), 'must run outside a transaction');
        config(['inventory.accounting.enabled' => true]);
        foreach ([AccountingBridge::class, PostingEngine::class, InventoryManager::class] as $c) {
            app()->forgetInstance($c);
        }
        Facade::clearResolvedInstance('inventory.manager');
        $this->seed(AccountingSeeder::class);
        $m = $this->inventoryMasterData();
        $this->actingAs($this->userWith([]));

        // Break the mapping so the after-commit journal fails once (accounting 5: a line without account_id falls back
        // to its account role, so clear both).
        $line = DB::table('acc_service_accounts')->where('mapping_key', 'purchase_credit_inventory_d')->first(['account_id', 'role_key']);
        DB::table('acc_service_accounts')->where('mapping_key', 'purchase_credit_inventory_d')->update(['account_id' => null, 'role_key' => null]);

        $doc = app(InventoryManager::class)->post(new DocumentData(
            type: 'purchase_receipt', organizationId: $m['org'], trxDate: now()->toDateString(), externalId: 'GR-RETRY-1',
            lines: [new LineData($m['item'], $m['box'], $m['org'], 1, unitCost: 1200)],
            additionalJournalLines: [['mapping_key' => 'purchase_credit_ap_k', 'amount' => '1200.00']],
        ))->refresh();

        $this->assertSame('posted', $doc->status->value ?? (string) $doc->status, 'stock document must stay posted');
        $this->assertNotNull($doc->accounting_error, 'journal failure not recorded');
        $this->assertNull($doc->accounting_journal_id);
        $this->assertEquals(12, (float) DB::table('inv_stock_ledgers')->whereIn('document_line_id', DB::table('inv_document_lines')->where('document_id', $doc->id)->select('id'))->sum('qty'));
        $this->assertSame(0, JournalEntry::where('source_id', (string) $doc->id)->count());

        Artisan::call('inventory:accounting:sync', ['--list' => true]);
        $this->assertStringContainsString('GR-RETRY-1', Artisan::output().json_encode(Document::whereNull('accounting_journal_id')->pluck('external_id')));

        DB::table('acc_service_accounts')->where('mapping_key', 'purchase_credit_inventory_d')->update((array) $line);
        $this->assertSame(0, Artisan::call('inventory:accounting:sync'), Artisan::output());
        $this->assertSame(0, Artisan::call('inventory:accounting:sync'), Artisan::output());

        $doc->refresh();
        $journals = JournalEntry::where('source_type', $doc->getMorphClass())->where('source_id', (string) $doc->id)->get();
        $this->assertCount(1, $journals, 'sync twice must leave exactly one journal');
        $this->assertSame((string) $journals->first()->id, (string) $doc->accounting_journal_id);
        $this->assertNull($doc->accounting_error);
        $sums = DB::table('acc_journal_entry_details')->where('journal_entry_id', $journals->first()->id)->selectRaw('SUM(debit) d, SUM(credit) c')->first();
        $this->assertSame(0, bccomp((string) $sums->d, (string) $sums->c, 2));
    }
}
