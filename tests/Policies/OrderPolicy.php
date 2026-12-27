<?php

namespace Tests\Policies;

use App\Models\User;
use Tests\Models\Order;

/** Test-only: what an app policy looks like. Attachment downloads follow it (`attachments.view` Gate). */
class OrderPolicy
{
    public function view(User $user, Order $order): bool
    {
        return $user->can('Sales.Orders.View') && $order->tenant_id === (string) $user->tenant_id;
    }
}
