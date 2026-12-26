<?php

namespace Tests\Models;

use ESolution\DBEncryption\Traits\EncryptedAttribute;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use EncryptedAttribute;

    protected $table = 'test_customers';
    protected $guarded = [];
    protected $encryptable = ['email', 'name'];
}
