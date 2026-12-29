<?php

namespace Tests\Feature;

use ESolution\LaravelAccounting\Database\Seeders\AccountingSeeder;
use ESolution\LaravelAccounting\Exceptions\PeriodStateException;
use ESolution\LaravelAccounting\Services\ClosingService;
use ESolution\LaravelAccounting\Services\JournalService;
use Tests\TestCase;

class AccountingCloseTest extends TestCase
{
    /** Debit / credit by account role (accounting 5 template: roles, not 4.x account codes). */
    private function journal(string $date, string $debit, string $credit, string $amount): void
    {
        app(JournalService::class)->journalManual(['trx_date' => $date, 'description' => 'test', 'details' => [
            ['account_id' => $this->roleAccount($debit), 'type' => 'D', 'amount' => $amount],
            ['account_id' => $this->roleAccount($credit), 'type' => 'K', 'amount' => $amount],
        ]]);
    }

    private function seedYear(int $y): void
    {
        $this->seed(AccountingSeeder::class);
        $this->journal("$y-01-10", 'kas', 'modal_disetor', '1000.00');
        $this->journal("$y-03-15", 'kas', 'pendapatan_penjualan', '300.50');
        $this->journal("$y-06-20", 'beban_operasional', 'kas', '100.25');
        $this->journal(($y + 1).'-01-05', 'kas', 'pendapatan_penjualan', '500.00');
    }

    public function test_year_end_close_locks_year_and_carries_retained_earnings(): void
    {
        $y = (int) now()->year - 1;
        $this->seedYear($y);
        $u = $this->userWith(['Accounting.Reports.View', 'Accounting.Journals.Create']);

        for ($m = 1; $m <= 12; $m++) {
            app(ClosingService::class)->closeMonth($y, $m, $u->id);
        }
        // accounting 5: closing a closed month is a PeriodStateException (409) with an Indonesian message by default
        try {
            app(ClosingService::class)->closeMonth($y, 12, $u->id);
            $this->fail('closing a closed month must fail');
        } catch (PeriodStateException $e) {
            $this->assertSame(409, $e->status());
            $this->assertStringContainsString('sudah tutup buku', $e->getMessage());
        }
        // posting into the closed year is refused
        $this->as($u, 'POST', 'api/accounting/journals', ['trx_date' => "$y-06-30", 'details' => [
            ['account_id' => $this->roleAccount('kas'), 'type' => 'D', 'amount' => 1], ['account_id' => $this->roleAccount('pendapatan_penjualan'), 'type' => 'K', 'amount' => 1],
        ]])->assertStatus(422);

        $bs = $this->as($u, 'GET', 'api/accounting/reports/balance-sheet?year='.($y + 1).'&month=1')->assertOk();
        $this->assertEqualsWithDelta(200.25, (float) $bs->json('data.data.retained_earnings'), 0.001);
        $this->assertEqualsWithDelta(500.00, (float) $bs->json('data.data.current_year_earnings'), 0.001);
        $this->assertEqualsWithDelta((float) $bs->json('data.total_assets'), (float) $bs->json('data.total_liabilities_and_equity'), 0.001);
        $this->assertEqualsWithDelta(1700.25, (float) $bs->json('data.total_assets'), 0.001);
        // accounting 3.0: money in API JSON is an exact decimal string
        $this->assertSame('1700.25', $bs->json('data.total_assets'));
        $this->assertSame('200.25', $bs->json('data.data.retained_earnings'));
    }

    public function test_cash_flow_reconciles_with_balance_sheet_cash(): void
    {
        $y = (int) now()->year - 1;
        $this->seedYear($y);
        $u = $this->userWith(['Accounting.Reports.View']);

        foreach ([["start_date=$y-01-01&end_date=$y-12-31", 0, 1200.25], ["year=$y&month=6", 1300.50, -100.25]] as [$q, $open, $net]) {
            $cf = $this->as($u, 'GET', "api/accounting/reports/cash-flow?$q");
            $this->assertSame(200, $cf->status(), 'cash-flow: '.substr($cf->getContent(), 0, 200));
            $r = $cf->json('data.reconciliation');
            $this->assertTrue($r['is_reconciled'], json_encode($r));
            $this->assertEqualsWithDelta($open, $r['opening_cash'], 0.001, $q);
            $this->assertEqualsWithDelta($net, $r['net_change_in_cash'], 0.001, $q);
            $this->assertEqualsWithDelta(1200.25, $r['closing_cash'], 0.001, $q);
            $this->assertSame('1200.25', $r['closing_cash'], 'accounting 3.0: string money');
        }
    }
}
