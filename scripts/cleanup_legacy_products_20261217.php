<?php

/**
 * Cleanup produk non-V1-aktif (hasil audit 2026-12-17):
 * - Tier A (1.022 produk): is_active = 0 + soft-delete (0 stok, 0 dokumen V2, hanya histori OR <= 2024-08-28)
 * - Tier B (9 produk): is_active = 0 SAJA (tanpa soft-delete agar relasi QO/SO canceled/ADJ tetap utuh)
 * - Tier C (2 produk): HOLD / DIKECUALIKAN (masih dipakai SO-00051 partially_delivered & SO-00065 completed)
 *
 * Penggunaan:
 *   php scripts/cleanup_legacy_products_20261217.php --dry-run
 *   php scripts/cleanup_legacy_products_20261217.php --execute
 */

$baseDir = file_exists(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : getcwd();
require $baseDir . '/vendor/autoload.php';
$app = require $baseDir . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$argv = $argv ?? [];
$isExecute = in_array('--execute', $argv, true);
$mode = $isExecute ? 'EXECUTE' : 'DRY-RUN';

$tierAIds = [47, 91, 105, 110, 123, 125, 148, 178, 222, 223, 232, 246, 259, 262, 265, 266, 279, 306, 324, 325, 326, 341, 342, 373, 381, 383, 704, 713, 716, 719, 785, 799, 830, 837, 839, 851, 872, 876, 932, 933, 941, 942, 983, 984, 987, 992, 997, 1008, 1055, 1056, 1087, 1150, 1163, 1165, 1166, 1167, 1179, 1188, 1190, 1266, 1331, 1340, 1355, 1357, 1359, 1365, 1367, 1376, 1385, 1387, 1392, 1413, 1446, 1448, 1471, 1483, 1499, 1537, 1542, 1550, 1602, 1604, 1687, 1721, 1759, 1811, 1828, 1830, 1839, 1975, 1981, 2032, 2138, 2187, 2198, 2200, 2202, 2210, 2239, 2241, 2242, 2283, 2308, 2325, 2328, 2329, 2331, 2338, 2345, 2346, 2347, 2352, 2397, 2411, 2434, 2439, 2441, 2442, 2450, 2451, 2456, 2457, 2458, 2459, 2463, 2464, 2470, 2473, 2474, 2477, 2483, 2484, 2512, 2627, 2641, 2660, 2693, 2701, 2766, 2769, 2870, 2871, 2993, 3007, 3008, 3070, 3355, 3382, 3390, 3451, 3459, 3463, 3492, 3495, 3695, 3701, 3710, 3712, 3727, 3857, 3875, 3909, 3935, 3936, 3938, 4036, 4043, 4092, 4100, 4101, 4369, 4546, 4729, 4730, 4748, 4760, 4762, 4764, 4765, 4771, 4772, 4785, 4788, 4789, 4842, 5017, 5095, 5096, 5102, 5103, 5117, 5129, 5145, 5154, 5190, 5195, 5197, 5199, 5200, 5229, 5230, 5239, 5249, 5250, 5274, 5308, 5310, 5354, 5355, 5358, 5478, 5757, 5792, 5794, 5820, 5821, 5825, 5826, 5862, 5953, 5984, 6020, 6021, 6022, 6028, 6101, 6107, 6119, 6154, 6167, 6202, 6276, 6284, 6285, 6286, 6291, 6356, 6383, 6390, 6429, 6430, 6432, 6433, 6472, 6477, 6508, 6532, 6548, 6563, 6580, 6581, 6653, 6655, 6683, 6824, 6846, 6880, 6888, 6895, 6896, 6963, 6974, 6996, 7035, 7062, 7077, 7078, 7093, 7094, 7097, 7100, 7119, 7152, 7153, 7156, 7159, 7160, 7212, 7215, 7223, 7228, 7252, 7266, 7281, 7313, 7351, 7352, 7353, 7354, 7355, 7356, 7399, 7402, 7403, 7404, 7420, 7482, 7498, 7505, 7532, 7565, 7566, 7567, 7568, 7579, 7580, 7581, 7592, 7625, 7626, 7627, 7628, 7719, 7734, 7737, 7739, 7744, 7765, 7766, 7771, 7772, 7774, 7776, 7787, 7796, 7798, 7799, 7800, 7804, 7807, 7820, 7823, 7825, 7828, 7829, 7833, 7838, 7841, 7849, 7850, 7852, 7854, 7855, 7856, 7857, 7858, 7859, 7864, 7871, 7873, 7875, 7877, 7880, 7883, 7888, 7894, 7896, 7897, 7898, 7899, 7900, 7901, 7902, 7903, 7904, 7905, 7906, 7907, 7909, 7912, 7913, 7915, 7918, 7919, 7921, 7924, 7925, 7926, 7927, 7930, 7933, 7944, 7945, 7946, 7949, 7958, 7959, 7963, 7969, 7972, 7973, 7974, 7981, 7983, 7984, 7989, 7993, 7995, 7997, 7998, 8008, 8018, 8025, 8032, 8034, 8039, 8041, 8050, 8053, 8054, 8055, 8056, 8057, 8059, 8062, 8063, 8066, 8069, 8071, 8074, 8075, 8076, 8077, 8078, 8081, 8083, 8087, 8088, 8089, 8091, 8092, 8094, 8097, 8098, 8108, 8113, 8114, 8115, 8120, 8121, 8122, 8135, 8138, 8141, 8143, 8158, 8159, 8166, 8167, 8168, 8169, 8170, 8171, 8173, 8177, 8178, 8180, 8182, 8185, 8193, 8195, 8196, 8198, 8201, 8206, 8207, 8208, 8218, 8219, 8222, 8224, 8226, 8228, 8229, 8231, 8233, 8234, 8242, 8259, 8260, 8261, 8263, 8269, 8271, 8272, 8287, 8288, 8300, 8304, 8305, 8351, 8354, 8362, 8364, 8365, 8369, 8370, 8374, 8375, 8376, 8377, 8378, 8379, 8380, 8390, 8394, 8398, 8400, 8401, 8404, 8405, 8407, 8408, 8419, 8421, 8431, 8437, 8438, 8441, 8444, 8445, 8446, 8448, 8458, 8460, 8470, 8475, 8480, 8482, 8497, 8499, 8500, 8505, 8506, 8509, 8515, 8516, 8521, 8522, 8524, 8525, 8526, 8527, 8528, 8529, 8535, 8536, 8537, 8554, 8557, 8574, 8587, 8598, 8613, 8626, 8674, 8678, 8681, 8682, 8689, 8697, 8705, 8706, 8708, 8709, 8716, 8721, 8724, 8738, 8739, 8740, 8744, 8745, 8758, 8792, 8793, 8811, 8855, 8869, 8870, 8871, 8872, 8873, 9519, 9520, 9524, 9525, 10001, 10002, 10003, 10005, 10006, 10007, 10008, 10010, 10011, 10013, 10014, 10015, 10020, 10021, 10024, 10027, 10028, 10029, 10030, 10031, 10032, 10033, 10034, 10035, 10036, 10037, 10038, 10501, 10502, 10504, 10505, 10506, 10507, 10508, 10509, 10510, 10511, 10512, 10513, 10514, 10515, 10516, 10517, 10518, 10519, 10521, 10522, 10524, 10525, 10527, 10528, 10529, 10530, 10532, 10533, 10537, 10538, 10539, 10540, 10541, 10542, 10543, 10549, 10552, 10553, 10555, 11002, 11003, 11005, 11010, 11501, 11502, 11503, 11505, 11506, 11508, 11509, 11512, 11513, 11514, 11515, 11516, 11517, 11518, 12001, 12003, 12008, 12011, 12012, 12013, 12014, 12015, 12017, 12024, 12025, 12029, 12031, 12036, 12037, 12039, 12040, 12043, 12044, 12045, 12047, 12049, 12501, 12503, 12504, 12505, 12506, 12507, 12508, 12509, 12510, 12512, 12513, 12514, 12515, 12516, 12519, 12520, 12521, 12522, 12524, 12525, 12526, 12527, 12528, 13001, 13002, 13003, 13004, 13005, 13006, 13007, 13009, 13010, 13011, 13012, 13013, 13018, 13020, 13501, 13502, 13503, 13504, 13505, 13506, 13508, 13509, 13510, 13513, 14002, 14003, 14004, 14005, 14012, 14013, 14014, 14017, 14020, 14021, 14022, 14023, 14028, 14029, 14030, 14031, 14032, 14501, 14502, 14503, 14504, 14505, 14506, 14507, 14509, 14510, 14511, 14514, 14516, 14518, 14519, 14525, 14526, 14527, 15001, 15002, 15004, 15006, 15007, 15008, 15009, 15010, 15011, 15013, 15021, 15024, 15501, 15502, 15503, 15504, 15505, 16047, 16502, 16513, 16534, 16537, 16538, 16541, 16543, 16544, 16545, 16549, 16563, 16593, 16594, 16595, 16596, 16597, 16606, 16607, 16611, 16615, 16616, 16617, 16619, 16620, 16621, 16622, 16623, 16624, 16744, 16745, 16749, 16750, 16772, 16774, 16776, 16780, 16781, 16791, 16795, 16796, 16797, 16798, 16802, 16812, 16813, 16814, 16815, 16820, 16821, 17031, 17034, 17035, 17036, 17038, 17048, 17062, 17076, 17080, 17081, 17082, 17083, 17085, 17099, 17102, 17103, 17104, 17106, 17111, 17112, 17121, 17157, 17161, 17162, 17163, 17164, 17165, 17166, 17167, 17170, 17171, 17172, 17173, 17174, 17175, 17176, 17177, 17178, 17179, 17180, 17181, 17182, 17183, 17184, 17185, 17186, 17187, 17188, 17189, 17190, 17191, 17192, 17193, 17194, 17195, 17196, 17197, 17198, 17199, 17200, 17201, 17202, 17203, 17204, 17205, 17206, 17207, 17208, 17209, 17210, 17211, 17212, 17213, 17214, 17215, 17216, 17217, 17218, 17219, 17220, 17221, 17222, 17223, 17224, 17225, 17226, 17227, 17228, 17229, 17230, 17231, 17232, 17233, 17234, 17235, 17236, 17237, 17238, 17239, 17240, 17241, 17242, 17243, 17244, 17245, 17246, 17247, 17248, 17249, 17250, 17251, 17252, 17253, 17254, 17255, 17256, 17257, 17258, 17259, 17260, 17261, 17262, 17263, 17264, 17265, 17266, 17267, 17268, 17269, 17270, 17271, 17272, 17273, 17274, 17275, 17276, 17277, 17278, 17279, 17280, 17281, 17282, 17283, 17284, 17285, 17286, 17287, 17288, 17289, 17290, 17291, 17292, 17293, 17294, 17295, 17296, 17297, 17298, 17299, 17300, 17301, 17303, 17304, 17305, 17306, 17307, 17308, 17310, 17311, 17312, 17313, 17314, 17315, 17316, 17317, 17318, 17319, 17320, 17321, 17322, 17323];
$tierBIds = [1029, 7862, 16715, 17302, 22972, 23035, 23055, 26470, 27484];
$tierCIds = [1037, 25965];

echo "=== CLEANUP PRODUK NON-V1-AKTIF [MODE: {$mode}] ===\n";
echo "Target Tier A (deactivate + soft-delete): " . count($tierAIds) . "\n";
echo "Target Tier B (deactivate only)       : " . count($tierBIds) . "\n";
echo "Target Tier C (hold / exclude)        : " . count($tierCIds) . "\n\n";

$before = DB::selectOne("
    SELECT COUNT(*) total_all,
           SUM(deleted_at IS NULL) total_non_trashed,
           SUM(deleted_at IS NULL AND is_active = 1) active_on,
           SUM(deleted_at IS NULL AND is_active = 0) active_off,
           SUM(deleted_at IS NOT NULL) soft_deleted
    FROM products
");
echo "Before products: " . json_encode($before) . "\n";

$cols = DB::select("
    SELECT table_name, column_name
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND column_name LIKE '%product_id%'
      AND table_name <> 'products'
    ORDER BY table_name, column_name
");

$tierAClean = [];
$tierABlocked = [];
$inA = implode(',', $tierAIds);

$existingA = DB::table('products')->whereIn('id', $tierAIds)->whereNull('deleted_at')->pluck('id')->all();
$existingB = DB::table('products')->whereIn('id', $tierBIds)->whereNull('deleted_at')->pluck('id')->all();
echo "Currently non-trashed in DB: TierA=" . count($existingA) . ", TierB=" . count($existingB) . "\n";

$stockNonZero = DB::select("
    SELECT product_id, SUM(qty_available) avail, SUM(qty_reserved) res
    FROM inventory_stocks
    WHERE product_id IN ($inA) AND deleted_at IS NULL
    GROUP BY product_id
    HAVING avail <> 0 OR res <> 0
");
$blockedMap = [];
foreach ($stockNonZero as $r) {
    $blockedMap[(int)$r->product_id][] = "nonzero_stock(avail={$r->avail},res={$r->res})";
}

foreach ($cols as $col) {
    $t = $col->table_name;
    $c = $col->column_name;
    if ($t === 'inventory_stocks') {
        continue;
    }

    $hasDel = Schema::hasColumn($t, 'deleted_at');
    $delSql = $hasDel ? " AND `{$t}`.deleted_at IS NULL" : "";

    if ($t === 'order_request_items') {
        $rows = DB::select("
            SELECT ori.product_id AS pid, COUNT(*) cnt
            FROM order_request_items ori
            JOIN order_requests oreq ON oreq.id = ori.order_request_id
            WHERE ori.product_id IN ($inA)
              AND ori.deleted_at IS NULL
              AND (oreq.request_date >= '2024-09-01' OR oreq.created_at >= '2026-12-01')
            GROUP BY ori.product_id
        ");
    } else {
        $rows = DB::select("SELECT `{$c}` AS pid, COUNT(*) cnt FROM `{$t}` WHERE `{$c}` IN ($inA) {$delSql} GROUP BY `{$c}`");
    }

    foreach ($rows as $r) {
        $blockedMap[(int)$r->pid][] = "{$t}.{$c}({$r->cnt})";
    }
}

foreach ($existingA as $pid) {
    $pid = (int)$pid;
    if (isset($blockedMap[$pid])) {
        $tierABlocked[$pid] = $blockedMap[$pid];
    } else {
        $tierAClean[] = $pid;
    }
}

echo "Live guard check -> TierA clean: " . count($tierAClean) . ", TierA unexpected blockers: " . count($tierABlocked) . "\n";
if ($tierABlocked) {
    echo "ABORTED! Unexpected blockers found in Tier A:\n";
    foreach ($tierABlocked as $pid => $reasons) {
        echo "  ID $pid: " . implode(', ', $reasons) . "\n";
    }
    exit(2);
}

$inB = implode(',', $tierBIds);
$bStock = DB::selectOne("SELECT COUNT(*) cnt FROM inventory_stocks WHERE product_id IN ($inB) AND deleted_at IS NULL AND (qty_available <> 0 OR qty_reserved <> 0)")->cnt;
$bActiveSo = DB::selectOne("SELECT COUNT(*) cnt FROM sale_order_items soi JOIN sale_orders so ON so.id = soi.sale_order_id WHERE soi.product_id IN ($inB) AND soi.deleted_at IS NULL AND so.status NOT IN ('canceled', 'cancelled')")->cnt;
echo "Live guard check -> TierB nonzero_stock=$bStock, non_canceled_so=$bActiveSo\n";
if ($bStock > 0 || $bActiveSo > 0) {
    echo "ABORTED! Tier B has unexpected stock or non-canceled SO.\n";
    exit(3);
}

$now = date('Y-m-d H:i:s');

DB::beginTransaction();
try {
    $updatedA = 0;
    $deletedInvA = 0;
    foreach (array_chunk($tierAClean, 250) as $chunk) {
        $updatedA += DB::table('products')
            ->whereIn('id', $chunk)
            ->whereNull('deleted_at')
            ->update([
                'is_active' => 0,
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);

        $deletedInvA += DB::table('inventory_stocks')
            ->whereIn('product_id', $chunk)
            ->whereNull('deleted_at')
            ->where('qty_available', 0)
            ->where('qty_reserved', 0)
            ->update([
                'deleted_at' => $now,
                'updated_at' => $now,
            ]);
    }

    $updatedB = DB::table('products')
        ->whereIn('id', $existingB)
        ->whereNull('deleted_at')
        ->update([
            'is_active' => 0,
            'updated_at' => $now,
        ]);

    $after = DB::selectOne("
        SELECT COUNT(*) total_all,
               SUM(deleted_at IS NULL) total_non_trashed,
               SUM(deleted_at IS NULL AND is_active = 1) active_on,
               SUM(deleted_at IS NULL AND is_active = 0) active_off,
               SUM(deleted_at IS NOT NULL) soft_deleted
        FROM products
    ");

    $invNonZeroTrashed = DB::selectOne("
        SELECT COUNT(*) cnt
        FROM inventory_stocks
        WHERE deleted_at IS NOT NULL AND (qty_available <> 0 OR qty_reserved <> 0)
    ")->cnt;

    echo "\nApplied (in transaction):\n";
    echo "  Tier A deactivated + soft-deleted : $updatedA products\n";
    echo "  Tier A zero-stock rows soft-deleted: $deletedInvA rows\n";
    echo "  Tier B deactivated only           : $updatedB products\n";
    echo "  Tier C untouched (hold)           : " . count($tierCIds) . " products\n";
    echo "After products : " . json_encode($after) . "\n";
    echo "Integrity check (nonzero inventory_stocks trashed): $invNonZeroTrashed\n";

    if ($invNonZeroTrashed > 0) {
        throw new RuntimeException("Non-zero inventory stock was marked deleted!");
    }

    if ($isExecute) {
        DB::commit();
        echo "\n[COMMITTED] Production cleanup executed successfully.\n";
    } else {
        DB::rollBack();
        echo "\n[ROLLED BACK] Dry-run completed cleanly with 0 persisted changes.\n";
    }
} catch (Throwable $e) {
    DB::rollBack();
    fwrite(STDERR, "ERROR: " . $e->getMessage() . "\n");
    exit(1);
}
