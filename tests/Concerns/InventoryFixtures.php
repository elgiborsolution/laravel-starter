<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

trait InventoryFixtures
{
    /** @return array{org:int, pcs:int, box:int, item:int} BOX = 12 PCS (non-base UoM). */
    protected function inventoryMasterData(): array
    {
        $now = ['created_at' => now(), 'updated_at' => now()];
        $org = DB::table('inv_organizations')->insertGetId(['type' => 'warehouse', 'code' => 'WH-01', 'name' => 'Main WH'] + $now);
        $cat = DB::table('inv_item_categories')->insertGetId(['code' => 'GEN', 'name' => 'General'] + $now);
        $pcs = DB::table('inv_uoms')->insertGetId(['code' => 'PCS', 'name' => 'Pieces'] + $now);
        $box = DB::table('inv_uoms')->insertGetId(['code' => 'BOX', 'name' => 'Box of 12'] + $now);
        $item = DB::table('inv_items')->insertGetId([
            'sku' => 'STK-1', 'name' => 'Stock Item', 'item_type' => 'stock',
            'item_category_id' => $cat, 'base_uom_id' => $pcs, 'is_active' => true,
        ] + $now);
        DB::table('inv_uom_conversions')->insert(['item_id' => $item, 'from_uom_id' => $box, 'to_uom_id' => $pcs, 'factor' => '12'] + $now);

        return compact('org', 'pcs', 'box', 'item');
    }
}
