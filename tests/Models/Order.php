<?php

namespace Tests\Models;

use ElgiborSolution\Attachments\Concerns\HasAttachments;
use Illuminate\Database\Eloquent\Model;

/** Test-only stand-in for an app model with files (table test_orders). */
class Order extends Model
{
    use HasAttachments;

    protected $table = 'test_orders';
    protected $guarded = [];
}
