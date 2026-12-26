<?php

namespace Tests\Feature;

use ESolution\DBEncryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Models\Customer;
use Tests\TestCase;

class DatabaseEncryptionTest extends TestCase
{
    public function test_values_are_encrypted_at_rest_and_decrypted_on_read(): void
    {
        $c = Customer::create(['email' => 'alice@example.com', 'name' => 'Alice']);

        $raw = DB::table('test_customers')->where('id', $c->id)->value('email');
        $this->assertNotSame('alice@example.com', $raw);
        $this->assertSame(Encrypter::encrypt('alice@example.com'), $raw);
        $this->assertSame('alice@example.com', Customer::find($c->id)->email);
        // deterministic ciphertext: portable exact-match lookup works on every driver
        $this->assertSame($c->id, Customer::where('email', Encrypter::encrypt('alice@example.com'))->value('id'));
    }

    public function test_encrypted_search_and_validation_rules(): void
    {
        Customer::create(['email' => 'alice@example.com', 'name' => 'Alice']);
        Customer::create(['email' => 'bob@example.com', 'name' => 'Bob']);

        if ($this->driver() !== 'mysql') {
            // Documented limitation: search helpers compile to MySQL AES_DECRYPT/FROM_BASE64.
            DB::beginTransaction(); // savepoint, so the PG error does not poison the test transaction
            try {
                Customer::whereEncrypted('email', 'alice@example.com')->first();
                $this->fail('whereEncrypted unexpectedly worked on '.$this->driver());
            } catch (\Throwable $e) {
                $this->assertMatchesRegularExpression('/aes_decrypt|from_base64|does not exist|Encrypted/i', $e->getMessage().get_class($e));
            } finally {
                DB::rollBack();
            }
            $this->markTestIncomplete('laravel-database-encryption search is MySQL-only (whereEncrypted/unique_encrypted fail on '.$this->driver().')');
        }

        $this->assertSame('Alice', Customer::whereEncrypted('email', 'alice@example.com')->first()?->name);
        $this->assertSame(['Bob'], Customer::whereEncrypted('email', 'like', 'bob%')->get()->pluck('name')->all());
        $this->assertSame(['Alice', 'Bob'], Customer::orderByEncrypted('name', 'asc')->get()->pluck('name')->all());

        $this->assertTrue(Validator::make(['e' => 'alice@example.com'], ['e' => 'unique_encrypted:test_customers,email'])->fails());
        $this->assertTrue(Validator::make(['e' => 'carol@example.com'], ['e' => 'unique_encrypted:test_customers,email'])->passes());
        $this->assertTrue(Validator::make(['e' => 'bob@example.com'], ['e' => 'exists_encrypted:test_customers,email'])->passes());
    }

    public function test_query_pluck_and_value_return_plaintext(): void
    {
        Customer::create(['email' => 'bob@example.com', 'name' => 'Bob']);

        // Builder::pluck()/value() bypass the trait's getAttribute() override -> ciphertext leaks to callers.
        $this->assertSame(['Bob'], Customer::query()->pluck('name')->all());
        $this->assertSame('Bob', Customer::query()->value('name'));
    }
}
