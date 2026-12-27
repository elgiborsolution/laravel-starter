<?php

namespace Tests\Feature;

use ElgiborSolution\Support\Exceptions\SequenceOutsideTransactionException;
use ElgiborSolution\Support\Numbering\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

/**
 * RefreshDatabase wraps every test in a transaction, so a Sequence::next() call with no DB::transaction around it
 * passes there and throws in production. This class migrates instead (no outer transaction) to show the real
 * behaviour. Extends the framework TestCase on purpose: Tests\TestCase uses RefreshDatabase. Like DatabaseMigrations
 * but without its migrate:rollback (some package down() methods cannot run on SQLite).
 */
class SequenceOutsideTransactionTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false; // committed rows stay behind: the next RefreshDatabase test re-migrates
        parent::tearDown();
    }

    public function test_next_throws_outside_a_transaction_and_works_inside_one(): void
    {
        $this->assertSame(0, DB::transactionLevel());

        try {
            Sequence::next('INV/{YEAR}/{SEQ:4}', tenant: '1');
            $this->fail('Sequence::next() outside a transaction must throw');
        } catch (SequenceOutsideTransactionException) {
        }

        $this->assertSame('INV/2026/0001', DB::transaction(fn () => Sequence::next('INV/{YEAR}/{SEQ:4}', tenant: '1', date: now()->setDate(2026, 12, 27)), 3));
    }
}
