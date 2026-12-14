<?php

declare(strict_types=1);

/**
 * Sinkronisasi Bagian C.2 — 149 Piutang (150 CustomerReceipt dari V1 dtm_sales_payment, Rp 699.318.950,00) ke V2 Production.
 *
 * Sumber: u421339084_duabelas (dtm_sales_payment id > 84414, status Lunas, sale_date <= 2026-12-07) yang di V2 masih terbuka.
 * Mode default: --dry-run (READ-ONLY). Gunakan --execute hanya setelah backup DB terbaru & konfirmasi hasil dry-run.
 */

$basePath = is_file(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : getcwd();
require $basePath . '/vendor/autoload.php';
$app = require $basePath . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Enums\PaymentStatus;
use App\Models\AccountReceivable;
use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\CustomerReceipt;
use App\Models\CustomerReceiptItem;
use App\Models\Invoice;
use App\Observers\CustomerReceiptObserver;
use App\Services\LedgerPostingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$args = array_slice($argv ?? [], 1);
$execute = in_array('--execute', $args, true);
$actorId = 2; // Super Admin

foreach ($args as $arg) {
    if (str_starts_with($arg, '--actor=')) {
        $actorId = (int) substr($arg, strlen('--actor='));
    }
}

$cabangId = 2; // DUTA - PT DUTA TUNGGAL
$bankCoaCode = '1112.01.01'; // BANK BCA - OPERASIONAL (id=253)

// 150 baris pembayaran V1 (149 faktur unik) hasil audit langsung u421339084_duabelas vs V2 Production
$items = [
    ['sp_id' => 84545, 'sale_id' => 49909, 'ref_no' => 'SL20260820-NXBA', 'payment_date' => '2026-12-09', 'payment_type' => 'Giro', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/FD 429399', 'v1_amount' => 24423300.00, 'cn_expected' => 0.00, 'apply_amount' => 24423300.00],
    ['sp_id' => 84546, 'sale_id' => 49878, 'ref_no' => 'SL20260819-V86S', 'payment_date' => '2026-12-09', 'payment_type' => 'Giro', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/FD 429399', 'v1_amount' => 21392000.00, 'cn_expected' => 0.00, 'apply_amount' => 21392000.00],
    ['sp_id' => 84547, 'sale_id' => 49743, 'ref_no' => 'SL20260815-B5EA', 'payment_date' => '2026-12-09', 'payment_type' => 'Giro', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/FD 429399', 'v1_amount' => 28293800.00, 'cn_expected' => 2232000.00, 'apply_amount' => 26061800.00],
    ['sp_id' => 84671, 'sale_id' => 53144, 'ref_no' => 'SL20261017-PWLV', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 491182.00, 'cn_expected' => 0.00, 'apply_amount' => 491182.00],
    ['sp_id' => 84673, 'sale_id' => 53147, 'ref_no' => 'SL20261017-ILFJ', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1711355.00, 'cn_expected' => 0.00, 'apply_amount' => 1711355.00],
    ['sp_id' => 84674, 'sale_id' => 53151, 'ref_no' => 'SL20261017-NJB5', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 170642.00, 'cn_expected' => 0.00, 'apply_amount' => 170642.00],
    ['sp_id' => 84675, 'sale_id' => 53156, 'ref_no' => 'SL20261017-S6KM', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 2435257.00, 'cn_expected' => 0.00, 'apply_amount' => 2435257.00],
    ['sp_id' => 84678, 'sale_id' => 53160, 'ref_no' => 'SL20261017-SEPR', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 425250.00, 'cn_expected' => 0.00, 'apply_amount' => 425250.00],
    ['sp_id' => 84679, 'sale_id' => 53161, 'ref_no' => 'SL20261017-BC5E', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 204989.00, 'cn_expected' => 0.00, 'apply_amount' => 204989.00],
    ['sp_id' => 84681, 'sale_id' => 53182, 'ref_no' => 'SL20261019-673Y', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1847768.00, 'cn_expected' => 0.00, 'apply_amount' => 1847768.00],
    ['sp_id' => 84682, 'sale_id' => 53179, 'ref_no' => 'SL20261019-1871', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 407858.00, 'cn_expected' => 0.00, 'apply_amount' => 407858.00],
    ['sp_id' => 84683, 'sale_id' => 53189, 'ref_no' => 'SL20261019-QMUT', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 610110.00, 'cn_expected' => 0.00, 'apply_amount' => 610110.00],
    ['sp_id' => 84684, 'sale_id' => 53191, 'ref_no' => 'SL20261019-21MF', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 398277.00, 'cn_expected' => 0.00, 'apply_amount' => 398277.00],
    ['sp_id' => 84685, 'sale_id' => 53196, 'ref_no' => 'SL20261019-6NDC', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1014443.00, 'cn_expected' => 0.00, 'apply_amount' => 1014443.00],
    ['sp_id' => 84686, 'sale_id' => 53217, 'ref_no' => 'SL20261019-A0A3', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 3148808.00, 'cn_expected' => 0.00, 'apply_amount' => 3148808.00],
    ['sp_id' => 84687, 'sale_id' => 53221, 'ref_no' => 'SL20261019-IDJD', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 3790657.00, 'cn_expected' => 0.00, 'apply_amount' => 3790657.00],
    ['sp_id' => 84689, 'sale_id' => 53223, 'ref_no' => 'SL20261019-80SQ', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1525392.00, 'cn_expected' => 0.00, 'apply_amount' => 1525392.00],
    ['sp_id' => 84690, 'sale_id' => 53229, 'ref_no' => 'SL20261019-RZYS', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 116752.00, 'cn_expected' => 0.00, 'apply_amount' => 116752.00],
    ['sp_id' => 84691, 'sale_id' => 53231, 'ref_no' => 'SL20261019-5Z6V', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 610110.00, 'cn_expected' => 0.00, 'apply_amount' => 610110.00],
    ['sp_id' => 84693, 'sale_id' => 53232, 'ref_no' => 'SL20261019-ADT6', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 658885.00, 'cn_expected' => 0.00, 'apply_amount' => 658885.00],
    ['sp_id' => 84694, 'sale_id' => 53234, 'ref_no' => 'SL20261019-DQ39', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 29188.00, 'cn_expected' => 0.00, 'apply_amount' => 29188.00],
    ['sp_id' => 84695, 'sale_id' => 53239, 'ref_no' => 'SL20261019-QCAE', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 5910016.00, 'cn_expected' => 0.00, 'apply_amount' => 5910016.00],
    ['sp_id' => 84697, 'sale_id' => 53253, 'ref_no' => 'SL20261020-2JFE', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 308686.00, 'cn_expected' => 0.00, 'apply_amount' => 308686.00],
    ['sp_id' => 84698, 'sale_id' => 53271, 'ref_no' => 'SL20261020-QBE7', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 4263434.00, 'cn_expected' => 0.00, 'apply_amount' => 4263434.00],
    ['sp_id' => 84699, 'sale_id' => 53272, 'ref_no' => 'SL20261020-AA0V', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 742560.00, 'cn_expected' => 0.00, 'apply_amount' => 742560.00],
    ['sp_id' => 84700, 'sale_id' => 53283, 'ref_no' => 'SL20261020-0L62', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1124853.00, 'cn_expected' => 0.00, 'apply_amount' => 1124853.00],
    ['sp_id' => 84701, 'sale_id' => 53294, 'ref_no' => 'SL20261020-1T6G', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 9173204.00, 'cn_expected' => 0.00, 'apply_amount' => 9173204.00],
    ['sp_id' => 84702, 'sale_id' => 53295, 'ref_no' => 'SL20261020-DQ2U', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 31331913.00, 'cn_expected' => 359916.00, 'apply_amount' => 30971997.00],
    ['sp_id' => 84703, 'sale_id' => 53298, 'ref_no' => 'SL20261020-3WPY', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 127721.00, 'cn_expected' => 0.00, 'apply_amount' => 127721.00],
    ['sp_id' => 84704, 'sale_id' => 52726, 'ref_no' => 'SL20261012-Y90Y', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 156790746.00, 'cn_expected' => 0.00, 'apply_amount' => 156790746.00],
    ['sp_id' => 84705, 'sale_id' => 53305, 'ref_no' => 'SL20261020-LX7M', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 50261.00, 'cn_expected' => 0.00, 'apply_amount' => 50261.00],
    ['sp_id' => 84706, 'sale_id' => 53309, 'ref_no' => 'SL20261020-QWG7', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 14040000.00, 'cn_expected' => 0.00, 'apply_amount' => 14040000.00],
    ['sp_id' => 84707, 'sale_id' => 53317, 'ref_no' => 'SL20261020-JV9C', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 2149613.00, 'cn_expected' => 0.00, 'apply_amount' => 2149613.00],
    ['sp_id' => 84708, 'sale_id' => 53330, 'ref_no' => 'SL20261021-EP68', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 4054050.00, 'cn_expected' => 0.00, 'apply_amount' => 4054050.00],
    ['sp_id' => 84709, 'sale_id' => 53331, 'ref_no' => 'SL20261021-TYL1', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1028148.00, 'cn_expected' => 0.00, 'apply_amount' => 1028148.00],
    ['sp_id' => 84710, 'sale_id' => 53333, 'ref_no' => 'SL20261021-T9V2', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 3956594.00, 'cn_expected' => 0.00, 'apply_amount' => 3956594.00],
    ['sp_id' => 84712, 'sale_id' => 53338, 'ref_no' => 'SL20261021-CFAC', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 50350.00, 'cn_expected' => 0.00, 'apply_amount' => 50350.00],
    ['sp_id' => 84713, 'sale_id' => 53349, 'ref_no' => 'SL20261021-VKG3', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 339828.00, 'cn_expected' => 0.00, 'apply_amount' => 339828.00],
    ['sp_id' => 84714, 'sale_id' => 53354, 'ref_no' => 'SL20261021-1P5F', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 146402.00, 'cn_expected' => 0.00, 'apply_amount' => 146402.00],
    ['sp_id' => 84715, 'sale_id' => 53360, 'ref_no' => 'SL20261021-D7KX', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 463133.00, 'cn_expected' => 0.00, 'apply_amount' => 463133.00],
    ['sp_id' => 84716, 'sale_id' => 53363, 'ref_no' => 'SL20261021-1DR6', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 383570.00, 'cn_expected' => 0.00, 'apply_amount' => 383570.00],
    ['sp_id' => 84717, 'sale_id' => 53364, 'ref_no' => 'SL20261021-38TZ', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 753557.00, 'cn_expected' => 0.00, 'apply_amount' => 753557.00],
    ['sp_id' => 84718, 'sale_id' => 53366, 'ref_no' => 'SL20261021-9CYB', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 895983.00, 'cn_expected' => 0.00, 'apply_amount' => 895983.00],
    ['sp_id' => 84719, 'sale_id' => 53367, 'ref_no' => 'SL20261021-0SYO', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 7746653.00, 'cn_expected' => 0.00, 'apply_amount' => 7746653.00],
    ['sp_id' => 84720, 'sale_id' => 53370, 'ref_no' => 'SL20261021-VEJA', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1895887.00, 'cn_expected' => 0.00, 'apply_amount' => 1895887.00],
    ['sp_id' => 84721, 'sale_id' => 53377, 'ref_no' => 'SL20261021-WB5Z', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 2086338.00, 'cn_expected' => 0.00, 'apply_amount' => 2086338.00],
    ['sp_id' => 84722, 'sale_id' => 53382, 'ref_no' => 'SL20261021-PPA2', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 3311730.00, 'cn_expected' => 0.00, 'apply_amount' => 3311730.00],
    ['sp_id' => 84723, 'sale_id' => 53388, 'ref_no' => 'SL20261021-6NAB', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1113235.00, 'cn_expected' => 0.00, 'apply_amount' => 1113235.00],
    ['sp_id' => 84724, 'sale_id' => 53395, 'ref_no' => 'SL20261021-0VVC', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1040115.00, 'cn_expected' => 0.00, 'apply_amount' => 1040115.00],
    ['sp_id' => 84725, 'sale_id' => 53401, 'ref_no' => 'SL20261021-4I9N', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 305055.00, 'cn_expected' => 0.00, 'apply_amount' => 305055.00],
    ['sp_id' => 84726, 'sale_id' => 53405, 'ref_no' => 'SL20261021-T7QA', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 229522.00, 'cn_expected' => 0.00, 'apply_amount' => 229522.00],
    ['sp_id' => 84727, 'sale_id' => 53409, 'ref_no' => 'SL20261022-SAR7', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 631060.00, 'cn_expected' => 0.00, 'apply_amount' => 631060.00],
    ['sp_id' => 84728, 'sale_id' => 53416, 'ref_no' => 'SL20261022-OVSE', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 979709.00, 'cn_expected' => 0.00, 'apply_amount' => 979709.00],
    ['sp_id' => 84730, 'sale_id' => 53437, 'ref_no' => 'SL20261022-U483', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 8641077.00, 'cn_expected' => 0.00, 'apply_amount' => 8641077.00],
    ['sp_id' => 84732, 'sale_id' => 53443, 'ref_no' => 'SL20261022-ITZ6', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 60956.00, 'cn_expected' => 0.00, 'apply_amount' => 60956.00],
    ['sp_id' => 84734, 'sale_id' => 53449, 'ref_no' => 'SL20261022-EXLF', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 68543.00, 'cn_expected' => 0.00, 'apply_amount' => 68543.00],
    ['sp_id' => 84735, 'sale_id' => 53457, 'ref_no' => 'SL20261022-VCXV', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 24948.00, 'cn_expected' => 0.00, 'apply_amount' => 24948.00],
    ['sp_id' => 84737, 'sale_id' => 53461, 'ref_no' => 'SL20261022-LOWM', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 25988.00, 'cn_expected' => 0.00, 'apply_amount' => 25988.00],
    ['sp_id' => 84738, 'sale_id' => 53466, 'ref_no' => 'SL20261022-UMIE', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 989010.00, 'cn_expected' => 0.00, 'apply_amount' => 989010.00],
    ['sp_id' => 84740, 'sale_id' => 53471, 'ref_no' => 'SL20261022-C95M', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 305055.00, 'cn_expected' => 0.00, 'apply_amount' => 305055.00],
    ['sp_id' => 84742, 'sale_id' => 53475, 'ref_no' => 'SL20261022-UPMN', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 17677754.00, 'cn_expected' => 0.00, 'apply_amount' => 17677754.00],
    ['sp_id' => 84743, 'sale_id' => 53488, 'ref_no' => 'SL20261023-SXTF', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 414169.00, 'cn_expected' => 0.00, 'apply_amount' => 414169.00],
    ['sp_id' => 84745, 'sale_id' => 53490, 'ref_no' => 'SL20261023-WTWO', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 405405.00, 'cn_expected' => 0.00, 'apply_amount' => 405405.00],
    ['sp_id' => 84746, 'sale_id' => 53505, 'ref_no' => 'SL20261023-LT4B', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 143550.00, 'cn_expected' => 0.00, 'apply_amount' => 143550.00],
    ['sp_id' => 84748, 'sale_id' => 53520, 'ref_no' => 'SL20261023-6O60', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 179820.00, 'cn_expected' => 0.00, 'apply_amount' => 179820.00],
    ['sp_id' => 84749, 'sale_id' => 53523, 'ref_no' => 'SL20261023-EAGL', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 17785785.00, 'cn_expected' => 0.00, 'apply_amount' => 17785785.00],
    ['sp_id' => 84751, 'sale_id' => 53530, 'ref_no' => 'SL20261023-3ZO4', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 31093.00, 'cn_expected' => 0.00, 'apply_amount' => 31093.00],
    ['sp_id' => 84757, 'sale_id' => 53158, 'ref_no' => 'SL20261017-79SK', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 142094.00, 'cn_expected' => 0.00, 'apply_amount' => 142094.00],
    ['sp_id' => 84762, 'sale_id' => 53532, 'ref_no' => 'SL20261023-FW5Q', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 5278445.00, 'cn_expected' => 3712800.00, 'apply_amount' => 1565645.00],
    ['sp_id' => 84830, 'sale_id' => 53525, 'ref_no' => 'SL20261023-AM8C', 'payment_date' => '2026-12-09', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 2320025.00, 'cn_expected' => 0.00, 'apply_amount' => 2320025.00],
    ['sp_id' => 84831, 'sale_id' => 53525, 'ref_no' => 'SL20261023-AM8C', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0689095889', 'v1_amount' => 440630.00, 'cn_expected' => 0.00, 'apply_amount' => 440630.00],
    ['sp_id' => 84832, 'sale_id' => 53533, 'ref_no' => 'SL20261023-0ILN', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 4692187.00, 'cn_expected' => 3148230.00, 'apply_amount' => 1543957.00],
    ['sp_id' => 84833, 'sale_id' => 53536, 'ref_no' => 'SL20261023-9K0V', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 209430.00, 'cn_expected' => 0.00, 'apply_amount' => 209430.00],
    ['sp_id' => 84834, 'sale_id' => 53559, 'ref_no' => 'SL20261024-VWCB', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 16108521.00, 'cn_expected' => 0.00, 'apply_amount' => 16108521.00],
    ['sp_id' => 84835, 'sale_id' => 53557, 'ref_no' => 'SL20261024-LGFV', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1770693.00, 'cn_expected' => 0.00, 'apply_amount' => 1770693.00],
    ['sp_id' => 84836, 'sale_id' => 53556, 'ref_no' => 'SL20261024-B7DI', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 149941.00, 'cn_expected' => 0.00, 'apply_amount' => 149941.00],
    ['sp_id' => 84838, 'sale_id' => 53584, 'ref_no' => 'SL20261024-KRYP', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 278721.00, 'cn_expected' => 0.00, 'apply_amount' => 278721.00],
    ['sp_id' => 84839, 'sale_id' => 53591, 'ref_no' => 'SL20261026-7WHZ', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 463508.00, 'cn_expected' => 0.00, 'apply_amount' => 463508.00],
    ['sp_id' => 84840, 'sale_id' => 53593, 'ref_no' => 'SL20261026-46ZG', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 40298.00, 'cn_expected' => 0.00, 'apply_amount' => 40298.00],
    ['sp_id' => 84841, 'sale_id' => 53594, 'ref_no' => 'SL20261026-KLLX', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1295715.00, 'cn_expected' => 0.00, 'apply_amount' => 1295715.00],
    ['sp_id' => 84842, 'sale_id' => 53599, 'ref_no' => 'SL20261026-QXGT', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 179820.00, 'cn_expected' => 0.00, 'apply_amount' => 179820.00],
    ['sp_id' => 84843, 'sale_id' => 53595, 'ref_no' => 'SL20261026-HX6T', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 628292.00, 'cn_expected' => 0.00, 'apply_amount' => 628292.00],
    ['sp_id' => 84844, 'sale_id' => 53609, 'ref_no' => 'SL20261026-N1EY', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 5110735.00, 'cn_expected' => 0.00, 'apply_amount' => 5110735.00],
    ['sp_id' => 84845, 'sale_id' => 53604, 'ref_no' => 'SL20261026-GQC0', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 184800.00, 'cn_expected' => 0.00, 'apply_amount' => 184800.00],
    ['sp_id' => 84846, 'sale_id' => 53629, 'ref_no' => 'SL20261026-UMM8', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 10126620.00, 'cn_expected' => 0.00, 'apply_amount' => 10126620.00],
    ['sp_id' => 84847, 'sale_id' => 53630, 'ref_no' => 'SL20261026-HAGX', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 305055.00, 'cn_expected' => 0.00, 'apply_amount' => 305055.00],
    ['sp_id' => 84848, 'sale_id' => 53631, 'ref_no' => 'SL20261026-R5S9', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 3873326.00, 'cn_expected' => 0.00, 'apply_amount' => 3873326.00],
    ['sp_id' => 84849, 'sale_id' => 53636, 'ref_no' => 'SL20261026-RD6Y', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 337032.00, 'cn_expected' => 0.00, 'apply_amount' => 337032.00],
    ['sp_id' => 84850, 'sale_id' => 53644, 'ref_no' => 'SL20261026-SFBA', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 430776.00, 'cn_expected' => 0.00, 'apply_amount' => 430776.00],
    ['sp_id' => 84851, 'sale_id' => 53652, 'ref_no' => 'SL20261026-JHWM', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1132875.00, 'cn_expected' => 0.00, 'apply_amount' => 1132875.00],
    ['sp_id' => 84852, 'sale_id' => 53654, 'ref_no' => 'SL20261026-G6EB', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 3956594.00, 'cn_expected' => 0.00, 'apply_amount' => 3956594.00],
    ['sp_id' => 84853, 'sale_id' => 53662, 'ref_no' => 'SL20261027-A1CW', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 547362.00, 'cn_expected' => 0.00, 'apply_amount' => 547362.00],
    ['sp_id' => 84854, 'sale_id' => 53663, 'ref_no' => 'SL20261027-AHAI', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1103910.00, 'cn_expected' => 0.00, 'apply_amount' => 1103910.00],
    ['sp_id' => 84855, 'sale_id' => 53677, 'ref_no' => 'SL20261027-R9I1', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 2046361.00, 'cn_expected' => 0.00, 'apply_amount' => 2046361.00],
    ['sp_id' => 84856, 'sale_id' => 53678, 'ref_no' => 'SL20261027-RECJ', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 94050.00, 'cn_expected' => 0.00, 'apply_amount' => 94050.00],
    ['sp_id' => 84857, 'sale_id' => 53679, 'ref_no' => 'SL20261027-D8Z6', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 21979.00, 'cn_expected' => 0.00, 'apply_amount' => 21979.00],
    ['sp_id' => 84858, 'sale_id' => 53689, 'ref_no' => 'SL20261027-79MH', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 959486.00, 'cn_expected' => 0.00, 'apply_amount' => 959486.00],
    ['sp_id' => 84859, 'sale_id' => 53697, 'ref_no' => 'SL20261027-BBT0', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 32536926.00, 'cn_expected' => 0.00, 'apply_amount' => 32536926.00],
    ['sp_id' => 84860, 'sale_id' => 53699, 'ref_no' => 'SL20261027-YAX2', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 74714.00, 'cn_expected' => 0.00, 'apply_amount' => 74714.00],
    ['sp_id' => 84861, 'sale_id' => 53716, 'ref_no' => 'SL20261027-A5E1', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 860310.00, 'cn_expected' => 0.00, 'apply_amount' => 860310.00],
    ['sp_id' => 84862, 'sale_id' => 53722, 'ref_no' => 'SL20261027-5VE3', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 26047.00, 'cn_expected' => 0.00, 'apply_amount' => 26047.00],
    ['sp_id' => 84863, 'sale_id' => 53723, 'ref_no' => 'SL20261027-YIAF', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 6130931.00, 'cn_expected' => 0.00, 'apply_amount' => 6130931.00],
    ['sp_id' => 84864, 'sale_id' => 53726, 'ref_no' => 'SL20261027-IU7N', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 33822240.00, 'cn_expected' => 0.00, 'apply_amount' => 33822240.00],
    ['sp_id' => 84866, 'sale_id' => 53729, 'ref_no' => 'SL20261027-BQNU', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 11347860.00, 'cn_expected' => 0.00, 'apply_amount' => 11347860.00],
    ['sp_id' => 84867, 'sale_id' => 53741, 'ref_no' => 'SL20261028-RSW5', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 54990.00, 'cn_expected' => 0.00, 'apply_amount' => 54990.00],
    ['sp_id' => 84868, 'sale_id' => 53748, 'ref_no' => 'SL20261028-9OK3', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1606517.00, 'cn_expected' => 0.00, 'apply_amount' => 1606517.00],
    ['sp_id' => 84869, 'sale_id' => 53786, 'ref_no' => 'SL20261028-VX6Q', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 35240.00, 'cn_expected' => 0.00, 'apply_amount' => 35240.00],
    ['sp_id' => 84870, 'sale_id' => 53790, 'ref_no' => 'SL20261028-28B3', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 90959.00, 'cn_expected' => 0.00, 'apply_amount' => 90959.00],
    ['sp_id' => 84873, 'sale_id' => 53793, 'ref_no' => 'SL20261028-E63Y', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 23681427.00, 'cn_expected' => 0.00, 'apply_amount' => 23681427.00],
    ['sp_id' => 84876, 'sale_id' => 53795, 'ref_no' => 'SL20261028-Y1GX', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 499500.00, 'cn_expected' => 0.00, 'apply_amount' => 499500.00],
    ['sp_id' => 84877, 'sale_id' => 53801, 'ref_no' => 'SL20261028-6FZ9', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 16018776.00, 'cn_expected' => 0.00, 'apply_amount' => 16018776.00],
    ['sp_id' => 84878, 'sale_id' => 53803, 'ref_no' => 'SL20261028-HQXQ', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 510154.00, 'cn_expected' => 0.00, 'apply_amount' => 510154.00],
    ['sp_id' => 84879, 'sale_id' => 53809, 'ref_no' => 'SL20261028-CST1', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 295707.00, 'cn_expected' => 0.00, 'apply_amount' => 295707.00],
    ['sp_id' => 84880, 'sale_id' => 53816, 'ref_no' => 'SL20261028-IBHA', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 217716.00, 'cn_expected' => 0.00, 'apply_amount' => 217716.00],
    ['sp_id' => 84881, 'sale_id' => 53824, 'ref_no' => 'SL20261029-VXR6', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 175127.00, 'cn_expected' => 0.00, 'apply_amount' => 175127.00],
    ['sp_id' => 84882, 'sale_id' => 53830, 'ref_no' => 'SL20261029-ER3T', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1429237.00, 'cn_expected' => 0.00, 'apply_amount' => 1429237.00],
    ['sp_id' => 84883, 'sale_id' => 53829, 'ref_no' => 'SL20261029-OCSQ', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 2321460.00, 'cn_expected' => 0.00, 'apply_amount' => 2321460.00],
    ['sp_id' => 84884, 'sale_id' => 53832, 'ref_no' => 'SL20261029-R8XV', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 207900.00, 'cn_expected' => 0.00, 'apply_amount' => 207900.00],
    ['sp_id' => 84885, 'sale_id' => 53837, 'ref_no' => 'SL20261029-BBIM', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 5455938.00, 'cn_expected' => 0.00, 'apply_amount' => 5455938.00],
    ['sp_id' => 84887, 'sale_id' => 53839, 'ref_no' => 'SL20261029-7NGP', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 274815.00, 'cn_expected' => 0.00, 'apply_amount' => 274815.00],
    ['sp_id' => 84888, 'sale_id' => 53842, 'ref_no' => 'SL20261029-X85I', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 23500769.00, 'cn_expected' => 0.00, 'apply_amount' => 23500769.00],
    ['sp_id' => 84889, 'sale_id' => 53853, 'ref_no' => 'SL20261029-JW2D', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 83874.00, 'cn_expected' => 0.00, 'apply_amount' => 83874.00],
    ['sp_id' => 84890, 'sale_id' => 53852, 'ref_no' => 'SL20261029-O2RB', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1762621.00, 'cn_expected' => 0.00, 'apply_amount' => 1762621.00],
    ['sp_id' => 84891, 'sale_id' => 53862, 'ref_no' => 'SL20261029-R809', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 149936.00, 'cn_expected' => 0.00, 'apply_amount' => 149936.00],
    ['sp_id' => 84893, 'sale_id' => 53865, 'ref_no' => 'SL20261029-PJSF', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 22253.00, 'cn_expected' => 0.00, 'apply_amount' => 22253.00],
    ['sp_id' => 84894, 'sale_id' => 53868, 'ref_no' => 'SL20261029-E2XF', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 98914.00, 'cn_expected' => 0.00, 'apply_amount' => 98914.00],
    ['sp_id' => 84895, 'sale_id' => 53870, 'ref_no' => 'SL20261029-UU2U', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 359640.00, 'cn_expected' => 0.00, 'apply_amount' => 359640.00],
    ['sp_id' => 84896, 'sale_id' => 53877, 'ref_no' => 'SL20261029-828S', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1977152.00, 'cn_expected' => 0.00, 'apply_amount' => 1977152.00],
    ['sp_id' => 84897, 'sale_id' => 53890, 'ref_no' => 'SL20261030-Y9UJ', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 179117.00, 'cn_expected' => 0.00, 'apply_amount' => 179117.00],
    ['sp_id' => 84898, 'sale_id' => 53891, 'ref_no' => 'SL20261030-OMS4', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 96723.00, 'cn_expected' => 0.00, 'apply_amount' => 96723.00],
    ['sp_id' => 84900, 'sale_id' => 53892, 'ref_no' => 'SL20261030-VSDI', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 458420.00, 'cn_expected' => 0.00, 'apply_amount' => 458420.00],
    ['sp_id' => 84901, 'sale_id' => 53894, 'ref_no' => 'SL20261030-OY1L', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 96553.00, 'cn_expected' => 0.00, 'apply_amount' => 96553.00],
    ['sp_id' => 84902, 'sale_id' => 53903, 'ref_no' => 'SL20261030-NLYG', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1755000.00, 'cn_expected' => 0.00, 'apply_amount' => 1755000.00],
    ['sp_id' => 84903, 'sale_id' => 53912, 'ref_no' => 'SL20261030-AK9E', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 2136321.00, 'cn_expected' => 0.00, 'apply_amount' => 2136321.00],
    ['sp_id' => 84905, 'sale_id' => 53910, 'ref_no' => 'SL20261030-E8M9', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 2149616.00, 'cn_expected' => 0.00, 'apply_amount' => 2149616.00],
    ['sp_id' => 84906, 'sale_id' => 53917, 'ref_no' => 'SL20261030-GVXP', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 46154.00, 'cn_expected' => 0.00, 'apply_amount' => 46154.00],
    ['sp_id' => 84908, 'sale_id' => 53927, 'ref_no' => 'SL20261030-79SF', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 195307.00, 'cn_expected' => 0.00, 'apply_amount' => 195307.00],
    ['sp_id' => 84909, 'sale_id' => 53928, 'ref_no' => 'SL20261030-ARAT', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 111265.00, 'cn_expected' => 0.00, 'apply_amount' => 111265.00],
    ['sp_id' => 84910, 'sale_id' => 53939, 'ref_no' => 'SL20261030-3WBZ', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 305055.00, 'cn_expected' => 0.00, 'apply_amount' => 305055.00],
    ['sp_id' => 84911, 'sale_id' => 53940, 'ref_no' => 'SL20261030-FN13', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 46154.00, 'cn_expected' => 0.00, 'apply_amount' => 46154.00],
    ['sp_id' => 84912, 'sale_id' => 53943, 'ref_no' => 'SL20261030-QH6R', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 891000.00, 'cn_expected' => 0.00, 'apply_amount' => 891000.00],
    ['sp_id' => 84913, 'sale_id' => 53945, 'ref_no' => 'SL20261030-0FOR', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 1711017.00, 'cn_expected' => 0.00, 'apply_amount' => 1711017.00],
    ['sp_id' => 84914, 'sale_id' => 53952, 'ref_no' => 'SL20261030-AN47', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 428175.00, 'cn_expected' => 0.00, 'apply_amount' => 428175.00],
    ['sp_id' => 84915, 'sale_id' => 53957, 'ref_no' => 'SL20261030-LL2P', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 977018.00, 'cn_expected' => 0.00, 'apply_amount' => 977018.00],
    ['sp_id' => 84916, 'sale_id' => 53976, 'ref_no' => 'SL20261031-WS5R', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 49185.00, 'cn_expected' => 0.00, 'apply_amount' => 49185.00],
    ['sp_id' => 84917, 'sale_id' => 53986, 'ref_no' => 'SL20261031-V3OB', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 9356.00, 'cn_expected' => 0.00, 'apply_amount' => 9356.00],
    ['sp_id' => 84918, 'sale_id' => 53987, 'ref_no' => 'SL20261031-39UR', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 620024.00, 'cn_expected' => 0.00, 'apply_amount' => 620024.00],
    ['sp_id' => 84919, 'sale_id' => 53999, 'ref_no' => 'SL20261031-TZHI', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 16351.00, 'cn_expected' => 0.00, 'apply_amount' => 16351.00],
    ['sp_id' => 84920, 'sale_id' => 54001, 'ref_no' => 'SL20261031-KMJU', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 68404126.00, 'cn_expected' => 0.00, 'apply_amount' => 68404126.00],
    ['sp_id' => 84921, 'sale_id' => 54004, 'ref_no' => 'SL20261031-X1HG', 'payment_date' => '2026-12-10', 'payment_type' => 'Transfer', 'payment_bank' => 'BCA', 'payment_detail' => 'BCA/0681234569', 'v1_amount' => 347926.00, 'cn_expected' => 0.00, 'apply_amount' => 347926.00],
];

$rp = fn (float|int|string|null $n): string => number_format((float) ($n ?? 0), 2, ',', '.');

echo str_repeat('=', 86) . "\n";
echo 'SINKRON BAGIAN C.2 (149 PIUTANG / 150 PEMBAYARAN V1) | MODE: ' . ($execute ? 'EXECUTE (WRITE)' : 'DRY-RUN (READ-ONLY)') . "\n";
echo 'Waktu: ' . date('Y-m-d H:i:s') . ' | DB: ' . DB::connection()->getDatabaseName() . "\n";
echo str_repeat('=', 86) . "\n";

$cabang = DB::selectOne('SELECT id, kode, nama FROM cabangs WHERE id = ? AND deleted_at IS NULL', [$cabangId]);
$actor = DB::selectOne('SELECT id, name, email FROM users WHERE id = ?', [$actorId]);
$bankCoa = ChartOfAccount::where('code', $bankCoaCode)->whereNull('deleted_at')->first();
$arCoa = ChartOfAccount::where('code', config('coa.accounts_receivable', '1120'))->whereNull('deleted_at')->first();

if (! $cabang || ! $actor || ! $bankCoa || ! $arCoa) {
    fwrite(STDERR, "FATAL: Master cabang/actor/COA tidak lengkap.\n");
    exit(1);
}

echo "Cabang   : [{$cabang->id}] {$cabang->kode} - {$cabang->nama}\n";
echo "Actor    : [{$actor->id}] {$actor->name} ({$actor->email})\n";
echo "Bank COA : [{$bankCoa->id}] {$bankCoa->code} - {$bankCoa->name}\n";
echo "AR COA   : [{$arCoa->id}] {$arCoa->code} - {$arCoa->name}\n\n";

// Kelompokkan item menurut sale_id agar pembayaran ganda (sale 53525) tervalidasi & dieksekusi berurutan
$bySale = [];
foreach ($items as $row) {
    $bySale[$row['sale_id']][] = $row;
}

$ready = [];
$skipped = [];
$blocked = [];
$cnAdjusted = [];
$giroRows = [];
$multiSpSales = [];

foreach ($bySale as $saleId => $saleRows) {
    $invNum = 'LEGACY-INV-SO-duabelas-' . $saleId;

    $inv = DB::selectOne("
        SELECT i.id AS inv_id, i.invoice_number, i.status AS inv_status, i.total AS inv_total,
               i.currency_id, i.cabang_id, i.sale_order_id,
               ar.id AS ar_id, ar.customer_id, ar.cabang_id AS ar_cabang_id, ar.currency_id AS ar_currency_id,
               ar.total AS ar_total, ar.paid AS ar_paid, ar.remaining AS ar_rem, ar.status AS ar_status,
               c.name AS cust_name,
               (SELECT COALESCE(SUM(cn.applied_to_ar), 0)
                FROM credit_notes cn
                WHERE cn.invoice_id = i.id AND cn.deleted_at IS NULL AND cn.status = 'issued') AS cn_sum,
               (SELECT COUNT(*)
                FROM customer_receipt_items cri
                JOIN customer_receipts cr ON cr.id = cri.customer_receipt_id
                WHERE cri.deleted_at IS NULL AND cr.deleted_at IS NULL AND cr.status != 'Cancelled'
                  AND cri.invoice_id = i.id) AS active_cri_cnt
        FROM invoices i
        LEFT JOIN account_receivables ar ON ar.invoice_id = i.id AND ar.deleted_at IS NULL
        LEFT JOIN customers c ON c.id = ar.customer_id
        WHERE i.deleted_at IS NULL AND i.invoice_number = ?
    ", [$invNum]);

    if (! $inv || ! $inv->ar_id || ! $inv->customer_id) {
        foreach ($saleRows as $r) {
            $blocked[] = array_merge($r, ['reason' => "Invoice/AR/Customer {$invNum} tidak ditemukan"]);
        }
        continue;
    }
    if (in_array(strtolower((string) $inv->inv_status), ['cancelled', 'canceled'], true)) {
        foreach ($saleRows as $r) {
            $blocked[] = array_merge($r, ['reason' => "{$invNum} berstatus {$inv->inv_status}"]);
        }
        continue;
    }
    if ((int) $inv->cabang_id !== $cabangId || (int) $inv->ar_cabang_id !== $cabangId || (int) $inv->currency_id !== 1 || (int) $inv->ar_currency_id !== 1) {
        foreach ($saleRows as $r) {
            $blocked[] = array_merge($r, ['reason' => "Cabang ({$inv->cabang_id}/{$inv->ar_cabang_id}) atau Currency ({$inv->currency_id}/{$inv->ar_currency_id}) tidak cocok"]);
        }
        continue;
    }

    // Cek apakah masing-masing sp_id sudah pernah masuk di customer_receipts
    $unsynced = [];
    foreach ($saleRows as $r) {
        $spId = $r['sp_id'];
        $existingCr = DB::selectOne(
            "SELECT id, status, total_payment FROM customer_receipts WHERE deleted_at IS NULL AND status != 'Cancelled' AND (payment_reference LIKE ? OR notes LIKE ?)",
            ["V1-SP-{$spId}%", "%sp#{$spId}%"]
        );
        if ($existingCr) {
            $skipped[] = array_merge($r, ['reason' => "Sudah ada CR #{$existingCr->id} ({$existingCr->status})"]);
            continue;
        }
        $unsynced[] = $r;
    }

    if (empty($unsynced)) {
        continue;
    }

    $v2Rem = round((float) $inv->ar_rem, 2);
    if ($v2Rem <= 0.01) {
        foreach ($unsynced as $r) {
            $skipped[] = array_merge($r, ['reason' => "{$invNum} sudah Lunas di V2 (rem=0)"]);
        }
        continue;
    }

    $expectedCn = round((float) $saleRows[0]['cn_expected'], 2);
    $actualCn = round((float) $inv->cn_sum, 2);
    if (abs($actualCn - $expectedCn) > 0.01) {
        foreach ($unsynced as $r) {
            $blocked[] = array_merge($r, ['reason' => 'Perubahan Credit Note: ekspektasi ' . $rp($expectedCn) . ' vs aktual ' . $rp($actualCn)]);
        }
        continue;
    }

    // Jika seluruh SP sale ini belum tersinkron, pastikan belum ada CRI aktif lain di invoice ini
    if (count($unsynced) === count($saleRows) && (int) $inv->active_cri_cnt > 0) {
        foreach ($unsynced as $r) {
            $blocked[] = array_merge($r, ['reason' => "{$invNum} sudah memiliki {$inv->active_cri_cnt} CustomerReceiptItem aktif"]);
        }
        continue;
    }

    $sumUnsyncedApply = round(array_sum(array_column($unsynced, 'apply_amount')), 2);
    if (abs($v2Rem - $sumUnsyncedApply) > 0.01) {
        foreach ($unsynced as $r) {
            $blocked[] = array_merge($r, ['reason' => 'Selisih nominal sisa AR: sum_apply=' . $rp($sumUnsyncedApply) . ' vs V2_rem=' . $rp($v2Rem)]);
        }
        continue;
    }

    // Cek periode akuntansi terbuka untuk setiap payment_date
    $periodBlocked = false;
    foreach ($unsynced as $r) {
        try {
            AccountingPeriod::ensureDateIsOpen($r['payment_date'], $cabangId);
        } catch (\Throwable $e) {
            $blocked[] = array_merge($r, ['reason' => $e->getMessage()]);
            $periodBlocked = true;
        }
    }
    if ($periodBlocked) {
        continue;
    }

    if (count($saleRows) > 1) {
        $multiSpSales[] = $saleId;
    }

    $runningRem = $v2Rem;
    foreach ($unsynced as $idx => $r) {
        $applyAmt = round((float) $r['apply_amount'], 2);
        $runningRem = round(max(0.0, $runningRem - $applyAmt), 2);
        $targetCrStatus = ($idx === count($unsynced) - 1 && $runningRem <= 1.00) ? 'Paid' : 'Partial';
        $detailClean = trim((string) $r['payment_detail']);
        $payRef = mb_substr("V1-SP-{$r['sp_id']} | {$detailClean}", 0, 100);
        $cnNote = $actualCn > 0.01 ? (', potong CN Rp ' . $rp($actualCn)) : '';
        $notes = "Sinkron C.2 V1 sp#{$r['sp_id']} (Sale {$saleId} {$r['ref_no']}, {$r['payment_type']} {$detailClean}{$cnNote})";

        $prepared = array_merge($r, [
            'inv_id' => (int) $inv->inv_id,
            'inv_num' => $inv->invoice_number,
            'ar_id' => (int) $inv->ar_id,
            'customer_id' => (int) $inv->customer_id,
            'cust_name' => (string) $inv->cust_name,
            'v2_rem_initial' => $v2Rem,
            'actual_cn' => $actualCn,
            'target_status' => $targetCrStatus,
            'pay_ref' => $payRef,
            'notes' => $notes,
            'bank_name' => (string) ($r['payment_bank'] ?: 'BCA'),
        ]);
        $ready[] = $prepared;

        if ($actualCn > 0.01) {
            $cnAdjusted[] = $prepared;
        }
        if (strcasecmp((string) $r['payment_type'], 'Giro') === 0) {
            $giroRows[] = $prepared;
        }
    }
}

usort($ready, fn (array $a, array $b): int => [$a['payment_date'], $a['sp_id']] <=> [$b['payment_date'], $b['sp_id']]);

$totalReadyApply = array_sum(array_column($ready, 'apply_amount'));
$totalReadyV1 = array_sum(array_column($ready, 'v1_amount'));
$uniqueReadySales = count(array_unique(array_column($ready, 'sale_id')));

$byDate = [];
$byMethod = [];
foreach ($ready as $r) {
    $d = $r['payment_date'];
    $byDate[$d]['cnt'] = ($byDate[$d]['cnt'] ?? 0) + 1;
    $byDate[$d]['amt'] = ($byDate[$d]['amt'] ?? 0.0) + $r['apply_amount'];

    $m = $r['payment_type'] . ' (' . $r['payment_detail'] . ')';
    $byMethod[$m]['cnt'] = ($byMethod[$m]['cnt'] ?? 0) + 1;
    $byMethod[$m]['amt'] = ($byMethod[$m]['amt'] ?? 0.0) + $r['apply_amount'];
}
ksort($byDate);
ksort($byMethod);

echo "--- RINGKASAN VALIDASI ---\n";
echo sprintf("  READY   : %d pembayaran (%d faktur unik) | Apply V2: Rp %s (V1 Bruto: Rp %s)\n", count($ready), $uniqueReadySales, $rp($totalReadyApply), $rp($totalReadyV1));
echo sprintf("  SKIPPED : %d pembayaran\n", count($skipped));
echo sprintf("  BLOCKED : %d pembayaran\n\n", count($blocked));

if ($ready) {
    echo "--- BREAKDOWN READY PER TANGGAL & METODE ---\n";
    foreach ($byDate as $d => $info) {
        echo sprintf("  Tanggal %s : %3d pembayaran | Rp %15s\n", $d, $info['cnt'], $rp($info['amt']));
    }
    foreach ($byMethod as $m => $info) {
        echo sprintf("  Metode  %-30s : %3d pembayaran | Rp %15s\n", $m, $info['cnt'], $rp($info['amt']));
    }
    echo "\n";
}

if ($cnAdjusted) {
    echo "--- FAKTUR DENGAN POTONGAN CREDIT NOTE (4 FAKTUR, SELISIH Rp 9.452.946,00) ---\n";
    foreach ($cnAdjusted as $r) {
        echo sprintf(
            "  [CN] sp#%d | %-28s | %-28s | V1=%13s | CN=%11s | Apply V2=%13s | %s\n",
            $r['sp_id'],
            $r['inv_num'],
            substr($r['cust_name'], 0, 28),
            $rp($r['v1_amount']),
            $rp($r['actual_cn']),
            $rp($r['apply_amount']),
            $r['payment_type']
        );
    }
    echo "\n";
}

if ($giroRows) {
    echo '--- PEMBAYARAN GIRO BCA/FD 429399 (' . count($giroRows) . " FAKTUR -> COA {$bankCoaCode}) ---\n";
    foreach ($giroRows as $r) {
        echo sprintf(
            "  [GIRO] sp#%d | %-28s | %-25s | tgl=%s | Apply=%13s | CN=%11s\n",
            $r['sp_id'],
            $r['inv_num'],
            substr($r['cust_name'], 0, 25),
            $r['payment_date'],
            $rp($r['apply_amount']),
            $rp($r['actual_cn'])
        );
    }
    echo "\n";
}

if ($multiSpSales) {
    echo "--- PEMBAYARAN GANDA (1 FAKTUR, 2 BARIS V1) ---\n";
    foreach ($ready as $r) {
        if (in_array($r['sale_id'], $multiSpSales, true)) {
            echo sprintf(
                "  [MULTI] sp#%d | %-28s | tgl=%s | %-18s | Apply=%13s | StatusCR=%s\n",
                $r['sp_id'],
                $r['inv_num'],
                $r['payment_date'],
                $r['payment_detail'],
                $rp($r['apply_amount']),
                $r['target_status']
            );
        }
    }
    echo "\n";
}

if ($ready) {
    echo '--- DAFTAR LENGKAP READY (' . count($ready) . " PEMBAYARAN) ---\n";
    foreach ($ready as $r) {
        echo sprintf(
            "  [READY] sp#%d | %s | sale=%d | %-24s | %-8s | %s | %-7s | Rp %14s\n",
            $r['sp_id'],
            $r['payment_date'],
            $r['sale_id'],
            substr($r['cust_name'], 0, 24),
            $r['payment_type'],
            $r['ref_no'],
            $r['target_status'],
            $rp($r['apply_amount'])
        );
    }
    echo "\n";
}

if ($skipped) {
    echo '--- DAFTAR SKIPPED (' . count($skipped) . " ITEM) ---\n";
    foreach ($skipped as $r) {
        echo "  [SKIP] sp#{$r['sp_id']} Sale {$r['sale_id']}: {$r['reason']}\n";
    }
    echo "\n";
}

if ($blocked) {
    echo '--- DAFTAR BLOCKED (' . count($blocked) . " ITEM) ---\n";
    foreach ($blocked as $r) {
        echo "  [BLOCKED] sp#{$r['sp_id']} Sale {$r['sale_id']}: {$r['reason']}\n";
    }
    echo "\n";
}

if (count($blocked) > 0) {
    echo "PERINGATAN: Ada item BLOCKED. Investigasi sebelum eksekusi.\n";
    exit($execute ? 2 : 0);
}

if (! $execute) {
    echo "[DRY-RUN SELESAI] Tidak ada data yang diubah.\n";
    echo "Jika sudah diverifikasi & backup terbaru sudah siap, jalankan dengan flag --execute.\n";
    exit(0);
}

if (count($ready) === 0) {
    echo "[EXECUTE] Tidak ada item READY yang perlu dieksekusi.\n";
    exit(0);
}

// Urutkan eksekusi per sale_id lalu sp_id agar pembayaran bertahap (sale 53525) berurutan Partial -> Paid
$execRows = $ready;
usort($execRows, fn (array $a, array $b): int => [$a['sale_id'], $a['sp_id']] <=> [$b['sale_id'], $b['sp_id']]);

echo "--- MENJALANKAN EKSEKUSI DALAM TRANSAKSI DATABASE ---\n";
Auth::loginUsingId($actorId);

$createdIds = [];
$touchedInvIds = [];
$touchedArIds = [];

DB::transaction(function () use ($execRows, $cabangId, $bankCoa, $actorId, $totalReadyApply, &$createdIds, &$touchedInvIds, &$touchedArIds) {
    $ledger = new LedgerPostingService();

    foreach ($execRows as $r) {
        $invId = $r['inv_id'];
        $applyAmt = $r['apply_amount'];

        /** @var AccountReceivable $ar */
        $ar = AccountReceivable::where('invoice_id', $invId)->lockForUpdate()->firstOrFail();
        $inv = Invoice::withoutGlobalScopes()->whereKey($invId)->lockForUpdate()->firstOrFail();

        if ((float) $ar->remaining + 0.01 < $applyAmt) {
            throw new \RuntimeException("Sisa AR invoice {$r['inv_num']} tidak mencukupi (rem={$ar->remaining}, apply={$applyAmt})");
        }

        $receipt = CustomerReceipt::create([
            'cabang_id' => $cabangId,
            'customer_id' => $r['customer_id'],
            'invoice_id' => $invId,
            'selected_invoices' => [$invId],
            'invoice_receipts' => [(string) $invId => $applyAmt],
            'payment_date' => $r['payment_date'],
            'payment_method' => $r['payment_type'],
            'payment_reference' => $r['pay_ref'],
            'bank_name' => $r['bank_name'],
            'proof_path' => null,
            'coa_id' => $bankCoa->id,
            'total_payment' => $applyAmt,
            'total_payment_idr' => $applyAmt,
            'overpayment_amount' => 0,
            'diskon' => 0,
            'payment_adjustment' => 0,
            'notes' => $r['notes'],
            'status' => 'Draft',
            'created_by' => $actorId,
            'updated_by' => $actorId,
            'currency_id' => 1,
            'exchange_rate' => 1,
        ]);

        CustomerReceiptObserver::markArUpdatedInCreate($receipt->id);

        CustomerReceiptItem::create([
            'customer_receipt_id' => $receipt->id,
            'invoice_id' => $invId,
            'currency_id' => 1,
            'exchange_rate' => 1,
            'method' => $r['payment_type'],
            'amount' => $applyAmt,
            'amount_idr' => $applyAmt,
            'coa_id' => $bankCoa->id,
            'payment_date' => $r['payment_date'],
            'selected_invoices' => [$invId],
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);

        $newPaid = round((float) $ar->paid + $applyAmt, 2);
        $newRemaining = round(max(0.0, (float) $ar->remaining - $applyAmt), 2);
        $arRate = (float) ($ar->exchange_rate ?? 1.0);
        $arRate = $arRate > 0 ? $arRate : 1.0;

        $ar->update([
            'paid' => $newPaid,
            'remaining' => $newRemaining,
            'paid_original' => round($newPaid / $arRate, 4),
            'remaining_original' => round($newRemaining / $arRate, 4),
            'status' => $newRemaining <= 1.00 ? PaymentStatus::PAID->value : PaymentStatus::UNPAID->value,
        ]);

        if ($newRemaining <= 1.00) {
            $inv->update(['status' => Invoice::STATUS_PAID]);
            if ($ar->ageingSchedule && $ar->ageingSchedule->exists) {
                $ar->ageingSchedule->delete();
            }
            $finalReceiptStatus = 'Paid';
        } else {
            $inv->update(['status' => Invoice::STATUS_PARTIALLY_PAID]);
            $finalReceiptStatus = 'Partial';
        }

        if ($finalReceiptStatus !== $r['target_status']) {
            throw new \RuntimeException("Status akhir CR sp#{$r['sp_id']} tidak sesuai ({$finalReceiptStatus} vs {$r['target_status']})");
        }

        $receipt->recalculateTotalPayment();
        $receipt->update(['status' => $finalReceiptStatus, 'updated_by' => $actorId]);
        $ledger->postCustomerReceipt($receipt->fresh());

        $createdIds[] = $receipt->id;
        $touchedInvIds[$invId] = true;
        $touchedArIds[$ar->id] = true;
    }

    // Validasi ketat di dalam transaksi (gagal = rollback otomatis)
    $crPh = implode(',', array_fill(0, count($createdIds), '?'));
    $invList = array_keys($touchedInvIds);
    $invPh = implode(',', array_fill(0, count($invList), '?'));
    $arList = array_keys($touchedArIds);
    $arPh = implode(',', array_fill(0, count($arList), '?'));

    $arLeft = DB::selectOne(
        "SELECT COUNT(*) AS open_cnt FROM account_receivables WHERE deleted_at IS NULL AND invoice_id IN ({$invPh}) AND (remaining > 0.01 OR status != 'Lunas')",
        $invList
    );
    if ((int) $arLeft->open_cnt !== 0) {
        throw new \RuntimeException("Validasi AR gagal: masih ada {$arLeft->open_cnt} AR belum Lunas.");
    }

    $invLeft = DB::selectOne(
        "SELECT COUNT(*) AS unpaid_cnt FROM invoices WHERE deleted_at IS NULL AND id IN ({$invPh}) AND status != 'paid'",
        $invList
    );
    if ((int) $invLeft->unpaid_cnt !== 0) {
        throw new \RuntimeException("Validasi Invoice gagal: masih ada {$invLeft->unpaid_cnt} invoice belum paid.");
    }

    $ageLeft = DB::selectOne(
        "SELECT COUNT(*) AS cnt FROM ageing_schedules WHERE deleted_at IS NULL AND from_model_type = ? AND from_model_id IN ({$arPh})",
        array_merge([AccountReceivable::class], $arList)
    );
    if ((int) $ageLeft->cnt !== 0) {
        throw new \RuntimeException("Validasi AgeingSchedule gagal: masih ada {$ageLeft->cnt} baris ageing aktif.");
    }

    $jeInTx = DB::selectOne(
        "SELECT COUNT(*) AS cnt,
                SUM(CASE WHEN cabang_id != ? OR cabang_id IS NULL THEN 1 ELSE 0 END) AS bad_cabang,
                COALESCE(SUM(debit), 0) AS d,
                COALESCE(SUM(credit), 0) AS c
         FROM journal_entries
         WHERE deleted_at IS NULL AND source_type = ? AND source_id IN ({$crPh})",
        array_merge([$cabangId, CustomerReceipt::class], $createdIds)
    );
    if (
        (int) $jeInTx->cnt !== count($createdIds) * 2
        || (int) $jeInTx->bad_cabang !== 0
        || abs((float) $jeInTx->d - (float) $jeInTx->c) > 0.01
        || abs((float) $jeInTx->d - $totalReadyApply) > 0.01
    ) {
        throw new \RuntimeException("Validasi GL gagal: rows={$jeInTx->cnt}, bad_cabang={$jeInTx->bad_cabang}, D={$jeInTx->d}, C={$jeInTx->c}, expected={$totalReadyApply}");
    }
});

$crPh = implode(',', array_fill(0, count($createdIds), '?'));
$jeVerify = DB::selectOne(
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c, COALESCE(SUM(debit) - SUM(credit), 0) AS diff
     FROM journal_entries
     WHERE deleted_at IS NULL AND source_type = ? AND source_id IN ({$crPh})",
    array_merge([CustomerReceipt::class], $createdIds)
);
echo sprintf(
    "[OK] Selesai membuat %d CustomerReceipt (ID %d .. %d) untuk %d invoice.\n",
    count($createdIds),
    min($createdIds),
    max($createdIds),
    count($touchedInvIds)
);
echo sprintf(
    "     Jurnal GL: %d baris | Debit Rp %s | Kredit Rp %s | Diff Rp %s\n",
    $jeVerify->cnt,
    $rp($jeVerify->d),
    $rp($jeVerify->c),
    $rp($jeVerify->diff)
);
