<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountHead;
use App\Models\Customer;
use App\Models\Vendor;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\ReceiptsVoucher;
use App\Models\PaymentVoucher;
use App\Models\JournalVoucher;
use App\Models\ExpenseVoucher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;

class GeneralLedgerController extends Controller
{
    private function getDateColumn($table, $fallback = 'DATE(created_at)')
    {
        static $cache = [];
        $key = $table . '_' . $fallback;
        if (!isset($cache[$key])) {
            $hasDate = \Illuminate\Support\Facades\Schema::hasColumn($table, 'date');
            $hasEntryDate = \Illuminate\Support\Facades\Schema::hasColumn($table, 'entry_date');
            $hasCurrentDate = \Illuminate\Support\Facades\Schema::hasColumn($table, 'current_date');
            $hasCreatedAt = \Illuminate\Support\Facades\Schema::hasColumn($table, 'created_at');

            $parts = [];
            if ($hasDate) {
                $parts[] = "NULLIF(`date`, '')";
            }
            if ($hasEntryDate) {
                $parts[] = "NULLIF(entry_date, '')";
            }
            if ($hasCurrentDate && $fallback !== 'current_date') {
                $parts[] = "NULLIF(`current_date`, '')";
            }

            if ($fallback) {
                if ($fallback === 'current_date') {
                    $parts[] = "NULLIF(`current_date`, '')";
                } elseif (str_contains($fallback, '(') || str_contains($fallback, '`')) {
                    $parts[] = "NULLIF($fallback, '')";
                } else {
                    $parts[] = "NULLIF(`$fallback`, '')";
                }
            }

            if ($hasCreatedAt && !in_array('DATE(created_at)', $parts)) {
                $parts[] = "DATE(created_at)";
            }

            $parts = array_values(array_unique($parts));

            if (count($parts) === 1) {
                $cache[$key] = $parts[0];
            } else {
                $cache[$key] = "COALESCE(" . implode(', ', $parts) . ")";
            }
        }
        return $cache[$key];
    }

    /** Ledger report shows complete history; group scope must not hide rows or account labels. */
    private function ledgerQuery(string $modelClass)
    {
        return $modelClass::withoutGlobalScopes();
    }

    private function ensureArray($val): array
    {
        if (is_array($val)) return $val;
        if ($val === null || $val === '') return [];
        return [$val];
    }

    private function cleanNum($val): float
    {
        if (is_null($val) || $val === '') return 0.0;
        $str = str_replace(',', '', (string)$val);
        return (float)$str;
    }

    private function voucherDiscountDescription($discAccId, string $fallback = 'Discount'): string
    {
        if (!$discAccId) {
            return $fallback;
        }

        $acc = $this->ledgerQuery(Account::class)->find($discAccId);

        return $acc ? ('Discount ; ' . $acc->title) : $fallback;
    }

    private function sumVoucherDiscounts(object $voucher): float
    {
        $discountList = json_decode($voucher->discount_value ?? '', true);
        $total = 0;
        if (is_array($discountList)) {
            foreach ($discountList as $disc) {
                $total += (float) $disc;
            }
        } elseif (is_numeric($voucher->discount_value ?? null)) {
            $total = (float) $voucher->discount_value;
        }

        return $total;
    }

    /** Extract Y-m-d date string from transaction date or fallback. */
    private function ledgerDateString($val, $fallback = null): string
    {
        if ($val instanceof \DateTimeInterface) {
            return $val->format('Y-m-d');
        }
        $s = is_string($val) ? trim($val) : '';
        if ($s !== '' && $s !== 'null') {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m)) {
                return $m[1];
            }
            $ts = strtotime($s);
            if ($ts !== false) {
                return date('Y-m-d', $ts);
            }
        }
        if ($fallback instanceof \DateTimeInterface) {
            return $fallback->format('Y-m-d');
        }
        $fb = is_string($fallback) ? trim($fallback) : '';
        if ($fb !== '' && $fb !== 'null') {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $fb, $m)) {
                return $m[1];
            }
            $ts = strtotime($fb);
            if ($ts !== false) {
                return date('Y-m-d', $ts);
            }
        }
        return '9999-12-31';
    }

    /**
     * Details report:
     * 1. Date wise (transaction entry date ascending)
     * 2. Entry come first come (created_at timestamp ascending)
     */
    private function sortLedgerDetailsByCreatedAt(array &$transactions): void
    {
        usort($transactions, function ($a, $b) {
            $dateA = $this->ledgerDateString($a['date'] ?? null, $a['created_at'] ?? null);
            $dateB = $this->ledgerDateString($b['date'] ?? null, $b['created_at'] ?? null);
            if ($dateA !== $dateB) {
                return strcmp($dateA, $dateB);
            }

            $timeA = $this->ledgerSortTime($a['created_at'] ?? null);
            $timeB = $this->ledgerSortTime($b['created_at'] ?? null);
            if ($timeA !== $timeB) {
                return $timeA <=> $timeB;
            }

            $prioA = (int)($a['priority'] ?? 60);
            $prioB = (int)($b['priority'] ?? 60);
            if ($prioA !== $prioB) {
                return $prioA <=> $prioB;
            }

            $idA = $a['id'] ?? 0;
            $idB = $b['id'] ?? 0;
            if (is_numeric($idA) && is_numeric($idB)) {
                return $idA <=> $idB;
            }

            return strcmp((string)$idA, (string)$idB);
        });
    }

    /** Unix timestamp for ledger sort; missing/invalid times sort last. */
    private function ledgerSortTime($value): int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (empty($value)) {
            return PHP_INT_MAX;
        }
        $ts = strtotime((string)$value);

        return ($ts !== false) ? $ts : PHP_INT_MAX;
    }

    /**
     * Sort time for header documents. SaleReturn has no created_at column — use item created_at.
     */
    private function documentSortTimestamp($model, ?string $fallbackDate = null)
    {
        if (!empty($model->created_at)) {
            return $model->created_at;
        }
        if (!empty($model->updated_at)) {
            return $model->updated_at;
        }
        if (isset($model->items) && $model->items->isNotEmpty()) {
            $itemTime = $model->items
                ->filter(fn ($item) => !empty($item->created_at))
                ->sortBy('created_at')
                ->first();
            if ($itemTime) {
                return $itemTime->created_at;
            }
        }
        $date = $fallbackDate ?? $model->entry_date ?? $model->current_date ?? null;
        if ($date) {
            return strlen((string)$date) <= 10 ? ($date . ' 12:00:00') : $date;
        }

        return null;
    }

    private function saleReturnSortTimestamp($sr)
    {
        return $this->documentSortTimestamp($sr, $sr->entry_date ?? $sr->current_date ?? null);
    }

    /** Summary report: date → priority → invoice group → created_at → id. */
    private function sortLedgerTransactions(array &$transactions): void
    {
        usort($transactions, function ($a, $b) {
            $dateA = $this->ledgerDateString($a['date'] ?? null, $a['created_at'] ?? null);
            $dateB = $this->ledgerDateString($b['date'] ?? null, $b['created_at'] ?? null);
            if ($dateA !== $dateB) {
                return strcmp($dateA, $dateB);
            }

            $prioA = (int)($a['priority'] ?? 60);
            $prioB = (int)($b['priority'] ?? 60);
            if ($prioA !== $prioB) {
                return $prioA <=> $prioB;
            }

            $invA = (string)($a['sort_inv'] ?? '');
            $invB = (string)($b['sort_inv'] ?? '');
            if ($invA !== '' && $invB !== '' && $invA !== $invB) {
                return strnatcmp($invA, $invB);
            }

            $timeA = $this->ledgerSortTime($a['created_at'] ?? null);
            $timeB = $this->ledgerSortTime($b['created_at'] ?? null);
            if ($timeA !== $timeB) {
                return $timeA <=> $timeB;
            }

            $idA = $a['id'] ?? 0;
            $idB = $b['id'] ?? 0;
            if (is_numeric($idA) && is_numeric($idB)) {
                return $idA <=> $idB;
            }

            return strcmp((string)$idA, (string)$idB);
        });
    }

    private function saleDiscountJvExists(string $invoiceNo): bool
    {
        return $this->ledgerQuery(JournalVoucher::class)
            ->where('jvid', 'SJ-DISC-' . $invoiceNo)
            ->whereIn('status', ['posted', 'Posted'])
            ->exists();
    }

    /** Reconcile detailed SJ item lines with sub_total2 (party-ledger debit). */
    private function appendSaleSubTotalReconciliation($sale, array &$transactions, float $itemSum): void
    {
        $subTotal2 = round((float)($sale->sub_total2 ?? 0), 2);
        if ($subTotal2 <= 0) {
            return;
        }

        $sortInv = preg_replace('/[^0-9]/', '', $sale->invoice_no);
        $saleDate = $sale->entry_date ?: $sale->created_at;
        $base = [
            'created_at' => $sale->created_at,
            'date' => $saleDate,
            'ref' => 'SJ',
            'inv' => $sale->invoice_no,
            'price' => 0,
            'qty' => 0,
            'priority' => 10,
            'sort_inv' => $sortInv,
        ];

        if ($sale->items->isEmpty()) {
            $transactions[] = array_merge($base, [
                'id' => $sale->id . '_sub2',
                'desc' => 'Sales',
                'debit' => $subTotal2,
                'credit' => 0,
            ]);
            return;
        }

        $diff = round($subTotal2 - $itemSum, 2);
        if (abs($diff) < 0.01) {
            return;
        }

        $transactions[] = array_merge($base, [
            'id' => $sale->id . '_sub2_adj',
            'desc' => $diff > 0 ? 'Sale Amount' : 'Sale Adjustment',
            'debit' => $diff > 0 ? $diff : 0,
            'credit' => $diff < 0 ? abs($diff) : 0,
        ]);
    }

    /** Reconcile detailed SRJ item lines with sub_total2 (party-ledger credit). */
    private function appendSaleReturnSubTotalReconciliation($sr, array &$transactions, float $itemSum): void
    {
        $subTotal2 = round((float)($sr->sub_total2 ?? 0), 2);
        if ($subTotal2 <= 0) {
            return;
        }

        $inv = preg_replace('/[^0-9]/', '', substr($sr->invoice_no, strlen('SR-'))) ?: $sr->invoice_no;
        $srDate = $sr->entry_date ?: $sr->current_date;
        $srSortAt = $this->saleReturnSortTimestamp($sr);
        $base = [
            'created_at' => $srSortAt,
            'date' => $srDate,
            'ref' => 'SRJ',
            'inv' => $inv,
            'price' => 0,
            'qty' => 0,
            'priority' => 20,
            'sort_inv' => $inv,
        ];

        if ($sr->items->isEmpty()) {
            $transactions[] = array_merge($base, [
                'id' => $sr->id . '_sub2',
                'desc' => 'Sale Return',
                'debit' => 0,
                'credit' => $subTotal2,
            ]);
            return;
        }

        $diff = round($subTotal2 - $itemSum, 2);
        if (abs($diff) < 0.01) {
            return;
        }

        $transactions[] = array_merge($base, [
            'id' => $sr->id . '_sub2_adj',
            'desc' => $diff > 0 ? 'Sale Return Amount' : 'Sale Return Adjustment',
            'debit' => $diff < 0 ? abs($diff) : 0,
            'credit' => $diff > 0 ? $diff : 0,
        ]);
    }

    /** @return array{qty: float, price: float, credit: float} */
    private function resolveSaleReturnItemMetrics($item): array
    {
        $qty = (float)($item->sales_qty ?? $item->quantity ?? $item->qty ?? 0);
        $price = (float)($item->sales_price ?? $item->sales_rate ?? $item->price ?? 0);
        $disc = (float)($item->discount_amount ?? 0);
        $lineCredit = (float)($item->amount ?? 0);

        if ($lineCredit <= 0 && $qty > 0 && $price > 0) {
            $lineCredit = max(0, ($qty * $price) - $disc);
        }

        if ($lineCredit <= 0 && $price > 0 && $qty <= 0) {
            $qty = 1;
            $lineCredit = max(0, $price - $disc);
        }

        $finalPrice = ($qty > 0 && $lineCredit > 0)
            ? ($lineCredit / $qty)
            : (($qty > 0 && $price > 0) ? ($price - ($disc / $qty)) : $price);

        return [
            'qty' => $qty,
            'price' => $finalPrice,
            'credit' => round($lineCredit, 2),
        ];
    }

    /**
     * Legacy/live rows may have product lines with blank amount/qty/price while sub_total2 is set.
     * Allocate header sub_total2 onto item rows so GL shows rate + credit on the item line.
     *
     * @return list<array{qty: float, price: float, credit: float}>
     */
    private function allocateSaleReturnItemCredits($sr): array
    {
        $items = $sr->items;
        $subTotal2 = round((float)($sr->sub_total2 ?? 0), 2);
        $lines = [];

        foreach ($items as $item) {
            $lines[] = $this->resolveSaleReturnItemMetrics($item);
        }

        if ($subTotal2 <= 0 || $items->isEmpty()) {
            return $lines;
        }

        $itemSum = round(array_sum(array_column($lines, 'credit')), 2);
        if (abs($subTotal2 - $itemSum) < 0.01) {
            return $lines;
        }

        $zeroIndexes = [];
        foreach ($lines as $idx => $line) {
            if ($line['credit'] <= 0) {
                $zeroIndexes[] = $idx;
            }
        }

        if ($zeroIndexes === []) {
            return $lines;
        }

        // Only allocate header sub_total2 if ALL items are zero-credit legacy lines.
        // If some items already have credit, any zero-rate items were intentionally zero-rate.
        if (count($zeroIndexes) !== count($lines)) {
            return $lines;
        }

        $fixedSum = round(array_sum(array_map(
            fn ($idx) => $lines[$idx]['credit'],
            array_values(array_diff(array_keys($lines), $zeroIndexes))
        )), 2);
        $pool = round($subTotal2 - $fixedSum, 2);
        if ($pool <= 0) {
            return $lines;
        }

        if (count($zeroIndexes) === 1) {
            $idx = $zeroIndexes[0];
            $qty = $lines[$idx]['qty'] > 0 ? $lines[$idx]['qty'] : 1;
            $lines[$idx] = [
                'qty' => $qty,
                'price' => round($pool / $qty, 2),
                'credit' => $pool,
            ];

            return $lines;
        }

        $weightTotal = 0.0;
        foreach ($zeroIndexes as $idx) {
            $qty = $lines[$idx]['qty'] > 0 ? $lines[$idx]['qty'] : 1;
            $lines[$idx]['qty'] = $qty;
            $weightTotal += $qty;
        }

        $remaining = $pool;
        $last = count($zeroIndexes) - 1;
        foreach ($zeroIndexes as $j => $idx) {
            $qty = $lines[$idx]['qty'];
            $credit = ($j === $last) ? $remaining : round($pool * ($qty / $weightTotal), 2);
            $remaining = round($remaining - $credit, 2);
            $lines[$idx] = [
                'qty' => $qty,
                'price' => $qty > 0 ? round($credit / $qty, 2) : $credit,
                'credit' => $credit,
            ];
        }

        return $lines;
    }

    /** Reconcile detailed PJ lines with net_amount (party-ledger credit). */
    private function appendPurchaseNetReconciliation($purchase, array &$transactions, float $lineCredit, float $allocDebit, float $whtCredit): void
    {
        $netAmount = round((float)($purchase->net_amount ?? 0), 2);
        if ($netAmount <= 0) {
            return;
        }

        $currentNet = round($lineCredit + $whtCredit - $allocDebit, 2);
        $diff = round($netAmount - $currentNet, 2);
        if (abs($diff) < 0.01) {
            return;
        }

        $pjInv = preg_replace('/[^0-9]/', '', substr($purchase->invoice_no, strlen('PUR-'))) ?: $purchase->invoice_no;
        $pjDate = $purchase->entry_date ?: $purchase->current_date ?: $purchase->created_at;

        $transactions[] = [
            'created_at' => $purchase->created_at,
            'id' => $purchase->id . '_net_adj',
            'date' => $pjDate,
            'ref' => 'PJ',
            'inv' => $pjInv,
            'desc' => $diff > 0 ? 'Purchase Net Amount' : 'Purchase Adjustment',
            'price' => 0,
            'qty' => 0,
            'debit' => $diff < 0 ? abs($diff) : 0,
            'credit' => $diff > 0 ? $diff : 0,
            'priority' => 33,
            'sort_inv' => $pjInv,
        ];
    }

    public function index()
    {
        $heads = AccountHead::orderBy('name')->get();
        $accounts = Account::orderBy('title')->get();
        $customers = Customer::orderBy('customer_name')->get();
        $vendors = Vendor::orderBy('name')->get();
        return view('admin_panel.reports.general_ledger.index', compact('heads', 'accounts', 'customers', 'vendors'));
    }

    public function getAccountsByHead($headId)
    {
        $accounts = Account::where('head_id', $headId)->orderBy('title')->get(['id', 'account_code', 'title']);
        return response()->json($accounts);
    }

    public function searchUnified(Request $request)
    {
        $query = $request->get('query');
        $type = $request->get('type', 'all'); // 'all', 'account', 'vendor', 'customer'

        $results = [];

        if ($type == 'all' || $type == 'account') {
            $accounts = Account::where('title', 'LIKE', "%{$query}%")
                ->orWhere('account_code', 'LIKE', "%{$query}%")
                ->limit(10)
                ->get()
                ->map(function($a) {
                    return [
                        'id' => $a->id,
                        'text' => $a->title . ' (' . $a->account_code . ')',
                        'code' => $a->account_code,
                        'title' => $a->title,
                        'type' => 'account',
                        'tel' => ''
                    ];
                });
            $results = array_merge($results, $accounts->toArray());
        }

        if ($type == 'all' || $type == 'vendor') {
            $vendors = Vendor::where('name', 'LIKE', "%{$query}%")
                ->orWhere('vendor_id', 'LIKE', "%{$query}%")
                ->limit(10)
                ->get()
                ->map(function($v) {
                    return [
                        'id' => $v->id,
                        'text' => $v->name . ' (' . $v->vendor_id . ') [Vendor]',
                        'code' => $v->vendor_id,
                        'title' => $v->name,
                        'type' => 'vendor',
                        'tel' => $v->mobile
                    ];
                });
            $results = array_merge($results, $vendors->toArray());
        }

        if ($type == 'all' || $type == 'customer') {
            $customers = Customer::where('customer_name', 'LIKE', "%{$query}%")
                ->orWhere('customer_id', 'LIKE', "%{$query}%")
                ->limit(10)
                ->get()
                ->map(function($c) {
                    return [
                        'id' => $c->id,
                        'text' => $c->customer_name . ' (' . $c->customer_id . ') [Customer]',
                        'code' => $c->customer_id,
                        'title' => $c->customer_name,
                        'type' => 'customer',
                        'tel' => $c->mobile
                    ];
                });
            $results = array_merge($results, $customers->toArray());
        }

        return response()->json($results);
    }

    public function lookupByCode(Request $request)
    {
        $code = $request->get('code');

        // Check Account
        $account = Account::where('account_code', $code)->first();
        if ($account) {
            return response()->json([
                'found' => true,
                'id' => $account->id,
                'title' => $account->title,
                'type' => 'account',
                'tel' => '',
                'head_id' => $account->head_id
            ]);
        }

        // Check Vendor
        $vendor = Vendor::where('vendor_id', $code)->orWhere('name', $code)->first();
        if ($vendor) {
            return response()->json([
                'found' => true,
                'id' => $vendor->id,
                'title' => $vendor->name,
                'type' => 'vendor',
                'tel' => $vendor->mobile
            ]);
        }

        // Check Customer
        $customer = Customer::where('customer_id', $code)->orWhere('customer_name', $code)->first();
        if ($customer) {
            return response()->json([
                'found' => true,
                'id' => $customer->id,
                'title' => $customer->customer_name,
                'type' => 'customer',
                'tel' => $customer->mobile
            ]);
        }

        return response()->json(['found' => false]);
    }

    public function preview(Request $request)
    {
        $payload = $this->resolvePreviewData($request);
        if (!$payload) {
            return back()->with('error', 'Please select an account/party first.');
        }

        return view($payload['view'], $payload['data']);
    }

    public function exportPdf(Request $request)
    {
        $payload = $this->resolvePreviewData($request);
        if (!$payload) {
            return back()->with('error', 'Please select an account/party first.');
        }

        $orientation = ($payload['orientation'] === 'landscape') ? 'landscape' : 'portrait';
        $pdf = Pdf::loadView($payload['pdfView'], $payload['data'])
            ->setPaper('a4', $orientation)
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', false);

        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->get_font('Helvetica', 'normal');
        $canvas->page_text(
            $canvas->get_width() - 62,
            $canvas->get_height() - 18,
            'Page {PAGE_NUM} of {PAGE_COUNT}',
            $font,
            7.5,
            [0.2, 0.2, 0.2]
        );

        return $pdf->download($payload['filename']);
    }

    private function resolvePreviewData(Request $request): ?array
    {
        $type = $request->ac_type;
        $id = $request->ac_id;
        $report_mode = $request->report_mode; // 'details' or 'summary'
        $startDate = $request->start_date;
        $endDate = $request->end_date;
        $orientation = ($request->orientation === 'landscape') ? 'landscape' : 'portrait';

        if (!$id || !$type) {
            return null;
        }

        // Handle Grouped / Bulk Ledgers (Main Head Accounts, All Customers, All Vendors)
        if (in_array($id, ['all_head_accounts', 'all_customers', 'all_vendors']) || in_array($type, ['all_head', 'all_customers', 'all_vendors'])) {
            $groupedData = [];
            $mainTitle = '';

            if ($id === 'all_head_accounts' || $type === 'all_head') {
                $headId = $request->nature_id ?: $request->head_id;
                $head = AccountHead::find($headId);
                $mainTitle = $head ? ($head->account_code . ' - ' . $head->name . ', AL- MADINA TRADERS') : 'ALL HEAD ACCOUNTS';
                $subAccounts = Account::when($headId, fn($q) => $q->where('head_id', $headId))->orderBy('title')->get();
                foreach ($subAccounts as $acc) {
                    $op = $this->calculateOpeningBalance('account', $acc->id, $startDate);
                    $txs = ($report_mode == 'summary')
                        ? $this->fetchSummaryTransactions('account', $acc->id, $startDate, $endDate)
                        : $this->fetchTransactions('account', $acc->id, $startDate, $endDate);
                    $groupedData[] = [
                        'title' => $acc->title,
                        'code' => $acc->account_code,
                        'openingBalance' => $op,
                        'transactions' => $txs,
                    ];
                }
            } elseif ($id === 'all_customers' || $type === 'all_customers') {
                $mainTitle = 'ALL CUSTOMERS LEDGER, AL- MADINA TRADERS';
                $customers = Customer::orderBy('customer_name')->get();
                foreach ($customers as $cust) {
                    $op = $this->calculateOpeningBalance('customer', $cust->id, $startDate);
                    $txs = ($report_mode == 'summary')
                        ? $this->fetchSummaryTransactions('customer', $cust->id, $startDate, $endDate)
                        : $this->fetchTransactions('customer', $cust->id, $startDate, $endDate);
                    $groupedData[] = [
                        'title' => $cust->customer_name . ' (' . $cust->customer_id . ')',
                        'code' => $cust->customer_id,
                        'openingBalance' => $op,
                        'transactions' => $txs,
                    ];
                }
            } elseif ($id === 'all_vendors' || $type === 'all_vendors') {
                $mainTitle = 'ALL VENDORS LEDGER, AL- MADINA TRADERS';
                $vendors = Vendor::orderBy('name')->get();
                foreach ($vendors as $vend) {
                    $op = $this->calculateOpeningBalance('vendor', $vend->id, $startDate);
                    $txs = ($report_mode == 'summary')
                        ? $this->fetchSummaryTransactions('vendor', $vend->id, $startDate, $endDate)
                        : $this->fetchTransactions('vendor', $vend->id, $startDate, $endDate);
                    $groupedData[] = [
                        'title' => $vend->name . ' (' . $vend->vendor_id . ')',
                        'code' => $vend->vendor_id,
                        'openingBalance' => $op,
                        'transactions' => $txs,
                    ];
                }
            }

            return [
                'view' => 'admin_panel.reports.general_ledger.preview_grouped',
                'pdfView' => 'admin_panel.reports.general_ledger.pdf_grouped',
                'orientation' => $orientation,
                'filename' => 'Grouped_General_Ledger.pdf',
                'data' => compact('groupedData', 'mainTitle', 'startDate', 'endDate', 'orientation'),
            ];
        }

        if ($type == 'account') {
            $account_info = $this->ledgerQuery(Account::class)->with('head')->findOrFail($id);
            $acCode = $account_info->account_code ?: $account_info->id;
        } elseif ($type == 'customer') {
            $account_info = $this->ledgerQuery(Customer::class)->findOrFail($id);
            $acCode = $account_info->customer_id ?: $account_info->id;
        } else {
            $account_info = $this->ledgerQuery(Vendor::class)->findOrFail($id);
            $acCode = $account_info->vendor_id ?: $account_info->id;
        }

        $safeCode = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)$acCode);
        $openingBalance = $this->calculateOpeningBalance($type, $id, $startDate);

        if ($report_mode == 'summary') {
            $transactions = $this->fetchSummaryTransactions($type, $id, $startDate, $endDate);
            return [
                'view' => 'admin_panel.reports.general_ledger.preview_summary',
                'pdfView' => 'admin_panel.reports.general_ledger.pdf_ledger',
                'orientation' => $orientation,
                'filename' => "General_Ledger_{$safeCode}.pdf",
                'data' => compact('transactions', 'openingBalance', 'startDate', 'endDate', 'account_info', 'type', 'orientation') + ['reportMode' => 'summary'],
            ];
        }

        $transactions = $this->fetchTransactions($type, $id, $startDate, $endDate);
        return [
            'view' => 'admin_panel.reports.general_ledger.preview_details',
            'pdfView' => 'admin_panel.reports.general_ledger.pdf_ledger',
            'orientation' => $orientation,
            'filename' => "General_Ledger_{$safeCode}.pdf",
            'data' => compact('transactions', 'openingBalance', 'startDate', 'endDate', 'account_info', 'type', 'orientation') + ['reportMode' => 'details'],
        ];
    }

    private function fetchSummaryTransactions($type, $id, $start, $end) {
        $typeArray = ($type === 'customer') ? ['customer', 'walking', 'walkin'] : [$type];
        $transactions = [];

        if ($type == 'account') {
            return $this->fetchTransactions($type, $id, $start, $end);
        }

        $class = ($type == 'customer') ? 'App\Models\Customer' : 'App\Models\Vendor';

        // 1. Sales (SJ) - Aggregate
        $salesDateCol = $this->getDateColumn('sales');
        $sales = $this->ledgerQuery(Sale::class)
            ->withSum('items as total_sales_qty', 'sales_qty')
            ->where('customer_id', $id)->whereIn('partyType', $typeArray)
            ->whereBetween(DB::raw($salesDateCol), [$start, $end])
            ->get();
        foreach ($sales as $sale) {
            $orderDisc = $this->cleanNum($sale->discount_amount ?? 0);
            
            $receiptAmt = 0.0;
            $m = json_decode($sale->receipt_amounts_json ?? '[]', true);
            if (is_array($m) && !empty($m)) {
                foreach ($m as $rvAmt) {
                    $receiptAmt += $this->cleanNum($rvAmt);
                }
            } else {
                $receiptAmt = $this->cleanNum($sale->receipt1 ?? 0) + $this->cleanNum($sale->receipt2 ?? 0);
            }

            $transactions[] = [
                'created_at' => $sale->created_at,
                'id' => $sale->id,
                'date' => $sale->entry_date ?: $sale->created_at,
                'ref' => 'SJ',
                'inv' => $sale->invoice_no,
                'desc' => 'Sales :',
                'qty' => (float)($sale->total_sales_qty ?? $sale->quantity ?? 0),
                'debit' => (float)($sale->sub_total2 ?? 0),
                'credit' => round($orderDisc + $receiptAmt, 2),
                'priority' => 10,
                'sort_inv' => preg_replace('/[^0-9]/', '', $sale->invoice_no)
            ];
        }

        // 2. Purchase Returns (PRJ) - Aggregate
        $prDateCol = $this->getDateColumn('purchase_returns', 'current_date');
        $pReturns = $this->ledgerQuery(PurchaseReturn::class)->where(function($q) use ($id, $type, $class) {
                $q->where('vendor_id', $id)->orWhere(function($q2) use ($id, $class) {
                    $q2->where('purchasable_id', $id)->where('purchasable_type', $class);
                });
            })->where('status', 'Posted')
            ->whereBetween(DB::raw($prDateCol), [$start, $end])
            ->get();
        foreach ($pReturns as $pr) {
            $itemLineTotalSum = (float)DB::table('purchase_return_items')->where('purchase_return_id', $pr->id)->sum('line_total');
            $transactions[] = [
                'created_at' => $pr->created_at,
                'id' => $pr->id,
                'date' => $pr->entry_date ?: $pr->created_at,
                'ref' => 'PRJ',
                'inv' => $pr->invoice_no,
                'desc' => 'Purchase Return',
                'qty' => (float)DB::table('purchase_return_items')->where('purchase_return_id', $pr->id)->sum('qty'),
                'debit' => (float)($itemLineTotalSum + $pr->wht),
                'credit' => (float)$pr->discount
            ];
        }

        // 3. Payments (PV) - Debit
        $pvDateCol = $this->getDateColumn('payment_vouchers', 'receipt_date');
        $payments = $this->ledgerQuery(PaymentVoucher::class)->where('party_id', $id)->whereIn('type', $typeArray)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($pvDateCol), [$start, $end])->get();
        foreach ($payments as $pv) {
            $accIds = json_decode($pv->row_account_id, true) ?? [];
            $amounts = json_decode($pv->amount, true) ?? [];
            $narrIds = json_decode($pv->narration_id, true) ?? [];
            $discounts = json_decode($pv->discount_value, true) ?? [];
            $discAccIds = json_decode($pv->discount_account_id, true) ?? [];
            $kgs = json_decode($pv->kg, true) ?? [];
            $pvRates = is_array($pv->rate) ? $pv->rate : (json_decode($pv->rate ?? '', true) ?? []);
            $refNos = json_decode($pv->reference_no, true) ?? [];

            foreach ($accIds as $idx => $aid) {
                $rowAmount = (float)($amounts[$idx] ?? 0);
                $rowDiscount = (float)($discounts[$idx] ?? 0);
                $rowKg = (float)($kgs[$idx] ?? 0);
                $rowRate = (float)($pvRates[$idx] ?? 0);
                if ($rowRate <= 0 && $rowKg > 0 && $rowAmount > 0) {
                    $rowRate = round($rowAmount / $rowKg, 2);
                }
                if ($rowAmount <= 0 && $rowDiscount <= 0) continue;

                $rowRef = '';
                if (is_array($refNos)) {
                    $rowRef = trim((string)($refNos[$idx] ?? ''));
                } elseif (is_string($pv->reference_no)) {
                    $rowRef = trim($pv->reference_no);
                }
                if (strtolower($rowRef) === 'null') {
                    $rowRef = '';
                }

                $rowInv = $pv->pvid;
                $refLabel = '';
                if ($rowRef !== '') {
                    $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                }

                $accName = DB::table('accounts')->where('id', $aid)->value('title');
                $narrText = '';
                if (isset($narrIds[$idx])) {
                    $narrText = is_numeric($narrIds[$idx]) ? DB::table('narrations')->where('id', $narrIds[$idx])->value('narration') : $narrIds[$idx];
                }
                
                $descParts = [];
                if ($accName) $descParts[] = $accName;
                if ($narrText && $narrText !== $accName) $descParts[] = $narrText;
                if (!empty($pv->remarks)) $descParts[] = $pv->remarks;
                if ($refLabel !== '') $descParts[] = '(' . $refLabel . ')';
                $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Payment Voucher';

                $pvDate = $pv->entry_date ?: ($pv->receipt_date ?: $pv->created_at);
                if ($rowAmount > 0) {
                    $transactions[] = [
                        'created_at' => $pv->created_at,
                        'id' => $pv->id . '_' . $idx,
                        'date' => $pvDate,
                        'ref' => 'PV',
                        'inv' => $rowInv,
                        'desc' => $desc,
                        'price' => $rowRate, 'qty' => $rowKg, 'debit' => $rowAmount, 'credit' => 0,
                        'priority' => 50
                    ];
                }

                if ($rowDiscount > 0) {
                    $discDesc = $this->voucherDiscountDescription($discAccIds[$idx] ?? null);
                    if ($refLabel !== '') {
                        $discDesc .= ' (' . $refLabel . ')';
                    }
                    $transactions[] = [
                        'created_at' => $pv->created_at,
                        'id' => $pv->id . '_disc_' . $idx,
                        'date' => $pvDate,
                        'ref' => 'PV',
                        'inv' => $rowInv,
                        'desc' => $discDesc,
                        'price' => 0, 'qty' => 0, 'debit' => $rowDiscount, 'credit' => 0,
                        'priority' => 51
                    ];
                }
            }
        }

        // 3.1 Expenses (EV) - Credit
        $evDateCol = $this->getDateColumn('expense_vouchers');
        $expenses = $this->ledgerQuery(\App\Models\ExpenseVoucher::class)->where('party_id', $id)->whereIn('type', $typeArray)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($evDateCol), [$start, $end])->get();
        foreach ($expenses as $ev) {
            $accIds = json_decode($ev->row_account_id, true) ?? [];
            $amounts = json_decode($ev->amount, true) ?? [];
            $narrIds = json_decode($ev->narration_id, true) ?? [];

            foreach ($accIds as $idx => $aid) {
                $rowAmount = (float)($amounts[$idx] ?? 0);
                if ($rowAmount <= 0) continue;

                $accName = DB::table('accounts')->where('id', $aid)->value('title');
                
                $narrText = '';
                if (isset($narrIds[$idx])) {
                    if (is_numeric($narrIds[$idx])) {
                        $narrText = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                    } else {
                        $narrText = $narrIds[$idx];
                    }
                }
                
                $descParts = [];
                if ($narrText) $descParts[] = $narrText;
                if (!empty($ev->remarks)) $descParts[] = $ev->remarks;
                
                $baseDesc = !empty($descParts) ? implode(' ; ', $descParts) : 'Expense Voucher';
                $desc = $accName ? $baseDesc . ' (Expense Account: ' . $accName . ')' : $baseDesc;

                $transactions[] = [
                    'created_at' => $ev->created_at,
                    'id' => $ev->id . '_' . $idx,
                    'date' => $ev->entry_date ?: $ev->created_at,
                    'ref' => 'EV',
                    'inv' => $ev->evid,
                    'desc' => $desc,
                    'qty' => 0, 'debit' => 0, 'credit' => $rowAmount
                ];
            }
        }

        // 3.2 Generic Vouchers (VO)
        $vouchers = DB::table('vouchers')->where('person', $id)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw("COALESCE(NULLIF(date, ''), DATE(created_at))"), [$start, $end])->get();
        foreach ($vouchers as $v) {
            if (str_contains($v->narration ?? '', 'Discount on Sale Return Posted:')) {
                continue;
            }
            if (str_contains($v->narration ?? '', 'Discount on Sale:')) {
                continue;
            }

            $ref = 'VO';
            $inv = $v->voucher_type;
            if (str_contains($v->narration ?? '', 'Discount on Sale:')) {
                $ref = 'SJ';
                $inv = trim(str_replace('Discount on Sale:', '', $v->narration));
            }

            $transactions[] = [
                'created_at' => $v->created_at,
                'id' => $v->id,
                'date' => $v->date ?: $v->created_at,
                'ref' => $ref,
                'inv' => $inv,
                'desc' => $v->narration ?? $v->voucher_type,
                'qty' => 0,
                'debit' => ($v->type == 'Debit') ? (float)$v->amount : 0,
                'credit' => ($v->type == 'Credit') ? (float)$v->amount : 0,
                'priority' => str_contains($v->narration ?? '', 'Discount on Sale:') ? 12 : 52,
                'sort_inv' => str_contains($v->narration ?? '', 'Discount on Sale:') ? preg_replace('/[^0-9]/', '', $v->narration) : preg_replace('/[^0-9]/', '', $v->voucher_type ?? '')
            ];
        }

        // 4. JV
        $jvDateCol = $this->getDateColumn('journal_vouchers');
        $jvs = $this->ledgerQuery(JournalVoucher::class)->where(function($q) use ($id) {
                $q->whereJsonContains('party_id', (string)$id)
                  ->orWhereJsonContains('party_id', (int)$id);
            })
            ->whereJsonContains('party_type', $type)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($jvDateCol), [$start, $end])->get();
        foreach ($jvs as $jv) {
            $pIds = json_decode($jv->party_id, true) ?? [];
            $debits = json_decode($jv->debit, true) ?? [];
            $credits = json_decode($jv->credit, true) ?? [];
            foreach($pIds as $idx => $pid) {
                if ($pid == $id) {
                    // For Summary Mode, we skip JVs linked to Purchases and Purchase Returns because the 'PJ'/'PRJ' line shows the Net Amount.
                    // Showing both would double-count the discount/tax impact.
                    if (str_starts_with($jv->jvid, 'PJ-') || str_starts_with($jv->jvid, 'PRJ-')) {
                        continue;
                    }
                    if (str_starts_with($jv->jvid, 'SJ-DISC-') || str_starts_with($jv->jvid, 'SR-DISC-')) {
                        continue;
                    }

                    $ref = 'JV';
                    $inv = $jv->jvid;
                    $desc = $jv->remarks ?? 'Journal Voucher';
                    
                    // Cleanup for Purchase-related JVs (if they somehow pass)
                    if (str_starts_with($inv, 'PJ-')) {
                        $inv_num = preg_replace('/^PJ-[A-Z]+-/', '', $inv);
                        $ref = 'PJ-' . $inv_num;
                        $inv = '';

                        $pTypes = json_decode($jv->party_type, true) ?? [];
                        $oppType = $pTypes[0] ?? null;
                        $oppId = $pIds[0] ?? null;

                        if ($oppType && $oppId) {
                            $oppType = strtolower($oppType);
                            if ($oppType === 'vendor') {
                                $partyName = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $oppId)->value('name');
                                $desc = 'Vendor: ' . ($partyName ?: 'Unknown');
                            } elseif (in_array($oppType, ['customer', 'walkin', 'walking', 'subcustomer'])) {
                                $partyName = \Illuminate\Support\Facades\DB::table('customers')->where('id', $oppId)->value('customer_name');
                                $desc = ucfirst($oppType) . ': ' . ($partyName ?: 'Unknown');
                            }
                        }
                    } elseif (str_starts_with($inv, 'SJ-DISC-')) {
                        $ref = 'SJ';
                        $inv = preg_replace('/^SJ-DISC-/', '', $inv);
                        $otherIdx = $idx == 0 ? 1 : 0;
                        $accId = $pIds[$otherIdx] ?? null;
                        if ($accId) {
                            $acc = $this->ledgerQuery(\App\Models\Account::class)->with('head')->find($accId);
                            if ($acc) {
                                $desc = 'Discount ; ' . $acc->title;
                            }
                        } else {
                            $desc = 'Discount ; Sale';
                        }
                    } elseif (str_starts_with($inv, 'SR-DISC-')) {
                        $ref = 'SRJ';
                        $invRaw = preg_replace('/^SR-DISC-/', '', $inv);
                        $inv = preg_replace('/[^0-9]/', '', substr($invRaw, strlen('SR-'))) ?: $invRaw;
                        $otherIdx = $idx == 0 ? 1 : 0;
                        $accId = $pIds[$otherIdx] ?? null;
                        if ($accId) {
                            $acc = $this->ledgerQuery(\App\Models\Account::class)->with('head')->find($accId);
                            if ($acc) {
                                $desc = 'Discount ; ' . $acc->title;
                            }
                        } else {
                            $desc = 'Discount ; Sale Return';
                        }
                    }

                    $transactions[] = [
                        'created_at' => $jv->created_at,
                        'id' => $jv->id,
                        'date' => $jv->entry_date ?: $jv->created_at,
                        'ref' => $ref,
                        'inv' => $inv,
                        'desc' => $desc,
                        'qty' => 0, 
                        'debit' => (float)($debits[$idx] ?? 0), 
                        'credit' => (float)($credits[$idx] ?? 0),
                        'priority' => 2 // Posting impacts come second
                    ];
                }
            }
        }

        // 5. Purchases (PJ) - Aggregate
        $pjDateCol = $this->getDateColumn('purchases', 'current_date');
        $purchases = $this->ledgerQuery(Purchase::class)->where(function($q) use ($id, $type, $class) {
                $q->where('vendor_id', $id)->orWhere(function($q2) use ($id, $class) {
                    $q2->where('purchasable_id', $id)->where('purchasable_type', $class);
                });
            })->where('status', 'Posted')
            ->whereBetween(DB::raw($pjDateCol), [$start, $end])
            ->get();
        foreach ($purchases as $p) {
            $transactions[] = [
                'created_at' => $p->created_at,
                'id' => $p->id,
                'date' => $p->entry_date ?: $p->created_at,
                'ref' => 'PJ',
                'inv' => $p->invoice_no,
                'desc' => 'Purchase',
                'qty' => (float)DB::table('purchase_items')->where('purchase_id', $p->id)->sum('qty'),
                'debit' => 0,
                'credit' => (float)$p->net_amount,
                'priority' => 1 // Items come first
            ];
        }

        // 6. Sale Returns (SRJ) - Aggregate
        $srDateCol = $this->getDateColumn('sale_returns', 'current_date');
        $sReturns = $this->ledgerQuery(SaleReturn::class)
            ->withSum('items as total_sr_qty', 'sales_qty')
            ->with('sale')->where('customer_id', $id)->whereIn('party_type', $typeArray)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($srDateCol), [$start, $end])
            ->get();
        foreach ($sReturns as $sr) {
            $desc = 'Sale Return';
            if ($sr->sale) {
                $desc .= ' (SJ ' . $sr->sale->invoice_no . ')';
            }
            $transactions[] = [
                'created_at' => $sr->created_at,
                'id' => $sr->id,
                'date' => $sr->entry_date ?: $sr->current_date,
                'ref' => 'SRJ',
                'inv' => preg_replace('/[^0-9]/', '', substr($sr->invoice_no, strlen('SR-'))) ?: $sr->invoice_no,
                'desc' => $desc,
                'qty' => (float)($sr->total_sr_qty ?? $sr->quantity ?? 0),
                'debit' => 0,
                'credit' => (float)$sr->sub_total2,
                'priority' => 20
            ];
            if ((float)$sr->discount_amount > 0) {
                $descDisc = 'Discount';
                if ($sr->sale) {
                    $descDisc .= ' (SJ ' . $sr->sale->invoice_no . ')';
                }
                $transactions[] = [
                    'created_at' => $sr->created_at,
                    'id' => $sr->id . '_disc',
                    'date' => $sr->entry_date ?: $sr->current_date,
                    'ref' => 'SRJ',
                    'inv' => preg_replace('/[^0-9]/', '', substr($sr->invoice_no, strlen('SR-'))) ?: $sr->invoice_no,
                    'desc' => $descDisc,
                    'qty' => 0,
                    'debit' => (float)$sr->discount_amount,
                    'credit' => 0,
                    'priority' => 21
                ];
            }
        }

        // 7. Receipts (RV)
        $rvDateCol = $this->getDateColumn('receipts_vouchers', 'receipt_date');
        $receipts = $this->ledgerQuery(ReceiptsVoucher::class)->where('party_id', $id)->whereIn('type', $typeArray)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($rvDateCol), [$start, $end])->get();
        foreach ($receipts as $rv) {
            if (str_contains($rv->remarks ?? '', 'Auto-generated from Sale:')) {
                continue;
            }

            $accIds = json_decode($rv->row_account_id, true) ?? [];
            $amounts = json_decode($rv->amount, true) ?? [];
            $narrIds = json_decode($rv->narration_id, true) ?? [];
            $discounts = json_decode($rv->discount_value, true) ?? [];
            $discAccIds = json_decode($rv->discount_account_id, true) ?? [];
            $kgs = json_decode($rv->kg, true) ?? [];
            $refNos = json_decode($rv->reference_no, true) ?? [];

            foreach ($accIds as $idx => $aid) {
                $rowAmount = $this->cleanNum($amounts[$idx] ?? 0);
                $rowDiscount = $this->cleanNum($discounts[$idx] ?? 0);
                $rowKg = (float)($kgs[$idx] ?? 0);
                if ($rowAmount <= 0 && $rowDiscount <= 0) continue;

                $rowRef = '';
                if (is_array($refNos)) {
                    $rowRef = trim((string)($refNos[$idx] ?? ''));
                } elseif (is_string($rv->reference_no)) {
                    $rowRef = trim($rv->reference_no);
                }
                if (strtolower($rowRef) === 'null') {
                    $rowRef = '';
                }

                $accName = DB::table('accounts')->where('id', $aid)->value('title');
                $narrText = '';
                if (isset($narrIds[$idx])) {
                    if (is_numeric($narrIds[$idx])) {
                        $narrText = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                    } else {
                        $narrText = $narrIds[$idx];
                    }
                }
                $descParts = [];
                if ($accName) $descParts[] = $accName;
                if ($narrText) $descParts[] = $narrText;
                if (!empty($rv->remarks) && !str_starts_with($rv->remarks, 'Auto-generated from Sale:')) {
                    $descParts[] = $rv->remarks;
                }
                $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Receipt Voucher';
                if (!empty($rv->receipt_date)) {
                    $desc .= ', ' . \Carbon\Carbon::parse($rv->receipt_date)->format('d-M-y');
                }

                $ref = 'RV';
                $inv = $rv->rvid;
                $refLabel = '';
                if (str_contains($rv->remarks ?? '', 'Auto-generated from Sale:')) {
                    $ref = 'SJ';
                    $inv = trim(str_replace('Auto-generated from Sale:', '', $rv->remarks));
                } elseif ($rowRef !== '') {
                    $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                    $desc .= ' (' . $refLabel . ')';
                }

                if ($rowAmount > 0) {
                    $transactions[] = [
                        'created_at' => $rv->created_at,
                        'id' => $rv->id . '_' . $idx,
                        'date' => $rv->entry_date ?: $rv->created_at,
                        'ref' => $ref,
                        'inv' => $inv,
                        'desc' => $desc,
                        'qty' => $rowKg, 'debit' => 0, 'credit' => $rowAmount,
                        'priority' => str_contains($rv->remarks ?? '', 'Auto-generated from Sale:') ? 11 : 60,
                        'sort_inv' => str_contains($rv->remarks ?? '', 'Auto-generated from Sale:') ? preg_replace('/[^0-9]/', '', $rv->remarks) : preg_replace('/[^0-9]/', '', $rv->rvid ?? '')
                    ];
                }
                
                if ($rowDiscount > 0) {
                    $discDesc = $this->voucherDiscountDescription($discAccIds[$idx] ?? null);
                    if ($refLabel !== '') {
                        $discDesc .= ' (' . $refLabel . ')';
                    }
                    $transactions[] = [
                        'created_at' => $rv->created_at,
                        'id' => $rv->id . '_disc_' . $idx,
                        'date' => $rv->entry_date ?: $rv->created_at,
                        'ref' => $ref,
                        'inv' => $inv,
                        'desc' => $discDesc,
                        'qty' => 0, 'debit' => 0, 'credit' => $rowDiscount,
                        'priority' => str_contains($rv->remarks ?? '', 'Auto-generated from Sale:') ? 12 : 61,
                        'sort_inv' => str_contains($rv->remarks ?? '', 'Auto-generated from Sale:') ? preg_replace('/[^0-9]/', '', $rv->remarks) : preg_replace('/[^0-9]/', '', $rv->rvid ?? '')
                    ];
                }
            }
        }

        // 7.1 Incomes (IV)
        $ivDateCol = $this->getDateColumn('income_vouchers');
        $incomes = $this->ledgerQuery(\App\Models\IncomeVoucher::class)->where(function($q) use ($id, $typeArray) {
                $q->where(function($q2) use ($id, $typeArray) {
                    $q2->where('account_id', $id)
                       ->whereIn('account_head', $typeArray);
                })
                ->orWhereJsonContains('party_id', (string)$id)
                ->orWhereJsonContains('party_id', (int)$id);
            })
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($ivDateCol), [$start, $end])->get();
            
        foreach ($incomes as $iv) {
            $types = json_decode($iv->party_type, true) ?? [];
            $pIds = json_decode($iv->party_id, true) ?? [];
            $amounts = json_decode($iv->amount, true) ?? [];
            $narrIds = json_decode($iv->narration_id, true) ?? [];
            $refNos = json_decode($iv->reference_no, true) ?? [];

            $hType = strtolower($iv->account_head ?? '');
            if ($iv->account_id == $id && in_array($hType, $typeArray)) {
                foreach($pIds as $idx => $pid) {
                    $rowAmount = (float)($amounts[$idx] ?? 0);
                    if ($rowAmount <= 0) continue;

                    $rowNarr = '';
                    if (isset($narrIds[$idx])) {
                        if (is_numeric($narrIds[$idx])) {
                            $rowNarr = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                        } else {
                            $rowNarr = $narrIds[$idx];
                        }
                    }

                    $partyName = '';
                    $pType = strtolower($types[$idx] ?? '');
                    if (is_numeric($pType) || $pType === 'expense') {
                        $partyName = DB::table('accounts')->where('id', $pid)->value('title');
                    } elseif ($pType === 'vendor') {
                        $partyName = DB::table('vendors')->where('id', $pid)->value('name');
                    } elseif (in_array($pType, ['customer', 'walkin', 'subcustomer'])) {
                        $partyName = DB::table('customers')->where('id', $pid)->value('customer_name');
                    }

                    $baseDesc = $rowNarr ?: ($iv->remarks ?? 'Income Voucher (Deposit)');
                    $desc = $partyName ? $baseDesc . ' ; ' . $partyName : $baseDesc;
                    $rowRef = is_array($refNos) ? trim((string)($refNos[$idx] ?? '')) : trim((string)$iv->reference_no);
                    if (strtolower($rowRef) === 'null') $rowRef = '';
                    if ($rowRef !== '') {
                        $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        $desc .= ' (' . $refLabel . ')';
                    }

                    $transactions[] = [
                        'created_at' => $iv->created_at,
                        'id' => $iv->id . '_h_' . $idx,
                        'date' => $iv->entry_date ?: $iv->created_at,
                        'ref' => 'IV',
                        'inv' => $iv->ivid,
                        'desc' => $desc,
                        'qty' => 0, 'debit' => $rowAmount, 'credit' => 0,
                        'priority' => 60
                    ];
                }
            }

            foreach ($pIds as $idx => $pid) {
                if ($pid == $id && in_array($types[$idx] ?? '', $typeArray)) {
                    $rowAmount = (float)($amounts[$idx] ?? 0);
                    if ($rowAmount <= 0) continue;

                    $narrText = '';
                    if (isset($narrIds[$idx])) {
                        if (is_numeric($narrIds[$idx])) {
                            $narrText = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                        } else {
                            $narrText = $narrIds[$idx];
                        }
                    }
                    
                    $hType = strtolower($iv->account_head ?? '');
                    $depositAccName = '';
                    if ($hType === 'vendor') {
                        $depositAccName = DB::table('vendors')->where('id', $iv->account_id)->value('name');
                    } elseif (in_array($hType, ['customer', 'walkin', 'subcustomer'])) {
                        $depositAccName = DB::table('customers')->where('id', $iv->account_id)->value('customer_name');
                    } else {
                        $depositAccName = DB::table('accounts')->where('id', $iv->account_id)->value('title');
                    }
                    
                    $descParts = [];
                    if ($narrText) $descParts[] = $narrText;
                    if (!empty($iv->remarks)) $descParts[] = $iv->remarks;
                    
                    $baseDesc = !empty($descParts) ? implode(' ; ', $descParts) : 'Income Voucher';
                    $desc = $depositAccName ? $baseDesc . ' ; ' . $depositAccName : $baseDesc;
                    $rowRef = is_array($refNos) ? trim((string)($refNos[$idx] ?? '')) : trim((string)$iv->reference_no);
                    if (strtolower($rowRef) === 'null') $rowRef = '';
                    if ($rowRef !== '') {
                        $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        $desc .= ' (' . $refLabel . ')';
                    }

                    $transactions[] = [
                        'created_at' => $iv->created_at,
                        'id' => $iv->id . '_' . $idx,
                        'date' => $iv->entry_date ?: $iv->created_at,
                        'ref' => 'IV',
                        'inv' => $iv->ivid,
                        'desc' => $desc,
                        'qty' => 0, 
                        'debit' => 0,
                        'credit' => $rowAmount,
                        'priority' => 60
                    ];
                }
            }
        }

        // 8. Customer Claims
        $claimDateCol = $this->getDateColumn('customer_claims');
        $claims = $this->ledgerQuery(\App\Models\CustomerClaim::class)->with(['product', 'replacementProduct'])
            ->where('party_id', $id)
            ->whereIn('party_type', $typeArray)
            ->where('status', 'Posted')
            ->whereBetween(DB::raw($claimDateCol), [$start, $end])
            ->get();
            
        foreach ($claims as $claim) {
            if ($claim->claim_type === 'item_return' || $claim->claim_type === 'claim_hold') {
                continue;
            }

            $productName = $claim->product->name ?? 'Battery';
            $salesPrice = (float) $claim->sales_price;
            $claimDate = $claim->entry_date ?: substr((string) $claim->created_at, 0, 10);
            $claimInv = preg_replace('/[^0-9]/', '', $claim->claim_no ?? '0');

            if ($salesPrice > 0) {
                $transactions[] = [
                    'created_at' => $claim->created_at,
                    'id' => 'clm_' . $claim->id . '_f',
                    'date' => $claimDate,
                    'ref' => 'CLM',
                    'inv' => $claimInv,
                    'desc' => 'Claim Received: ' . $productName . ' (' . $claim->claim_no . ')',
                    'qty' => 1, 'debit' => 0, 'credit' => $salesPrice,
                    'priority' => 30
                ];
            }
            if ($claim->claim_type === 'credit_note' && (float)$claim->replacement_sales_price > 0) {
                $transactions[] = [
                    'created_at' => $claim->created_at,
                    'id' => 'clm_' . $claim->id . '_r',
                    'date' => $claimDate,
                    'ref' => 'CLM',
                    'inv' => $claimInv,
                    'desc' => 'Claim Replacement: ' . ($claim->replacementProduct->name ?? 'Battery') . ' (' . $claim->claim_no . ')',
                    'qty' => 1, 'debit' => (float)$claim->replacement_sales_price, 'credit' => 0,
                    'priority' => 31
                ];
            }
        }

        // 9. Claim Credit Notes (CIR)
        $crnDateCol = $this->getDateColumn('claim_credit_notes');
        $crNotes = $this->ledgerQuery(\App\Models\ClaimCreditNote::class)->where('party_id', $id)
            ->whereIn('party_type', $typeArray)
            ->where('status', 'Posted')
            ->whereBetween(DB::raw($crnDateCol), [$start, $end])
            ->get();
        foreach ($crNotes as $crn) {
            $crnDate = $crn->date ?? $crn->entry_date ?? substr((string)$crn->created_at, 0, 10);
            $crnInv = preg_replace('/[^0-9]/', '', $crn->voucher_no ?? '0');
            $netTotal = (float)($crn->net_total ?? 0);

            $transactions[] = [
                'created_at' => $crn->created_at,
                'id' => 'crn_' . $crn->id,
                'date' => $crnDate,
                'ref' => 'CIR',
                'inv' => $crnInv,
                'desc' => 'Claim Credit Note (' . $crn->voucher_no . ')',
                'qty' => (float)DB::table('claim_credit_note_items')->where('claim_credit_note_id', $crn->id)->sum('quantity'),
                'debit' => $netTotal,
                'credit' => 0,
                'priority' => 32,
            ];
        }

        // 10. Adjustment Vouchers (AV)
        $avDateCol = $this->getDateColumn('adjustment_vouchers');
        $avs = $this->ledgerQuery(\App\Models\AdjustmentVoucher::class)->whereIn('status', ['posted', 'Posted'])
            ->whereBetween(DB::raw($avDateCol), [$start, $end])
            ->where(function($q) use ($id, $typeArray) {
                $q->where(function($q1) use ($id, $typeArray) {
                    $q1->where('party_id', $id)->whereIn('party_type', $typeArray);
                });
                $q->orWhere(function($q2) use ($id) {
                    $q2->whereJsonContains('account_id', (string)$id)
                       ->orWhereJsonContains('account_id', (int)$id);
                });
            })->get();

        foreach ($avs as $av) {
            $narrIds = json_decode($av->narration_id, true) ?? [];
            $refNos = json_decode($av->reference_no, true) ?? [];
            $qtys = json_decode($av->qty, true) ?? [];
            
            // Header match check
            if ($av->party_id == $id && in_array($av->party_type, $typeArray)) {
                $accIds = json_decode($av->account_id, true) ?? [];
                $accHeads = json_decode($av->account_head, true) ?? [];
                $amounts = json_decode($av->amount, true) ?? [];
                
                foreach ($accIds as $i => $a_id) {
                    $rType = $accHeads[$i] ?? '';
                    $destName = '';
                    if ($rType === 'vendor') {
                        $destName = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $a_id)->value('name');
                    } elseif ($rType === 'customer' || $rType === 'walkin') {
                        $destName = \Illuminate\Support\Facades\DB::table('customers')->where('id', $a_id)->value('customer_name');
                    } else {
                        $destName = \Illuminate\Support\Facades\DB::table('accounts')->where('id', $a_id)->value('title');
                    }
                    
                    $headerNarr = '';
                    if (isset($narrIds[$i])) {
                        if (is_numeric($narrIds[$i])) {
                            $headerNarr = \Illuminate\Support\Facades\DB::table('narrations')->where('id', $narrIds[$i])->value('narration');
                        } else {
                            $headerNarr = $narrIds[$i];
                        }
                    }

                    $rowRef = '';
                    if (is_array($refNos)) {
                        $rowRef = trim((string)($refNos[$i] ?? ''));
                    } elseif (is_string($av->reference_no)) {
                        $rowRef = trim($av->reference_no);
                    }
                    if (strtolower($rowRef) === 'null') {
                        $rowRef = '';
                    }
                    $rowInv = $av->avid;
                    
                    $headerDescParts = [];
                    if ($headerNarr) $headerDescParts[] = $headerNarr;
                    if (!empty($av->remarks)) $headerDescParts[] = $av->remarks;
                    if ($destName) $headerDescParts[] = $destName;
                    $headerDesc = !empty($headerDescParts) ? implode(' ; ', $headerDescParts) : 'Adjustment Voucher';
                    if ($rowRef !== '') {
                        $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        $headerDesc .= ' (' . $refLabel . ')';
                    }

                    $rowAmt = (float)($amounts[$i] ?? 0);
                    $rowQty = (float)($qtys[$i] ?? 0);
                    if ($rowAmt > 0 || $rowQty > 0) {
                        $transactions[] = [
                            'created_at' => $av->created_at,
                            'id' => $av->id . '_h_' . $i,
                            'date' => $av->entry_date ?: $av->created_at,
                            'ref' => 'AV',
                            'inv' => $rowInv,
                            'desc' => $headerDesc,
                            'qty' => $rowQty,
                            'debit' => $rowAmt,
                            'credit' => 0,
                            'priority' => 61
                        ];
                    }
                }
            }

            // Row match check
            $accIds = json_decode($av->account_id, true) ?? [];
            $accHeads = json_decode($av->account_head, true) ?? [];
            $amounts = json_decode($av->amount, true) ?? [];

            foreach ($accIds as $idx => $aid) {
                $rowType = $accHeads[$idx] ?? '';
                if ($aid == $id && in_array($rowType, $typeArray)) {
                    $narrText = '';
                    if (isset($narrIds[$idx])) {
                        if (is_numeric($narrIds[$idx])) {
                            $narrText = \Illuminate\Support\Facades\DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                        } else {
                            $narrText = $narrIds[$idx];
                        }
                    }

                    $rowRef = '';
                    if (is_array($refNos)) {
                        $rowRef = trim((string)($refNos[$idx] ?? ''));
                    } elseif (is_string($av->reference_no)) {
                        $rowRef = trim($av->reference_no);
                    }
                    if (strtolower($rowRef) === 'null') {
                        $rowRef = '';
                    }
                    $rowInv = $av->avid;

                    $descParts = [];
                    if ($narrText) $descParts[] = $narrText;
                    if (!empty($av->remarks)) $descParts[] = $av->remarks;

                    $sourceName = '';
                    $pType = $av->party_type;
                    $pId = $av->party_id;
                    if ($pType === 'vendor') {
                        $sourceName = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $pId)->value('name');
                    } elseif ($pType === 'customer' || $pType === 'walkin') {
                        $sourceName = \Illuminate\Support\Facades\DB::table('customers')->where('id', $pId)->value('customer_name');
                    } else {
                        $sourceName = \Illuminate\Support\Facades\DB::table('accounts')->where('id', $pId)->value('title');
                    }
                    if ($sourceName) $descParts[] = $sourceName;

                    $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Adjustment Voucher';
                    if ($rowRef !== '') {
                        $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        $desc .= ' (' . $refLabel . ')';
                    }

                    $rowAmt = (float)($amounts[$idx] ?? 0);
                    $rowQty = (float)($qtys[$idx] ?? 0);
                    if ($rowAmt > 0 || $rowQty > 0) {
                        $transactions[] = [
                            'created_at' => $av->created_at,
                            'id' => $av->id . '_' . $idx,
                            'date' => $av->entry_date ?: $av->created_at,
                            'ref' => 'AV',
                            'inv' => $rowInv,
                            'desc' => $desc,
                            'qty' => $rowQty,
                            'debit' => 0,
                            'credit' => $rowAmt,
                            'priority' => 61
                        ];
                    }
                }
            }
        }

        $this->sortLedgerDetailsByCreatedAt($transactions);

        return $transactions;
    }

    public function calculateOpeningBalance($type, $id, $date)
    {
        if ($type === 'account') {
            $account = $this->ledgerQuery(Account::class)->find($id);
            if (!$account) return 0;
            $baseOp = (float)($account->opening_balance ?? 0);
        } else {
            $party = ($type === 'customer')
                ? $this->ledgerQuery(Customer::class)->find($id)
                : $this->ledgerQuery(Vendor::class)->find($id);
            if (!$party) return 0;
            $baseOp = (float)($party->opening_balance ?? 0);
        }

        $prevDate = date('Y-m-d', strtotime($date . ' -1 day'));
        if ($prevDate < '2000-01-01') {
            return $baseOp;
        }

        $txs = $this->fetchTransactions($type, $id, '2000-01-01', $prevDate);
        $debits = 0;
        $credits = 0;
        foreach ($txs as $t) {
            $debits += (float)($t['debit'] ?? 0);
            $credits += (float)($t['credit'] ?? 0);
        }

        return $baseOp + $debits - $credits;
    }

    public function fetchTransactions($type, $id, $start, $end) {
        $typeArray = ($type === 'customer') ? ['customer', 'walking', 'walkin'] : [$type];
        $transactions = [];

        if ($type == 'account') {
            // Receipts
            $rvDateCol = $this->getDateColumn('receipts_vouchers', 'receipt_date');
            $rvs = $this->ledgerQuery(ReceiptsVoucher::class)->where(function($q) use ($id) {
                    $q->where('party_id', $id)
                      ->orWhereJsonContains('row_account_id', (string)$id)
                      ->orWhereJsonContains('row_account_id', (int)$id)
                      ->orWhereJsonContains('discount_account_id', (string)$id)
                      ->orWhereJsonContains('discount_account_id', (int)$id);
                })
                ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($rvDateCol), [$start, $end])->get();
            
            foreach($rvs as $rv) {
                $accIds = json_decode($rv->row_account_id ?? '', true) ?? [];
                $amounts = json_decode($rv->amount ?? '', true) ?? [];
                $narrIds = json_decode($rv->narration_id ?? '', true) ?? [];
                $discAccIds = json_decode($rv->discount_account_id ?? '', true) ?? [];
                $discounts = json_decode($rv->discount_value ?? '', true) ?? [];
                $kgs = json_decode($rv->kg ?? '', true) ?? [];
                $rates = is_array($rv->rate) ? $rv->rate : (json_decode($rv->rate ?? '', true) ?? []);
                $refNos = json_decode($rv->reference_no ?? '', true) ?? [];

                $totalKg = 0.0;
                if (is_array($kgs)) {
                    foreach ($kgs as $k) { $totalKg += (float)$k; }
                } elseif (is_numeric($rv->kg ?? null)) {
                    $totalKg = (float)$rv->kg;
                }
                
                // Get party name
                $partyName = '';
                $rvType = strtolower((string)($rv->type ?? ''));
                if (in_array($rvType, ['customer', 'walkin', 'walking', 'subcustomer'])) {
                    $partyName = DB::table('customers')->where('id', $rv->party_id)->value('customer_name');
                } elseif (in_array($rvType, ['vendor', 'supplier'])) {
                    $partyName = DB::table('vendors')->where('id', $rv->party_id)->value('name');
                } elseif ($rvType === 'account' || is_numeric($rvType)) {
                    $partyName = DB::table('accounts')->where('id', $rv->party_id)->value('title');
                }
                if (!$partyName && $rv->party_id) {
                    $partyName = DB::table('customers')->where('id', $rv->party_id)->value('customer_name')
                        ?: DB::table('vendors')->where('id', $rv->party_id)->value('name')
                        ?: DB::table('accounts')->where('id', $rv->party_id)->value('title');
                }

                $ref = 'RV';
                $inv = $rv->rvid;

                if (str_starts_with($rv->remarks ?? '', 'Auto-generated from Sale:')) {
                    $ref = 'SJ';
                    $inv = trim(str_replace('Auto-generated from Sale:', '', $rv->remarks));
                }

                if ($rv->party_id == $id) {
                    $totAmt = $this->cleanNum($rv->total_amount) + $this->sumVoucherDiscounts($rv);
                    if ($totAmt > 0) {
                        $transactions[] = [
                            'created_at' => $rv->created_at,
                            'id' => $rv->id . '_h',
                            'date' => $rv->entry_date ?: $rv->created_at,
                            'ref' => $ref,
                            'inv' => $inv,
                            'desc' => $rv->remarks ?? 'Receipt Voucher (Source Party)',
                            'price' => 0, 'qty' => $totalKg, 'debit' => 0, 'credit' => $totAmt,
                            'priority' => 60
                        ];
                    }
                }

                foreach ($accIds as $idx => $aid) {
                    if ($aid == $id) {
                        $rowAmount = $this->cleanNum($amounts[$idx] ?? 0);
                        $rowKg = (float)($kgs[$idx] ?? 0);
                        $rowRate = (float)($rates[$idx] ?? 0);
                        if ($rowRate <= 0 && $rowKg > 0 && $rowAmount > 0) {
                            $rowRate = round($rowAmount / $rowKg, 2);
                        }
                        $rowNarr = '';
                        if (isset($narrIds[$idx])) {
                            if (is_numeric($narrIds[$idx])) {
                                $rowNarr = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                            } else {
                                $rowNarr = $narrIds[$idx];
                            }
                        }

                        $rowRef = '';
                        if (is_array($refNos)) {
                            $rowRef = trim((string)($refNos[$idx] ?? ''));
                        } elseif (is_string($rv->reference_no)) {
                            $rowRef = trim($rv->reference_no);
                        }
                        if (strtolower($rowRef) === 'null') {
                            $rowRef = '';
                        }

                        $rowInv = $inv;

                        $accName = DB::table('accounts')->where('id', $aid)->value('title');

                        $descParts = [];
                        if ($rowNarr) $descParts[] = $rowNarr;
                        if (!empty($rv->remarks) && !str_starts_with($rv->remarks, 'Auto-generated from Sale:')) {
                            $descParts[] = $rv->remarks;
                        }
                        $desc = !empty($descParts) ? implode(' : ', $descParts) : 'Receipt Voucher';
                        
                        $desc = $partyName ? $desc . ' : ' . $partyName : $desc;
                        if (!str_starts_with($rv->remarks ?? '', 'Auto-generated from Sale:') && $rowRef !== '') {
                            $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                            $desc .= ' (' . $refLabel . ')';
                        }

                        $transactions[] = [
                            'created_at' => $rv->created_at,
                            'id' => $rv->id . '_' . $idx,
                            'date' => $rv->entry_date ?: $rv->created_at,
                            'ref' => $ref,
                            'inv' => $rowInv,
                            'desc' => $desc,
                            'price' => $rowRate, 'qty' => $rowKg, 'debit' => $rowAmount, 'credit' => 0,
                            'priority' => 60
                        ];
                    }
                }

                foreach ($discAccIds as $idx => $daid) {
                    if ($daid != $id) {
                        continue;
                    }
                    $rowDiscount = (float)($discounts[$idx] ?? 0);
                    if ($rowDiscount <= 0) {
                        continue;
                    }

                    $ref = 'RV';
                    $discInv = $rv->rvid;
                    $refLabel = '';
                    if (str_starts_with($rv->remarks ?? '', 'Auto-generated from Sale:')) {
                        $ref = 'SJ';
                        $discInv = trim(str_replace('Auto-generated from Sale:', '', $rv->remarks));
                    } else {
                        $rowRef = '';
                        if (is_array($refNos)) {
                            $rowRef = trim((string)($refNos[$idx] ?? ''));
                        } elseif (is_string($rv->reference_no)) {
                            $rowRef = trim($rv->reference_no);
                        }
                        if (strtolower($rowRef) === 'null') {
                            $rowRef = '';
                        }
                        if ($rowRef !== '') {
                            $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        }
                    }

                    $desc = $this->voucherDiscountDescription($daid);
                    $desc = $partyName ? $desc . ' : ' . $partyName : $desc;
                    if ($refLabel !== '') {
                        $desc .= ' (' . $refLabel . ')';
                    }

                    $transactions[] = [
                        'created_at' => $rv->created_at,
                        'id' => $rv->id . '_discacc_' . $idx,
                        'date' => $rv->entry_date ?: $rv->created_at,
                        'ref' => $ref,
                        'inv' => $discInv,
                        'desc' => $desc,
                        'price' => 0, 'qty' => 0, 'debit' => $rowDiscount, 'credit' => 0,
                        'priority' => 61
                    ];
                }
            }
            // Payments
            $pvDateCol = $this->getDateColumn('payment_vouchers', 'receipt_date');
            $pvs = $this->ledgerQuery(PaymentVoucher::class)->where(function($q) use ($id) {
                    $q->where('party_id', $id)
                      ->orWhereJsonContains('row_account_id', (string)$id)
                      ->orWhereJsonContains('row_account_id', (int)$id)
                      ->orWhereJsonContains('discount_account_id', (string)$id)
                      ->orWhereJsonContains('discount_account_id', (int)$id);
                })
                ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($pvDateCol), [$start, $end])->get();
            foreach($pvs as $pv) {
                $accIds = json_decode($pv->row_account_id ?? '', true) ?? [];
                $amounts = json_decode($pv->amount ?? '', true) ?? [];
                $narrIds = json_decode($pv->narration_id ?? '', true) ?? [];
                $discAccIds = json_decode($pv->discount_account_id ?? '', true) ?? [];
                $discounts = json_decode($pv->discount_value ?? '', true) ?? [];
                $pvKgs = json_decode($pv->kg ?? '', true) ?? [];
                $pvRates = is_array($pv->rate) ? $pv->rate : (json_decode($pv->rate ?? '', true) ?? []);
                $refNos = json_decode($pv->reference_no ?? '', true) ?? [];

                $pvTotalKg = 0.0;
                if (is_array($pvKgs)) {
                    foreach ($pvKgs as $k) { $pvTotalKg += (float)$k; }
                } elseif (is_numeric($pv->kg ?? null)) {
                    $pvTotalKg = (float)$pv->kg;
                }
                
                // Get party name
                $partyName = '';
                $pvType = strtolower((string)($pv->type ?? ''));
                if (in_array($pvType, ['customer', 'walkin', 'walking', 'subcustomer'])) {
                    $partyName = DB::table('customers')->where('id', $pv->party_id)->value('customer_name');
                } elseif (in_array($pvType, ['vendor', 'supplier'])) {
                    $partyName = DB::table('vendors')->where('id', $pv->party_id)->value('name');
                } elseif ($pvType === 'account' || is_numeric($pvType)) {
                    $partyName = DB::table('accounts')->where('id', $pv->party_id)->value('title');
                }
                if (!$partyName && $pv->party_id) {
                    $partyName = DB::table('customers')->where('id', $pv->party_id)->value('customer_name')
                        ?: DB::table('vendors')->where('id', $pv->party_id)->value('name')
                        ?: DB::table('accounts')->where('id', $pv->party_id)->value('title');
                }

                if ($pv->party_id == $id) {
                    $totAmt = (float)$pv->total_amount + $this->sumVoucherDiscounts($pv);
                    if ($totAmt > 0) {
                        $validRefs = [];
                        if (is_array($refNos)) {
                            foreach ($refNos as $r) {
                                $rStr = trim((string)$r);
                                if ($rStr !== '' && strtolower($rStr) !== 'null') {
                                    $validRefs[] = $rStr;
                                }
                            }
                        } elseif (is_string($pv->reference_no)) {
                            $rStr = trim($pv->reference_no);
                            if ($rStr !== '' && strtolower($rStr) !== 'null') {
                                $validRefs[] = $rStr;
                            }
                        }
                        $headerInv = $pv->pvid;
                        $refLabel = '';
                        if (!empty($validRefs)) {
                            $pvRefStr = implode(', ', array_unique($validRefs));
                            $refLabel = (stripos($pvRefStr, 'ref') !== false) ? $pvRefStr : ('Ref# ' . $pvRefStr);
                        }
                        $headerDesc = $pv->remarks ?? 'Payment Voucher (Destination Party)';
                        if ($refLabel !== '') {
                            $headerDesc .= ' (' . $refLabel . ')';
                        }

                        $transactions[] = [
                            'created_at' => $pv->created_at,
                            'id' => $pv->id . '_h',
                            'date' => $pv->entry_date ?: $pv->created_at,
                            'ref' => 'PV',
                            'inv' => $headerInv,
                            'desc' => $headerDesc,
                            'price' => 0, 'qty' => $pvTotalKg, 'debit' => $totAmt, 'credit' => 0,
                            'priority' => 60
                        ];
                    }
                }

                foreach ($accIds as $idx => $aid) {
                    if ($aid == $id) {
                        $rowAmount = (float)($amounts[$idx] ?? 0);
                        $rowKg = (float)($pvKgs[$idx] ?? 0);
                        $rowRate = (float)($pvRates[$idx] ?? 0);
                        if ($rowRate <= 0 && $rowKg > 0 && $rowAmount > 0) {
                            $rowRate = round($rowAmount / $rowKg, 2);
                        }
                        $rowNarr = '';
                        if (isset($narrIds[$idx])) {
                            if (is_numeric($narrIds[$idx])) {
                                $rowNarr = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                            } else {
                                $rowNarr = $narrIds[$idx];
                            }
                        }

                        $rowRef = '';
                        if (is_array($refNos)) {
                            $rowRef = trim((string)($refNos[$idx] ?? ''));
                        } elseif (is_string($pv->reference_no)) {
                            $rowRef = trim($pv->reference_no);
                        }
                        if (strtolower($rowRef) === 'null') {
                            $rowRef = '';
                        }
                        $rowInv = $pv->pvid;

                        $descParts = [];
                        if ($rowNarr) $descParts[] = $rowNarr;
                        if (!empty($pv->remarks)) $descParts[] = $pv->remarks;
                        $baseDesc = !empty($descParts) ? implode(' ; ', $descParts) : 'Payment';
                        
                        $desc = $partyName ? $baseDesc . ' : ' . $partyName : $baseDesc;
                        if ($rowRef !== '') {
                            $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                            $desc .= ' (' . $refLabel . ')';
                        }

                        $transactions[] = [
                            'created_at' => $pv->created_at,
                            'id' => $pv->id . '_' . $idx,
                            'date' => $pv->entry_date ?: $pv->created_at,
                            'ref' => 'PV',
                            'inv' => $rowInv,
                            'desc' => $desc,
                            'price' => $rowRate, 'qty' => $rowKg, 'debit' => 0, 'credit' => $rowAmount,
                            'priority' => 60
                        ];
                    }
                }

                foreach ($discAccIds as $idx => $daid) {
                    if ($daid != $id) {
                        continue;
                    }
                    $rowDiscount = (float)($discounts[$idx] ?? 0);
                    if ($rowDiscount <= 0) {
                        continue;
                    }

                    $rowRef = '';
                    if (is_array($refNos)) {
                        $rowRef = trim((string)($refNos[$idx] ?? ''));
                    } elseif (is_string($pv->reference_no)) {
                        $rowRef = trim($pv->reference_no);
                    }
                    if (strtolower($rowRef) === 'null') {
                        $rowRef = '';
                    }
                    $discInv = $pv->pvid;

                    $desc = $this->voucherDiscountDescription($daid);
                    $desc = $partyName ? $desc . ' : ' . $partyName : $desc;
                    if ($rowRef !== '') {
                        $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        $desc .= ' (' . $refLabel . ')';
                    }

                    $transactions[] = [
                        'created_at' => $pv->created_at,
                        'id' => $pv->id . '_discacc_' . $idx,
                        'date' => $pv->entry_date ?: $pv->created_at,
                        'ref' => 'PV',
                        'inv' => $discInv,
                        'desc' => $desc,
                        'price' => 0, 'qty' => 0, 'debit' => 0, 'credit' => $rowDiscount,
                        'priority' => 61
                    ];
                }
            }
            // Incomes
            $ivDateCol = $this->getDateColumn('income_vouchers');
            $ivs = $this->ledgerQuery(\App\Models\IncomeVoucher::class)->where(function($q) use ($id) {
                    $q->where('account_id', $id)
                      ->orWhereJsonContains('party_id', (string)$id)
                      ->orWhereJsonContains('party_id', (int)$id);
                })
                ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($ivDateCol), [$start, $end])->get();
            foreach($ivs as $iv) {
                $pIds = json_decode($iv->party_id, true) ?? [];
                $amounts = json_decode($iv->amount, true) ?? [];
                $types = json_decode($iv->party_type, true) ?? [];
                $narrIds = json_decode($iv->narration_id, true) ?? [];
                $refNos = json_decode($iv->reference_no, true) ?? [];

                if ($iv->account_id == $id) {
                    foreach($pIds as $idx => $pid) {
                        $rowAmount = (float)($amounts[$idx] ?? 0);
                        if ($rowAmount <= 0) continue;

                        $rowNarr = '';
                        if (isset($narrIds[$idx])) {
                            if (is_numeric($narrIds[$idx])) {
                                $rowNarr = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                            } else {
                                $rowNarr = $narrIds[$idx];
                            }
                        }

                        $partyName = '';
                        $pType = strtolower($types[$idx] ?? '');
                        if (is_numeric($pType) || $pType === 'expense') {
                            $partyName = DB::table('accounts')->where('id', $pid)->value('title');
                        } elseif ($pType === 'vendor') {
                            $partyName = DB::table('vendors')->where('id', $pid)->value('name');
                        } elseif (in_array($pType, ['customer', 'walkin', 'subcustomer'])) {
                            $partyName = DB::table('customers')->where('id', $pid)->value('customer_name');
                        }

                        $baseDesc = $rowNarr ?: ($iv->remarks ?? 'Income Voucher (Deposit)');
                        $desc = $partyName ? $baseDesc . ' ; ' . $partyName : $baseDesc;
                        $rowRef = is_array($refNos) ? trim((string)($refNos[$idx] ?? '')) : trim((string)$iv->reference_no);
                        if (strtolower($rowRef) === 'null') $rowRef = '';
                        if ($rowRef !== '') {
                            $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                            $desc .= ' (' . $refLabel . ')';
                        }

                        $transactions[] = [
                            'created_at' => $iv->created_at,
                            'id' => $iv->id . '_h_' . $idx,
                            'date' => $iv->entry_date ?: $iv->created_at,
                            'ref' => 'IV',
                            'inv' => $iv->ivid,
                            'desc' => $desc,
                            'price' => 0, 'qty' => 0, 'debit' => $rowAmount, 'credit' => 0,
                            'priority' => 60
                        ];
                    }
                }
                
                foreach($pIds as $idx => $pid) {
                    $pType = strtolower($types[$idx] ?? '');
                    if ($pid == $id && (is_numeric($pType) || $pType === 'expense')) {
                        $rowNarr = '';
                        if (isset($narrIds[$idx])) {
                            if (is_numeric($narrIds[$idx])) {
                                $rowNarr = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                            } else {
                                $rowNarr = $narrIds[$idx];
                            }
                        }
                        
                        $hType = strtolower($iv->account_head ?? '');
                        $depositAccName = '';
                        if ($hType === 'vendor') {
                            $depositAccName = DB::table('vendors')->where('id', $iv->account_id)->value('name');
                        } elseif (in_array($hType, ['customer', 'walkin', 'subcustomer'])) {
                            $depositAccName = DB::table('customers')->where('id', $iv->account_id)->value('customer_name');
                        } else {
                            $depositAccName = DB::table('accounts')->where('id', $iv->account_id)->value('title');
                        }
                        $baseDesc = $rowNarr ?: ($iv->remarks ?? 'Income Voucher (Source)');
                        $desc = $depositAccName ? $baseDesc . ' ; ' . $depositAccName : $baseDesc;
                        $rowRef = is_array($refNos) ? trim((string)($refNos[$idx] ?? '')) : trim((string)$iv->reference_no);
                        if (strtolower($rowRef) === 'null') $rowRef = '';
                        if ($rowRef !== '') {
                            $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                            $desc .= ' (' . $refLabel . ')';
                        }
                        
                        $transactions[] = [
                            'created_at' => $iv->created_at,
                            'id' => $iv->id . '_' . $idx,
                            'date' => $iv->entry_date ?: $iv->created_at,
                            'ref' => 'IV',
                            'inv' => $iv->ivid,
                            'desc' => $desc,
                            'price' => 0, 'qty' => 0, 'debit' => 0, 'credit' => (float)($amounts[$idx] ?? 0),
                            'priority' => 60
                        ];
                    }
                }
            }

            // Expenses
            $evDateCol = $this->getDateColumn('expense_vouchers');
            $evs = $this->ledgerQuery(\App\Models\ExpenseVoucher::class)->where(function($q) use ($id) {
                    $q->where('party_id', $id)
                      ->orWhereJsonContains('row_account_id', (string)$id)
                      ->orWhereJsonContains('row_account_id', (int)$id);
                })
                ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($evDateCol), [$start, $end])->get();
            foreach($evs as $ev) {
                $accIds = json_decode($ev->row_account_id, true) ?? [];
                $amounts = json_decode($ev->amount, true) ?? [];
                $narrIds = json_decode($ev->narration_id, true) ?? [];

                if ($ev->party_id == $id && (is_numeric($ev->type ?? '') || in_array($ev->type, ['vendor', 'customer', 'walkin', 'walking', 'subcustomer']))) {
                    foreach ($accIds as $idx => $aid) {
                        $rowAmount = (float)($amounts[$idx] ?? 0);
                        if ($rowAmount <= 0) continue;

                        $rowNarr = '';
                        if (isset($narrIds[$idx])) {
                            if (is_numeric($narrIds[$idx])) {
                                $rowNarr = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                            } else {
                                $rowNarr = $narrIds[$idx];
                            }
                        }

                        $destAccTitle = DB::table('accounts')->where('id', $aid)->value('title');
                        $descParts = array_filter([$rowNarr, $destAccTitle, $ev->remarks]);
                        $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Expense Voucher';

                        $transactions[] = [
                            'created_at' => $ev->created_at,
                            'id' => $ev->id . '_h_' . $idx,
                            'date' => $ev->entry_date ?: $ev->created_at,
                            'ref' => 'EV',
                            'inv' => $ev->evid,
                            'desc' => $desc,
                            'price' => 0, 'qty' => 0, 'debit' => 0, 'credit' => $rowAmount,
                            'priority' => 60
                        ];
                    }
                }

                foreach($accIds as $idx => $aid) {
                    if ($aid == $id) {
                        $rowNarr = '';
                        if (isset($narrIds[$idx])) {
                            if (is_numeric($narrIds[$idx])) {
                                $rowNarr = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                            } else {
                                $rowNarr = $narrIds[$idx];
                            }
                        }
                        
                        $partyName = '';
                        if (is_numeric($ev->type ?? '')) {
                            $partyName = DB::table('accounts')->where('id', $ev->party_id)->value('title');
                        } elseif ($ev->type === 'vendor') {
                            $partyName = DB::table('vendors')->where('id', $ev->party_id)->value('name');
                        } elseif (in_array($ev->type, ['customer', 'walkin', 'walking', 'subcustomer'])) {
                            $partyName = DB::table('customers')->where('id', $ev->party_id)->value('customer_name');
                        }

                        $descParts = array_filter([$rowNarr, $ev->remarks]);
                        $baseDesc = !empty($descParts) ? implode(' ; ', $descParts) : 'Expense Voucher';
                        $desc = $partyName ? $baseDesc . ' ; ' . $partyName : $baseDesc;

                        $transactions[] = [
                            'created_at' => $ev->created_at,
                            'id' => $ev->id . '_' . $idx,
                            'date' => $ev->entry_date ?: $ev->created_at,
                            'ref' => 'EV',
                            'inv' => $ev->evid,
                            'desc' => $desc,
                            'price' => 0, 'qty' => 0, 'debit' => (float)($amounts[$idx] ?? 0), 'credit' => 0,
                            'priority' => 60
                        ];
                    }
                }
            }
            // JVs
            $jvDateCol = $this->getDateColumn('journal_vouchers');
            $jvs = $this->ledgerQuery(JournalVoucher::class)->where(function($q) use ($id) {
                    $q->whereJsonContains('party_id', (string)$id)
                      ->orWhereJsonContains('party_id', (int)$id);
                })
                ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($jvDateCol), [$start, $end])->get();
            foreach($jvs as $jv) {
                $pIds = json_decode($jv->party_id, true) ?? [];
                $debits = json_decode($jv->debit, true) ?? [];
                $credits = json_decode($jv->credit, true) ?? [];
                foreach($pIds as $idx => $pid) {
                    if ($pid == $id) {
                        $ref = 'JV';
                        $inv = $jv->jvid;
                        $desc = $jv->remarks ?? 'Journal Voucher';
                        
                        if (str_starts_with($inv, 'PJ-') || str_starts_with($inv, 'PRJ-')) {
                            $isPrj = str_starts_with($inv, 'PRJ-');
                            $inv_num = preg_replace('/^(PRJ|PJ)-[A-Z]+-/', '', $inv);
                            $ref = $isPrj ? 'PRJ' : 'PJ';
                            $inv = $inv_num;

                            $pTypes = json_decode($jv->party_type, true) ?? [];
                            $oppType = $pTypes[0] ?? null;
                            $oppId = $pIds[0] ?? null;

                            if ($oppType && $oppId) {
                                $oppType = strtolower($oppType);
                                if ($oppType === 'vendor') {
                                    $partyName = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $oppId)->value('name');
                                    $desc = 'Vendor: ' . ($partyName ?: 'Unknown');
                                } elseif (in_array($oppType, ['customer', 'walkin', 'walking', 'subcustomer'])) {
                                    $partyName = \Illuminate\Support\Facades\DB::table('customers')->where('id', $oppId)->value('customer_name');
                                    $desc = ucfirst($oppType) . ': ' . ($partyName ?: 'Unknown');
                                }
                            }
                        } elseif (str_starts_with($inv, 'SJ-DISC-') || str_starts_with($inv, 'SR-DISC-')) {
                            $isSrDisc = str_starts_with($inv, 'SR-DISC-');
                            if ($isSrDisc) {
                                $ref = 'SRJ';
                                $invRaw = preg_replace('/^SR-DISC-/', '', $inv);
                                $inv = preg_replace('/[^0-9]/', '', substr($invRaw, strlen('SR-'))) ?: $invRaw;
                            } else {
                                $ref = 'SJ';
                                $inv = preg_replace('/^SJ-DISC-/', '', $inv);
                            }

                            $otherIdx = $idx == 0 ? 1 : 0;
                            $oppTypes = json_decode($jv->party_type, true) ?? [];
                            $oppType = strtolower((string) ($oppTypes[$otherIdx] ?? ''));
                            $oppId = $pIds[$otherIdx] ?? null;
                            $oppName = null;

                            if ($oppId) {
                                if ($oppType === 'vendor') {
                                    $oppName = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $oppId)->value('name');
                                } elseif (in_array($oppType, ['customer', 'walkin', 'walking', 'subcustomer'], true)) {
                                    $oppName = \Illuminate\Support\Facades\DB::table('customers')->where('id', $oppId)->value('customer_name');
                                } else {
                                    $acc = $this->ledgerQuery(\App\Models\Account::class)->find($oppId);
                                    $oppName = $acc?->title;
                                }
                            }

                            $prefix = $isSrDisc ? 'Sale Return Discount' : 'Sale Discount';
                            $desc = $oppName ? ($prefix . ' : ' . $oppName) : $prefix;
                        }

                        $transactions[] = [
                            'created_at' => $jv->created_at,
                            'id' => $jv->id,
                            'date' => $jv->entry_date ?: $jv->created_at,
                            'ref' => $ref,
                            'inv' => $inv,
                            'desc' => $desc,
                            'price' => 0, 'qty' => 0, 
                            'debit' => (float)($debits[$idx] ?? 0), 
                            'credit' => (float)($credits[$idx] ?? 0),
                            'priority' => str_starts_with($jv->jvid, 'PJ-') ? 2 : 50
                        ];
                    }
                }
            }

            // AVs
            $avDateCol = $this->getDateColumn('adjustment_vouchers');
            $avs = $this->ledgerQuery(\App\Models\AdjustmentVoucher::class)->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($avDateCol), [$start, $end])
                ->where(function($q) use ($id) {
                    $q->where('party_id', $id)
                      ->orWhereJsonContains('account_id', (string)$id)
                      ->orWhereJsonContains('account_id', (int)$id);
                })->get();
            
            foreach($avs as $av) {
                $accIds = json_decode($av->account_id, true) ?? [];
                $amounts = json_decode($av->amount, true) ?? [];
                $narrIds = json_decode($av->narration_id, true) ?? [];
                $accHeads = json_decode($av->account_head, true) ?? [];
                $refNos = json_decode($av->reference_no, true) ?? [];
                $qtys = json_decode($av->qty, true) ?? [];

                // Header check
                if ($av->party_id == $id && is_numeric($av->party_type)) {
                    foreach ($accIds as $i => $a_id) {
                        $rType = $accHeads[$i] ?? '';
                        $destName = '';
                        if ($rType === 'vendor') {
                            $destName = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $a_id)->value('name');
                        } elseif ($rType === 'customer' || $rType === 'walkin') {
                            $destName = \Illuminate\Support\Facades\DB::table('customers')->where('id', $a_id)->value('customer_name');
                        } else {
                            $destName = \Illuminate\Support\Facades\DB::table('accounts')->where('id', $a_id)->value('title');
                        }
                        
                        $headerNarr = '';
                        if (isset($narrIds[$i])) {
                            if (is_numeric($narrIds[$i])) {
                                $headerNarr = \Illuminate\Support\Facades\DB::table('narrations')->where('id', $narrIds[$i])->value('narration');
                            } else {
                                $headerNarr = $narrIds[$i];
                            }
                        }

                        $rowRef = '';
                        if (is_array($refNos)) {
                            $rowRef = trim((string)($refNos[$i] ?? ''));
                        } elseif (is_string($av->reference_no)) {
                            $rowRef = trim($av->reference_no);
                        }
                        if (strtolower($rowRef) === 'null') {
                            $rowRef = '';
                        }
                        $rowInv = $av->avid;
                        $refLabel = '';
                        if ($rowRef !== '') {
                            $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        }
                        
                        $headerDescParts = [];
                        if ($headerNarr) $headerDescParts[] = $headerNarr;
                        if (!empty($av->remarks)) $headerDescParts[] = $av->remarks;
                        if ($destName) $headerDescParts[] = $destName;
                        if ($refLabel !== '') $headerDescParts[] = '(' . $refLabel . ')';
                        $headerDesc = !empty($headerDescParts) ? implode(' ; ', $headerDescParts) : 'Adjustment Voucher';

                        $rowAmt = (float)($amounts[$i] ?? 0);
                        $rowQty = (float)($qtys[$i] ?? 0);
                        $rowPrice = ($rowQty > 0 && $rowAmt > 0) ? round($rowAmt / $rowQty, 2) : 0;
                        if ($rowAmt > 0 || $rowQty > 0) {
                            $transactions[] = [
                                'created_at' => $av->created_at,
                                'id' => $av->id . '_h_' . $i,
                                'date' => $av->entry_date ?: $av->created_at,
                                'ref' => 'AV',
                                'inv' => $rowInv,
                                'desc' => $headerDesc,
                                'price' => $rowPrice, 'qty' => $rowQty, 
                                'debit' => $rowAmt, 
                                'credit' => 0,
                                'priority' => 61
                            ];
                        }
                    }
                }

                // Row check
                foreach($accIds as $idx => $aid) {
                    $rowType = $accHeads[$idx] ?? '';
                    if ($aid == $id && is_numeric($rowType)) {
                        $narrText = '';
                        if (isset($narrIds[$idx])) {
                            if (is_numeric($narrIds[$idx])) {
                                $narrText = \Illuminate\Support\Facades\DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                            } else {
                                $narrText = $narrIds[$idx];
                            }
                        }

                        $rowRef = '';
                        if (is_array($refNos)) {
                            $rowRef = trim((string)($refNos[$idx] ?? ''));
                        } elseif (is_string($av->reference_no)) {
                            $rowRef = trim($av->reference_no);
                        }
                        if (strtolower($rowRef) === 'null') {
                            $rowRef = '';
                        }
                        $rowInv = $av->avid;
                        $refLabel = '';
                        if ($rowRef !== '') {
                            $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        }

                        $descParts = [];
                        if ($narrText) $descParts[] = $narrText;
                        if (!empty($av->remarks)) $descParts[] = $av->remarks;

                        $sourceName = '';
                        $pType = $av->party_type;
                        $pId = $av->party_id;
                        if ($pType === 'vendor') {
                            $sourceName = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $pId)->value('name');
                        } elseif ($pType === 'customer' || $pType === 'walkin') {
                            $sourceName = \Illuminate\Support\Facades\DB::table('customers')->where('id', $pId)->value('customer_name');
                        } else {
                            $sourceName = \Illuminate\Support\Facades\DB::table('accounts')->where('id', $pId)->value('title');
                        }
                        if ($sourceName) $descParts[] = $sourceName;
                        if ($refLabel !== '') $descParts[] = '(' . $refLabel . ')';

                        $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Adjustment Voucher';

                        $rowAmt = (float)($amounts[$idx] ?? 0);
                        $rowQty = (float)($qtys[$idx] ?? 0);
                        $rowPrice = ($rowQty > 0 && $rowAmt > 0) ? round($rowAmt / $rowQty, 2) : 0;

                        if ($rowAmt > 0 || $rowQty > 0) {
                            $transactions[] = [
                                'created_at' => $av->created_at,
                                'id' => $av->id . '_' . $idx,
                                'date' => $av->entry_date ?: $av->created_at,
                                'ref' => 'AV',
                                'inv' => $rowInv,
                                'desc' => $desc,
                                'price' => $rowPrice, 'qty' => $rowQty, 
                                'debit' => 0, 
                                'credit' => $rowAmt,
                                'priority' => 61
                            ];
                        }
                    }
                }
            }

            // Customer Claims (CLM) - Claim Amount impact on Cash (Debit) and Claim Income (Credit)
            $targetAccount = $this->ledgerQuery(Account::class)->with('head')->find($id);
            if ($targetAccount) {
                $headName = strtoupper($targetAccount->head->name ?? '');
                $isCashHead = ($targetAccount->head_id == 50000 || $headName === 'CASH');
                $isIncomeHead = ($targetAccount->head_id == 70000 || $headName === 'INCOME');

                if ($isCashHead || $isIncomeHead) {
                    $claimDateCol = $this->getDateColumn('customer_claims');
                    $claimQuery = $this->ledgerQuery(\App\Models\CustomerClaim::class)
                        ->with(['product'])
                        ->whereIn('status', ['Posted', 'posted'])
                        ->where('claim_income', '>', 0)
                        ->whereBetween(DB::raw($claimDateCol), [$start, $end]);

                    if ($isCashHead) {
                        $claimQuery->where(function($q) use ($id, $targetAccount) {
                            $q->where('cash_account_id', $id);
                            // Also match legacy claims where cash_account_id is null
                            if (stripos($targetAccount->title, 'Counter Cash') !== false || stripos($targetAccount->title, 'CASH KHI') !== false) {
                                $accGroups = is_array($targetAccount->user_group_ids) 
                                    ? $targetAccount->user_group_ids 
                                    : (json_decode($targetAccount->user_group_ids, true) ?? []);
                                $q->orWhere(function($sub) use ($accGroups) {
                                    $sub->whereNull('cash_account_id');
                                    if (!empty($accGroups)) {
                                        $sub->where(function($gQ) use ($accGroups) {
                                            foreach ($accGroups as $g) {
                                                $gQ->orWhereJsonContains('user_group_ids', (string)$g)
                                                   ->orWhereJsonContains('user_group_ids', (int)$g);
                                            }
                                        });
                                    }
                                });
                            }
                        });
                        $claims = $claimQuery->get();
                        foreach ($claims as $claim) {
                            $productName = $claim->product->name ?? 'Battery';
                            $claimDate = $claim->entry_date ?: substr((string) $claim->created_at, 0, 10);
                            $claimInv = preg_replace('/[^0-9]/', '', $claim->claim_no ?? '0');
                            $desc = 'Claim Income: ' . $productName . ' : ' . ($claim->remarks ? $claim->remarks : '');

                            $transactions[] = [
                                'created_at' => $claim->created_at,
                                'id' => 'clm_cash_' . $claim->id,
                                'date' => $claimDate,
                                'ref' => 'CLM',
                                'inv' => $claimInv,
                                'desc' => $desc,
                                'price' => (float)$claim->sales_price,
                                'qty' => 1,
                                'debit' => (float)$claim->claim_income,
                                'credit' => 0,
                                'priority' => 32
                            ];
                        }
                    } elseif ($isIncomeHead) {
                        $claimQuery->where(function($q) use ($id, $targetAccount) {
                            $q->where('income_account_id', $id);
                            // Also match legacy claims where income_account_id is null
                            if (stripos($targetAccount->title, 'Claim Income') !== false) {
                                $accGroups = is_array($targetAccount->user_group_ids) 
                                    ? $targetAccount->user_group_ids 
                                    : (json_decode($targetAccount->user_group_ids, true) ?? []);
                                $q->orWhere(function($sub) use ($accGroups) {
                                    $sub->whereNull('income_account_id');
                                    if (!empty($accGroups)) {
                                        $sub->where(function($gQ) use ($accGroups) {
                                            foreach ($accGroups as $g) {
                                                $gQ->orWhereJsonContains('user_group_ids', (string)$g)
                                                   ->orWhereJsonContains('user_group_ids', (int)$g);
                                            }
                                        });
                                    }
                                });
                            }
                        });
                        $claims = $claimQuery->get();
                        foreach ($claims as $claim) {
                            $productName = $claim->product->name ?? 'Battery';
                            $claimDate = $claim->entry_date ?: substr((string) $claim->created_at, 0, 10);
                            $claimInv = preg_replace('/[^0-9]/', '', $claim->claim_no ?? '0');
                            $desc = 'Claim Income: ' . $productName . ' : ' . ($claim->remarks ? $claim->remarks : '');

                            $transactions[] = [
                                'created_at' => $claim->created_at,
                                'id' => 'clm_inc_' . $claim->id,
                                'date' => $claimDate,
                                'ref' => 'CLM',
                                'inv' => $claimInv,
                                'desc' => $desc,
                                'price' => 0,
                                'qty' => 1,
                                'debit' => 0,
                                'credit' => (float)$claim->claim_income,
                                'priority' => 32
                            ];
                        }
                    }
                }
            }

            // Claim Credit Notes (CIR) - WHT Impact on Account Ledger
            $crnDateCol = $this->getDateColumn('claim_credit_notes');
            $crNotes = $this->ledgerQuery(\App\Models\ClaimCreditNote::class)
                ->where('wht_account_id', $id)
                ->whereIn('status', ['Posted', 'posted'])
                ->where('wht_amount', '>', 0)
                ->whereBetween(DB::raw($crnDateCol), [$start, $end])
                ->get();

            foreach ($crNotes as $crn) {
                $crnDate = $crn->date ?? $crn->entry_date ?? substr((string)$crn->created_at, 0, 10);
                $crnInv = preg_replace('/^CIR-?/i', '', (string)$crn->voucher_no);
                $whtAmt = (float)($crn->wht_amount ?? 0);

                $partyName = '';
                $pType = strtolower((string)($crn->party_type ?? ''));
                if ($pType === 'vendor') {
                    $partyName = DB::table('vendors')->where('id', $crn->party_id)->value('name');
                } elseif (in_array($pType, ['customer', 'walkin', 'walking', 'subcustomer'])) {
                    $partyName = DB::table('customers')->where('id', $crn->party_id)->value('customer_name');
                }

                $descParts = [];
                if ($partyName) {
                    $descParts[] = $partyName;
                }
                $targetTitle = $targetAccount->title ?? 'WHT';
                if ($targetTitle) {
                    $descParts[] = $targetTitle;
                }
                if (!empty($crn->remarks)) {
                    $descParts[] = $crn->remarks;
                }

                $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Claim Credit Note (WHT)';

                $transactions[] = [
                    'created_at' => $crn->created_at,
                    'id' => 'crn_wht_acc_' . $crn->id,
                    'date' => $crnDate,
                    'ref' => 'CIR',
                    'inv' => $crnInv,
                    'desc' => $desc,
                    'price' => 0,
                    'qty' => 0,
                    'debit' => 0,
                    'credit' => $whtAmt,
                    'priority' => 33,
                    'sort_inv' => preg_replace('/[^0-9]/', '', (string)$crnInv)
                ];
            }

            $this->sortLedgerDetailsByCreatedAt($transactions);
            return $transactions;
        }

        $class = ($type == 'customer') ? 'App\Models\Customer' : 'App\Models\Vendor';

        // 1. Sales (SJ) - Debit
        $salesDateCol = $this->getDateColumn('sales');
        $sales = $this->ledgerQuery(Sale::class)->where('customer_id', $id)->whereIn('partyType', $typeArray)
            ->whereBetween(DB::raw($salesDateCol), [$start, $end])
            ->with('items.product.brandRelation')->get();
        foreach ($sales as $sale) {
            $itemSum = 0;
            foreach ($sale->items as $item) {
                $brand = $item->product->brandRelation->name ?? '';
                $qty = (float)$item->sales_qty;
                $price = (float)$item->sales_price;
                $disc = (float)$item->discount_amount;
                $rate = (float)$item->sales_rate;
                
                $finalPrice = $rate ?: (($qty > 0) ? ($price - ($disc / $qty)) : $price);

                $itemSum += (float)$item->amount;

                $transactions[] = [
                    'created_at' => $sale->created_at,
                    'id' => $item->id,
                    'date' => $sale->entry_date ?: $sale->created_at,
                    'ref' => 'SJ',
                    'inv' => $sale->invoice_no,
                    'desc' => ($brand ? $brand . ' - ' : '') . ($item->product->name ?? 'Product') . ' : ' . ($item->items ?? ''),
                    'price' => $finalPrice,
                    'qty' => $qty,
                    'debit' => (float)$item->amount,
                    'credit' => 0,
                    'priority' => 10, // SJ first
                    'sort_inv' => preg_replace('/[^0-9]/', '', $sale->invoice_no)
                ];
            }
            $this->appendSaleSubTotalReconciliation($sale, $transactions, $itemSum);
        }

        // 2. Purchase Returns (PRJ) - Debit
        $prDateCol = $this->getDateColumn('purchase_returns', 'current_date');
        $pReturns = $this->ledgerQuery(PurchaseReturn::class)->where(function($q) use ($id, $type, $class) {
                if ($type == 'vendor') {
                    $q->where(function($q3) use ($id) {
                        $q3->where('vendor_id', $id)->where(function($q4) {
                            $q4->whereNull('purchasable_type')->orWhere('purchasable_type', '');
                        });
                    })->orWhere(function($q2) use ($id, $class) {
                        $q2->where('purchasable_id', $id)->where('purchasable_type', $class);
                    });
                } else {
                    $q->where('purchasable_id', $id)->where('purchasable_type', $class);
                }
            })->where('status', 'Posted')
            ->whereBetween(DB::raw($prDateCol), [$start, $end])
            ->with('items.product.brandRelation')->get();
        foreach ($pReturns as $pr) {
            foreach ($pr->items as $item) {
                $brand = $item->product->brandRelation->name ?? '';
                $qty = (float)$item->qty;
                $price = (float)($item->purchase_rate ?: $item->price);
                $totalDisc = (float)$item->item_discount;
                $netPrice = ($qty > 0) ? ($price - ($totalDisc / $qty)) : $price;

                $transactions[] = [
                    'created_at' => $pr->created_at,
                    'id' => $item->id,
                    'date' => $pr->entry_date ?: $pr->created_at,
                    'ref' => 'PRJ',
                    'inv' => $pr->invoice_no,
                    'desc' => ($brand ? $brand . ' - ' : '') . ($item->product->name ?? 'Product'),
                    'price' => $netPrice,
                    'qty' => $qty,
                    'debit' => (float)$item->line_total,
                    'credit' => 0,
                    'priority' => 40 // PRJ after PJ
                ];
            }

            if ($pr->wht > 0) {
                $whtHeadName = 'WHT Deduction (Tax)';
                if ($pr->wht_account_id) {
                    $whtAcc = $this->ledgerQuery(\App\Models\Account::class)->find($pr->wht_account_id);
                    if ($whtAcc) $whtHeadName = $whtAcc->title;
                } elseif ($pr->purchase_id) {
                    $purchase = $this->ledgerQuery(\App\Models\Purchase::class)->find($pr->purchase_id);
                    if ($purchase && $purchase->wht_account_id) {
                        $whtAcc = $this->ledgerQuery(\App\Models\Account::class)->find($purchase->wht_account_id);
                        if ($whtAcc) $whtHeadName = $whtAcc->title;
                    }
                }
                $transactions[] = [
                    'created_at' => $pr->created_at,
                    'id' => $pr->id . '_wht',
                    'date' => $pr->entry_date ?: $pr->created_at,
                    'ref' => 'PRJ',
                    'inv' => $pr->invoice_no,
                    'desc' => $whtHeadName,
                    'price' => 0,
                    'qty' => 0,
                    'debit' => (float)$pr->wht,
                    'credit' => 0,
                    'priority' => 41
                ];
            }

            if ($pr->discount > 0) {
                $transactions[] = [
                    'created_at' => $pr->created_at,
                    'id' => $pr->id . '_disc',
                    'date' => $pr->entry_date ?: $pr->created_at,
                    'ref' => 'PRJ',
                    'inv' => $pr->invoice_no,
                    'desc' => 'Purchase Return Discount',
                    'price' => 0,
                    'qty' => 0,
                    'debit' => 0,
                    'credit' => (float)$pr->discount,
                    'priority' => 42
                ];
            }
        }

        // 3. Payments (PV) - Debit
        $pvDateCol = $this->getDateColumn('payment_vouchers', 'receipt_date');
        $payments = $this->ledgerQuery(PaymentVoucher::class)->where('party_id', $id)->whereIn('type', $typeArray)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($pvDateCol), [$start, $end])->get();
        foreach ($payments as $pv) {
            $accIds = json_decode($pv->row_account_id, true) ?? [];
            $amounts = json_decode($pv->amount, true) ?? [];
            $narrIds = json_decode($pv->narration_id, true) ?? [];
            $discounts = json_decode($pv->discount_value, true) ?? [];
            $discAccIds = json_decode($pv->discount_account_id, true) ?? [];
            $kgs = json_decode($pv->kg, true) ?? [];
            $pvRates = is_array($pv->rate) ? $pv->rate : (json_decode($pv->rate ?? '', true) ?? []);
            $refNos = json_decode($pv->reference_no, true) ?? [];

            foreach ($accIds as $idx => $aid) {
                $rowAmount = (float)($amounts[$idx] ?? 0);
                $rowDiscount = (float)($discounts[$idx] ?? 0);
                $rowKg = (float)($kgs[$idx] ?? 0);
                $rowRate = (float)($pvRates[$idx] ?? 0);
                if ($rowRate <= 0 && $rowKg > 0 && $rowAmount > 0) {
                    $rowRate = round($rowAmount / $rowKg, 2);
                }
                if ($rowAmount <= 0 && $rowDiscount <= 0) continue;

                $rowRef = '';
                if (is_array($refNos)) {
                    $rowRef = trim((string)($refNos[$idx] ?? ''));
                } elseif (is_string($pv->reference_no)) {
                    $rowRef = trim($pv->reference_no);
                }
                if (strtolower($rowRef) === 'null') {
                    $rowRef = '';
                }

                $rowInv = $pv->pvid;
                $refLabel = '';
                if ($rowRef !== '') {
                    $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                }

                $accName = DB::table('accounts')->where('id', $aid)->value('title');
                $narrText = '';
                if (isset($narrIds[$idx])) {
                    $narrText = is_numeric($narrIds[$idx]) ? DB::table('narrations')->where('id', $narrIds[$idx])->value('narration') : $narrIds[$idx];
                }
                
                $descParts = [];
                if ($accName) $descParts[] = $accName;
                if ($narrText && $narrText !== $accName) $descParts[] = $narrText;
                if (!empty($pv->remarks)) $descParts[] = $pv->remarks;
                if ($refLabel !== '') $descParts[] = '(' . $refLabel . ')';
                $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Payment Voucher';

                $pvDate = $pv->entry_date ?: ($pv->receipt_date ?: $pv->created_at);
                if ($rowAmount > 0) {
                    $transactions[] = [
                        'created_at' => $pv->created_at,
                        'id' => $pv->id . '_' . $idx,
                        'date' => $pvDate,
                        'ref' => 'PV',
                        'inv' => $rowInv,
                        'desc' => $desc,
                        'price' => $rowRate, 'qty' => $rowKg, 'debit' => $rowAmount, 'credit' => 0,
                        'priority' => 50
                    ];
                }

                if ($rowDiscount > 0) {
                    $discDesc = $this->voucherDiscountDescription($discAccIds[$idx] ?? null);
                    if ($refLabel !== '') {
                        $discDesc .= ' (' . $refLabel . ')';
                    }
                    $transactions[] = [
                        'created_at' => $pv->created_at,
                        'id' => $pv->id . '_disc_' . $idx,
                        'date' => $pvDate,
                        'ref' => 'PV',
                        'inv' => $rowInv,
                        'desc' => $discDesc,
                        'price' => 0, 'qty' => 0, 'debit' => $rowDiscount, 'credit' => 0,
                        'priority' => 51
                    ];
                }
            }
        }

        // 3.1 Expenses (EV) - Credit
        $evDateCol = $this->getDateColumn('expense_vouchers');
        $expenses = $this->ledgerQuery(\App\Models\ExpenseVoucher::class)->where('party_id', $id)->whereIn('type', $typeArray)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($evDateCol), [$start, $end])->get();
        foreach ($expenses as $ev) {
            $accIds = json_decode($ev->row_account_id, true) ?? [];
            $amounts = json_decode($ev->amount, true) ?? [];
            $narrIds = json_decode($ev->narration_id, true) ?? [];

            foreach ($accIds as $idx => $aid) {
                $rowAmount = (float)($amounts[$idx] ?? 0);
                if ($rowAmount <= 0) continue;

                $accName = DB::table('accounts')->where('id', $aid)->value('title');
                
                $narrText = '';
                if (isset($narrIds[$idx])) {
                    if (is_numeric($narrIds[$idx])) {
                        $narrText = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                    } else {
                        $narrText = $narrIds[$idx];
                    }
                }
                
                $descParts = [];
                if ($narrText) $descParts[] = $narrText;
                if (!empty($ev->remarks)) $descParts[] = $ev->remarks;
                
                $baseDesc = !empty($descParts) ? implode(' ; ', $descParts) : 'Expense Voucher';
                $desc = $accName ? $baseDesc . ' ; ' . $accName : $baseDesc;

                $transactions[] = [
                    'created_at' => $ev->created_at,
                    'id' => $ev->id . '_' . $idx,
                    'date' => $ev->entry_date ?: $ev->created_at,
                    'ref' => 'EV',
                    'inv' => $ev->evid,
                    'desc' => $desc,
                    'price' => 0, 'qty' => 0, 'debit' => 0, 'credit' => $rowAmount,
                    'priority' => 51
                ];
            }
        }

        // 3.2 Generic Vouchers (Debit/Credit)
        $vouchers = DB::table('vouchers')->where('person', $id)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw("COALESCE(NULLIF(date, ''), DATE(created_at))"), [$start, $end])->get();
        foreach ($vouchers as $v) {
            if (str_contains($v->narration ?? '', 'Discount on Sale Return Posted:')) {
                continue;
            }

            $ref = 'VO';
            $inv = $v->voucher_type;
            $desc = $v->narration ?? $v->voucher_type;
            if (str_contains($v->narration ?? '', 'Discount on Sale:')) {
                $inv = trim(str_replace('Discount on Sale:', '', $v->narration));
                if ($this->saleDiscountJvExists($inv)) {
                    continue;
                }
                $sale = $this->ledgerQuery(\App\Models\Sale::class)->where('invoice_no', $inv)->first();
                if (!$sale) {
                    continue;
                }

                // If sale exists, verify that the voucher amount matches current sale discount
                $vAmt = round((float)$v->amount, 2);
                $saleDisc = round((float)($sale->discount_amount ?? 0), 2);
                if (abs($vAmt - $saleDisc) > 0.01) {
                    continue; // Skip orphan / legacy voucher with old discount amount
                }

                $ref = 'SJ';
                if ($sale->discount_account_id) {
                    $acc = $this->ledgerQuery(\App\Models\Account::class)->with('head')->find($sale->discount_account_id);
                    if ($acc) {
                        $desc = 'Discount ; ' . $acc->title;
                    }
                } else {
                    $desc = 'Discount ; Sale';
                }
            }

                $transactions[] = [
                    'created_at' => $v->created_at,
                    'id' => $v->id,
                    'date' => $v->date ?: $v->created_at,
                    'ref' => $ref,
                    'inv' => $inv,
                    'desc' => $desc,
                    'price' => 0, 'qty' => 0,
                    'debit' => ($v->type == 'Debit') ? (float)$v->amount : 0,
                    'credit' => ($v->type == 'Credit') ? (float)$v->amount : 0,
                    'priority' => str_contains($v->narration ?? '', 'Discount on Sale:') ? 12 : 52,
                    'sort_inv' => str_contains($v->narration ?? '', 'Discount on Sale:') ? preg_replace('/[^0-9]/', '', $v->narration) : preg_replace('/[^0-9]/', '', $v->voucher_type ?? '')
                ];
        }

        // 4. JV (JV) - Debit/Credit
        $jvDateCol = $this->getDateColumn('journal_vouchers');
        $jvs = $this->ledgerQuery(JournalVoucher::class)->where(function($q) use ($id) {
                $q->whereJsonContains('party_id', (string)$id)
                  ->orWhereJsonContains('party_id', (int)$id);
            })
            ->where(function($q) use ($typeArray) {
                foreach($typeArray as $t) { $q->orWhereJsonContains('party_type', $t); }
            })
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($jvDateCol), [$start, $end])->get();
        foreach ($jvs as $jv) {
            $pIds = json_decode($jv->party_id ?? '', true) ?? [];
            $types = json_decode($jv->party_type ?? '', true) ?? [];
            $debits = json_decode($jv->debit ?? '', true) ?? [];
            $credits = json_decode($jv->credit ?? '', true) ?? [];
            $narrIds = json_decode($jv->narration_id ?? '', true) ?? [];
            foreach($pIds as $idx => $pid) {
                if ($pid == $id && in_array($types[$idx] ?? '', $typeArray)) {
                    $ref = 'JV';
                    $inv = $jv->jvid;
                    // Skip purchase/sale-return JVs in detailed mode — native PJ/SRJ blocks show them
                    if (str_starts_with($inv, 'PRJ-WHT') || str_starts_with($inv, 'PJ-WHT') || str_starts_with($inv, 'PJ-ALLOC') || str_starts_with($inv, 'SR-DISC-')) {
                        continue;
                    }

                    // Cleanup for Purchase-related JVs (e.g. PJ-ALLOC-50 -> PJ 50)
                    if (str_starts_with($inv, 'PJ-')) {
                        $ref = 'PJ';
                        $inv = preg_replace('/^PJ-[A-Z]+-/', '', $inv);
                    }

                    // Sale discount JV (e.g. SJ-DISC-101 -> SJ 101), same as allocation display
                    if (str_starts_with($jv->jvid, 'SJ-DISC-')) {
                        $ref = 'SJ';
                        $inv = preg_replace('/^SJ-DISC-/', '', $jv->jvid);
                        $priority = 12;
                    }
                    if (str_starts_with($jv->jvid, 'SR-DISC-')) {
                        $ref = 'SRJ';
                        $invRaw = preg_replace('/^SR-DISC-/', '', $jv->jvid);
                        $inv = preg_replace('/[^0-9]/', '', substr($invRaw, strlen('SR-'))) ?: $invRaw;
                        $priority = 21;
                    }

                    $priority = $priority ?? 60; // General JV
                    if (str_contains($jv->jvid, 'WHT')) $priority = 31;
                    if (str_contains($jv->jvid, 'ALLOC')) $priority = 32;

                    $narrText = '';
                    if (isset($narrIds[$idx])) {
                        if (is_numeric($narrIds[$idx])) {
                            $narrText = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                        } else {
                            $narrText = $narrIds[$idx];
                        }
                    }

                    $descParts = [];
                    if ($narrText) $descParts[] = $narrText;
                    if (!empty($jv->remarks)) $descParts[] = $jv->remarks;

                    $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Journal Voucher';

                    if (str_starts_with($jv->jvid, 'SJ-DISC-')) {
                        $otherIdx = $idx == 0 ? 1 : 0;
                        $accId = $pIds[$otherIdx] ?? null;
                        if ($accId) {
                            $acc = $this->ledgerQuery(\App\Models\Account::class)->with('head')->find($accId);
                            if ($acc) {
                                $desc = 'Discount ; ' . $acc->title;
                            }
                        } else {
                            $desc = 'Discount ; Sale';
                        }
                    }
                    if (str_starts_with($jv->jvid, 'SR-DISC-')) {
                        $otherIdx = $idx == 0 ? 1 : 0;
                        $accId = $pIds[$otherIdx] ?? null;
                        if ($accId) {
                            $acc = $this->ledgerQuery(\App\Models\Account::class)->with('head')->find($accId);
                            if ($acc) {
                                $desc = 'Discount ; ' . $acc->title;
                            }
                        } else {
                            $desc = 'Discount ; Sale Return';
                        }
                    }

                    $transactions[] = [
                        'created_at' => $jv->created_at,
                        'id' => $jv->id,
                        'date' => $jv->entry_date ?: $jv->created_at,
                        'ref' => $ref,
                        'inv' => $inv,
                        'desc' => $desc,
                        'price' => 0, 'qty' => 0, 
                        'debit' => (float)($debits[$idx] ?? 0), 
                        'credit' => (float)($credits[$idx] ?? 0),
                        'priority' => $priority,
                        'sort_inv' => ($ref === 'SJ' || $ref === 'SRJ' || $ref === 'PJ') ? preg_replace('/[^0-9]/', '', (string) $inv) : null,
                    ];
                }
            }
        }

        // 4.5 AV (Adjustment Voucher)
        $avDateCol = $this->getDateColumn('adjustment_vouchers');
        $avs = $this->ledgerQuery(\App\Models\AdjustmentVoucher::class)->whereIn('status', ['posted', 'Posted'])
            ->whereBetween(DB::raw($avDateCol), [$start, $end])
            ->where(function($q) use ($id, $typeArray) {
                $q->where(function($q1) use ($id, $typeArray) {
                    $q1->where('party_id', $id)->whereIn('party_type', $typeArray);
                });
                $q->orWhere(function($q2) use ($id) {
                    $q2->whereJsonContains('account_id', (string)$id)
                       ->orWhereJsonContains('account_id', (int)$id);
                });
            })->get();

        foreach ($avs as $av) {
            $narrIds = json_decode($av->narration_id, true) ?? [];
            $refNos = json_decode($av->reference_no, true) ?? [];
            $qtys = json_decode($av->qty, true) ?? [];
            
            // Header match check
            if ($av->party_id == $id && in_array($av->party_type, $typeArray)) {
                $accIds = json_decode($av->account_id, true) ?? [];
                $accHeads = json_decode($av->account_head, true) ?? [];
                $amounts = json_decode($av->amount, true) ?? [];
                
                foreach ($accIds as $i => $a_id) {
                    $rType = $accHeads[$i] ?? '';
                    $destName = '';
                    if ($rType === 'vendor') {
                        $destName = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $a_id)->value('name');
                    } elseif ($rType === 'customer' || $rType === 'walkin') {
                        $destName = \Illuminate\Support\Facades\DB::table('customers')->where('id', $a_id)->value('customer_name');
                    } else {
                        $destName = \Illuminate\Support\Facades\DB::table('accounts')->where('id', $a_id)->value('title');
                    }
                    
                    $headerNarr = '';
                    if (isset($narrIds[$i])) {
                        if (is_numeric($narrIds[$i])) {
                            $headerNarr = \Illuminate\Support\Facades\DB::table('narrations')->where('id', $narrIds[$i])->value('narration');
                        } else {
                            $headerNarr = $narrIds[$i];
                        }
                    }

                    $rowRef = '';
                    if (is_array($refNos)) {
                        $rowRef = trim((string)($refNos[$i] ?? ''));
                    } elseif (is_string($av->reference_no)) {
                        $rowRef = trim($av->reference_no);
                    }
                    if (strtolower($rowRef) === 'null') {
                        $rowRef = '';
                    }
                    $rowInv = $av->avid;
                    $refLabel = '';
                    if ($rowRef !== '') {
                        $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                    }
                    
                    $headerDescParts = [];
                    if ($headerNarr) $headerDescParts[] = $headerNarr;
                    if (!empty($av->remarks)) $headerDescParts[] = $av->remarks;
                    if ($destName) $headerDescParts[] = $destName;
                    if ($refLabel !== '') $headerDescParts[] = '(' . $refLabel . ')';
                    $headerDesc = !empty($headerDescParts) ? implode(' ; ', $headerDescParts) : 'Adjustment Voucher';

                    $rowAmt = (float)($amounts[$i] ?? 0);
                    $rowQty = (float)($qtys[$i] ?? 0);
                    $rowPrice = ($rowQty > 0 && $rowAmt > 0) ? round($rowAmt / $rowQty, 2) : 0;
                    if ($rowAmt > 0 || $rowQty > 0) {
                        $transactions[] = [
                            'created_at' => $av->created_at,
                            'id' => $av->id . '_h_' . $i,
                            'date' => $av->entry_date ?: $av->created_at,
                            'ref' => 'AV',
                            'inv' => $rowInv,
                            'desc' => $headerDesc,
                            'price' => $rowPrice, 'qty' => $rowQty,
                            'debit' => $rowAmt,
                            'credit' => 0,
                            'priority' => 61
                        ];
                    }
                }
            }

            // Row match check
            $accIds = json_decode($av->account_id, true) ?? [];
            $accHeads = json_decode($av->account_head, true) ?? [];
            $amounts = json_decode($av->amount, true) ?? [];

            foreach ($accIds as $idx => $aid) {
                $rowType = $accHeads[$idx] ?? '';
                if ($aid == $id && in_array($rowType, $typeArray)) {
                    $narrText = '';
                    if (isset($narrIds[$idx])) {
                        if (is_numeric($narrIds[$idx])) {
                            $narrText = \Illuminate\Support\Facades\DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                        } else {
                            $narrText = $narrIds[$idx];
                        }
                    }

                    $rowRef = '';
                    if (is_array($refNos)) {
                        $rowRef = trim((string)($refNos[$idx] ?? ''));
                    } elseif (is_string($av->reference_no)) {
                        $rowRef = trim($av->reference_no);
                    }
                    if (strtolower($rowRef) === 'null') {
                        $rowRef = '';
                    }
                    $rowInv = $av->avid;
                    $refLabel = '';
                    if ($rowRef !== '') {
                        $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                    }

                    $descParts = [];
                    if ($narrText) $descParts[] = $narrText;
                    if (!empty($av->remarks)) $descParts[] = $av->remarks;

                    $sourceName = '';
                    $pType = $av->party_type;
                    $pId = $av->party_id;
                    if ($pType === 'vendor') {
                        $sourceName = \Illuminate\Support\Facades\DB::table('vendors')->where('id', $pId)->value('name');
                    } elseif ($pType === 'customer' || $pType === 'walkin') {
                        $sourceName = \Illuminate\Support\Facades\DB::table('customers')->where('id', $pId)->value('customer_name');
                    } else {
                        $sourceName = \Illuminate\Support\Facades\DB::table('accounts')->where('id', $pId)->value('title');
                    }
                    if ($sourceName) $descParts[] = $sourceName;
                    if ($refLabel !== '') $descParts[] = '(' . $refLabel . ')';

                    $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Adjustment Voucher';

                    $rowAmt = (float)($amounts[$idx] ?? 0);
                    $rowQty = (float)($qtys[$idx] ?? 0);
                    $rowPrice = ($rowQty > 0 && $rowAmt > 0) ? round($rowAmt / $rowQty, 2) : 0;

                    if ($rowAmt > 0 || $rowQty > 0) {
                        $transactions[] = [
                            'created_at' => $av->created_at,
                            'id' => $av->id . '_' . $idx,
                            'date' => $av->entry_date ?: $av->created_at,
                            'ref' => 'AV',
                            'inv' => $rowInv,
                            'desc' => $desc,
                            'price' => $rowPrice, 'qty' => $rowQty,
                            'debit' => 0,
                            'credit' => $rowAmt,
                            'priority' => 61
                        ];
                    }
                }
            }
        }

        // 5. Purchases (PJ) - Credit
        $pjDateCol = $this->getDateColumn('purchases', 'current_date');
        $purchases = $this->ledgerQuery(Purchase::class)->where(function($q) use ($id, $type, $class) {
                if ($type == 'vendor') {
                    $q->where(function($q3) use ($id) {
                        $q3->where('vendor_id', $id)->where(function($q4) {
                            $q4->whereNull('purchasable_type')->orWhere('purchasable_type', '');
                        });
                    })->orWhere(function($q2) use ($id, $class) {
                        $q2->where('purchasable_id', $id)->where('purchasable_type', $class);
                    });
                } else {
                    $q->where('purchasable_id', $id)->where('purchasable_type', $class);
                }
            })->whereIn('status', ['posted', 'Posted'])
            ->whereBetween(DB::raw($pjDateCol), [$start, $end])
            ->with(['items.product.brandRelation', 'accountAllocations.account'])->get();
            
        foreach ($purchases as $p) {
            $pjInv = preg_replace('/[^0-9]/', '', substr($p->invoice_no, strlen('PUR-'))) ?: $p->invoice_no;
            $pjDate = $p->entry_date ?: $p->current_date ?: $p->created_at;
            $lineCredit = 0;
            $allocDebit = 0;
            foreach ($p->items as $item) {
                $brand = $item->product->brandRelation->name ?? '';
                $qty = (float)$item->qty;
                $price = (float)$item->price;
                $disc = (float)$item->item_discount;
                $rate = (float)$item->purchase_rate;
                
                $finalPrice = $rate ?: (($qty > 0) ? ($price - (($disc > 100) ? ($disc / $qty) : ($price * $disc / 100))) : $price);

                $lineCredit += (float)$item->line_total;

                $transactions[] = [
                    'created_at' => $p->created_at,
                    'id' => $item->id,
                    'date' => $p->entry_date ?: $p->current_date ?: $p->created_at,
                    'ref' => 'PJ',
                    'inv' => $pjInv,
                    'desc' => ($brand ? $brand . ' - ' : '') . ($item->product->name ?? 'Product'),
                    'price' => $finalPrice,
                    'qty' => $qty,
                    'debit' => 0,
                    'credit' => (float)$item->line_total,
                    'priority' => 30, // PJ after SJ/SRJ
                    'sort_inv' => $pjInv,
                ];
            }

            $whtCredit = 0;
            if ((float)$p->wht > 0) {
                $whtCredit = (float)$p->wht;
                $whtHeadName = 'WHT Deduction (Tax)';
                if ($p->wht_account_id) {
                    $whtAcc = $this->ledgerQuery(Account::class)->find($p->wht_account_id);
                    if ($whtAcc) {
                        $whtHeadName = $whtAcc->title;
                    }
                }
                $transactions[] = [
                    'created_at' => $p->created_at,
                    'id' => $p->id . '_wht',
                    'date' => $pjDate,
                    'ref' => 'PJ',
                    'inv' => $pjInv,
                    'desc' => $whtHeadName,
                    'price' => 0,
                    'qty' => 0,
                    'debit' => 0,
                    'credit' => (float)$p->wht,
                    'priority' => 31,
                    'sort_inv' => $pjInv,
                ];
            }

            foreach ($p->accountAllocations as $allocation) {
                $allocAmt = (float)($allocation->amount ?? 0);
                if ($allocAmt <= 0) {
                    continue;
                }
                $allocDebit += $allocAmt;
                $accTitle = $allocation->account->title ?? 'Account Allocation';
                $transactions[] = [
                    'created_at' => $p->created_at,
                    'id' => 'pjalloc_' . $allocation->id,
                    'date' => $pjDate,
                    'ref' => 'PJ',
                    'inv' => $pjInv,
                    'desc' => $accTitle,
                    'price' => 0,
                    'qty' => 0,
                    'debit' => $allocAmt,
                    'credit' => 0,
                    'priority' => 32,
                    'sort_inv' => $pjInv,
                ];
            }

            if ((float)($p->discount ?? 0) > 0 && $p->accountAllocations->isEmpty()) {
                $transactions[] = [
                    'created_at' => $p->created_at,
                    'id' => $p->id . '_disc',
                    'date' => $pjDate,
                    'ref' => 'PJ',
                    'inv' => $pjInv,
                    'desc' => 'Purchase Discount',
                    'price' => 0,
                    'qty' => 0,
                    'debit' => (float)$p->discount,
                    'credit' => 0,
                    'priority' => 32,
                    'sort_inv' => $pjInv,
                ];
                $allocDebit += (float)$p->discount;
            }

            $this->appendPurchaseNetReconciliation($p, $transactions, $lineCredit, $allocDebit, $whtCredit);
        }

        // 6. Sale Returns (SRJ) - Details
        $srDateCol = $this->getDateColumn('sale_returns', 'current_date');
        $sReturns = $this->ledgerQuery(SaleReturn::class)->with(['items.product.brandRelation', 'sale'])->where('customer_id', $id)->whereIn('party_type', $typeArray)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($srDateCol), [$start, $end])
            ->get();
        foreach ($sReturns as $sr) {
            $originalInv = $sr->sale ? $sr->sale->invoice_no : '';
            $srInv = preg_replace('/[^0-9]/', '', substr($sr->invoice_no, strlen('SR-'))) ?: $sr->invoice_no;
            $srSortAt = $this->saleReturnSortTimestamp($sr);
            $itemMetrics = $this->allocateSaleReturnItemCredits($sr);
            $itemSum = 0;
            foreach ($sr->items as $index => $item) {
                $brand = $item->product->brandRelation->name ?? '';
                $desc = ($brand ? $brand . ' - ' : '') . ($item->product->name ?? 'Product');
                if ($originalInv) {
                    $desc .= ' (SJ ' . $originalInv . ')';
                }
                $metrics = $itemMetrics[$index] ?? $this->resolveSaleReturnItemMetrics($item);
                $qty = $metrics['qty'];
                $finalPrice = $metrics['price'];
                $lineCredit = $metrics['credit'];

                $itemSum += $lineCredit;

                $transactions[] = [
                    'created_at' => $item->created_at ?? $srSortAt,
                    'id' => $item->id,
                    'date' => $sr->entry_date ?: $sr->current_date,
                    'ref' => 'SRJ',
                    'inv' => $srInv,
                    'desc' => $desc,
                    'price' => $finalPrice,
                    'qty' => $qty,
                    'debit' => 0,
                    'credit' => $lineCredit,
                    'priority' => 20,
                    'sort_inv' => $srInv,
                ];
            }
            $this->appendSaleReturnSubTotalReconciliation($sr, $transactions, $itemSum);
            if ((float)$sr->discount_amount > 0) {
                $descDisc = $this->voucherDiscountDescription($sr->discount_account_id, 'Discount');
                if ($originalInv) {
                    $descDisc .= ' (SJ ' . $originalInv . ')';
                }
                $transactions[] = [
                    'created_at' => $srSortAt,
                    'id' => $sr->id . '_disc',
                    'date' => $sr->entry_date ?: $sr->current_date,
                    'ref' => 'SRJ',
                    'inv' => $srInv,
                    'desc' => $descDisc,
                    'price' => 0,
                    'qty' => 0,
                    'debit' => (float)$sr->discount_amount,
                    'credit' => 0,
                    'priority' => 21,
                    'sort_inv' => $srInv,
                ];
            }
        }

        // 7. Receipts (RV) - Credit
        $rvDateCol = $this->getDateColumn('receipts_vouchers', 'receipt_date');
        $receipts = $this->ledgerQuery(ReceiptsVoucher::class)->where('party_id', $id)->whereIn('type', $typeArray)
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($rvDateCol), [$start, $end])->get();
        foreach ($receipts as $rv) {
            $accIds = json_decode($rv->row_account_id ?? '', true) ?? [];
            $amounts = json_decode($rv->amount ?? '', true) ?? [];
            $narrIds = json_decode($rv->narration_id ?? '', true) ?? [];
            $discounts = json_decode($rv->discount_value ?? '', true) ?? [];
            $discAccIds = json_decode($rv->discount_account_id ?? '', true) ?? [];
            $kgs = json_decode($rv->kg ?? '', true) ?? [];
            $rvRates = is_array($rv->rate) ? $rv->rate : (json_decode($rv->rate ?? '', true) ?? []);
            $refNos = json_decode($rv->reference_no ?? '', true) ?? [];

            foreach ($accIds as $idx => $aid) {
                $rowAmount = (float)($amounts[$idx] ?? 0);
                $rowDiscount = (float)($discounts[$idx] ?? 0);
                $rowKg = (float)($kgs[$idx] ?? 0);
                $rowRate = (float)($rvRates[$idx] ?? 0);
                if ($rowRate <= 0 && $rowKg > 0 && $rowAmount > 0) {
                    $rowRate = round($rowAmount / $rowKg, 2);
                }
                if ($rowAmount <= 0 && $rowDiscount <= 0) continue;

                $rowRef = '';
                if (is_array($refNos)) {
                    $rowRef = trim((string)($refNos[$idx] ?? ''));
                } elseif (is_string($rv->reference_no)) {
                    $rowRef = trim($rv->reference_no);
                }
                if (strtolower($rowRef) === 'null') {
                    $rowRef = '';
                }

                $accName = DB::table('accounts')->where('id', $aid)->value('title');
                $narrText = '';
                if (isset($narrIds[$idx])) {
                    if (is_numeric($narrIds[$idx])) {
                        $narrText = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                    } else {
                        $narrText = $narrIds[$idx];
                    }
                }
                
                $refLabel = '';
                if ($rowRef !== '') {
                    $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                }

                $descParts = [];
                if ($accName) $descParts[] = $accName;
                if ($narrText) $descParts[] = $narrText;
                if (!empty($rv->remarks) && !str_starts_with($rv->remarks, 'Auto-generated from Sale:')) {
                    $descParts[] = $rv->remarks;
                }
                if ($refLabel !== '' && !str_contains($rv->remarks ?? '', 'Auto-generated from Sale:')) {
                    $descParts[] = '(' . $refLabel . ')';
                }
                $desc = !empty($descParts) ? implode(' ; ', $descParts) : 'Receipt Voucher';
                if (!empty($rv->receipt_date)) {
                    $desc .= ', ' . \Carbon\Carbon::parse($rv->receipt_date)->format('d-M-y');
                }

                $ref = 'RV';
                $inv = $rv->rvid;
                if (str_contains($rv->remarks ?? '', 'Auto-generated from Sale:')) {
                    $ref = 'SJ';
                    $inv = trim(str_replace('Auto-generated from Sale:', '', $rv->remarks));
                }

                $rvDate = $rv->entry_date ?: ($rv->receipt_date ?: $rv->created_at);
                if ($rowAmount > 0) {
                    $transactions[] = [
                        'created_at' => $rv->created_at,
                        'id' => $rv->id . '_' . $idx, // Unique ID for items
                        'date' => $rvDate,
                        'ref' => $ref,
                        'inv' => $inv,
                        'desc' => $desc,
                        'price' => $rowRate, 'qty' => $rowKg, 'debit' => 0, 'credit' => $rowAmount,
                        'priority' => str_contains($rv->remarks ?? '', 'Auto-generated from Sale:') ? 11 : 60,
                        'sort_inv' => str_contains($rv->remarks ?? '', 'Auto-generated from Sale:') ? preg_replace('/[^0-9]/', '', $rv->remarks) : preg_replace('/[^0-9]/', '', $rv->rvid ?? '')
                    ];
                }

                if ($rowDiscount > 0) {
                    $discDesc = $this->voucherDiscountDescription($discAccIds[$idx] ?? null);
                    if ($refLabel !== '') {
                        $discDesc .= ' (' . $refLabel . ')';
                    }
                    $transactions[] = [
                        'created_at' => $rv->created_at,
                        'id' => $rv->id . '_disc_' . $idx,
                        'date' => $rvDate,
                        'ref' => $ref,
                        'inv' => $inv,
                        'desc' => $discDesc,
                        'price' => 0, 'qty' => 0, 'debit' => 0, 'credit' => $rowDiscount,
                        'priority' => str_contains($rv->remarks ?? '', 'Auto-generated from Sale:') ? 12 : 61,
                        'sort_inv' => str_contains($rv->remarks ?? '', 'Auto-generated from Sale:') ? preg_replace('/[^0-9]/', '', $rv->remarks) : preg_replace('/[^0-9]/', '', $rv->rvid ?? '')
                    ];
                }
            }
        }

        // 7.1 Incomes (IV) - Debit
        $ivDateCol = $this->getDateColumn('income_vouchers');
        $incomes = $this->ledgerQuery(\App\Models\IncomeVoucher::class)->where(function($q) use ($id, $typeArray) {
                $q->where(function($q2) use ($id, $typeArray) {
                    $q2->where('account_id', $id)
                       ->whereIn('account_head', $typeArray);
                })
                ->orWhereJsonContains('party_id', (string)$id)
                ->orWhereJsonContains('party_id', (int)$id);
            })
            ->whereIn('status', ['posted', 'Posted'])->whereBetween(DB::raw($ivDateCol), [$start, $end])->get();
            
        foreach ($incomes as $iv) {
            $types = json_decode($iv->party_type, true) ?? [];
            $pIds = json_decode($iv->party_id, true) ?? [];
            $amounts = json_decode($iv->amount, true) ?? [];
            $narrIds = json_decode($iv->narration_id, true) ?? [];
            $refNos = json_decode($iv->reference_no, true) ?? [];

            $hType = strtolower($iv->account_head ?? '');
            if ($iv->account_id == $id && in_array($hType, $typeArray)) {
                foreach($pIds as $idx => $pid) {
                    $rowAmount = (float)($amounts[$idx] ?? 0);
                    if ($rowAmount <= 0) continue;

                    $rowNarr = '';
                    if (isset($narrIds[$idx])) {
                        if (is_numeric($narrIds[$idx])) {
                            $rowNarr = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                        } else {
                            $rowNarr = $narrIds[$idx];
                        }
                    }

                    $partyName = '';
                    $pType = strtolower($types[$idx] ?? '');
                    if (is_numeric($pType) || $pType === 'expense') {
                        $partyName = DB::table('accounts')->where('id', $pid)->value('title');
                    } elseif ($pType === 'vendor') {
                        $partyName = DB::table('vendors')->where('id', $pid)->value('name');
                    } elseif (in_array($pType, ['customer', 'walkin', 'subcustomer'])) {
                        $partyName = DB::table('customers')->where('id', $pid)->value('customer_name');
                    }

                    $baseDesc = $rowNarr ?: ($iv->remarks ?? 'Income Voucher (Deposit)');
                    $desc = $partyName ? $baseDesc . ' ; ' . $partyName : $baseDesc;
                    $rowRef = is_array($refNos) ? trim((string)($refNos[$idx] ?? '')) : trim((string)$iv->reference_no);
                    if (strtolower($rowRef) === 'null') $rowRef = '';
                    if ($rowRef !== '') {
                        $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        $desc .= ' (' . $refLabel . ')';
                    }

                    $transactions[] = [
                        'created_at' => $iv->created_at,
                        'id' => $iv->id . '_h_' . $idx,
                        'date' => $iv->entry_date ?: $iv->created_at,
                        'ref' => 'IV',
                        'inv' => $iv->ivid,
                        'desc' => $desc,
                        'price' => 0, 'qty' => 0, 'debit' => $rowAmount, 'credit' => 0,
                        'priority' => 60
                    ];
                }
            }

            foreach ($pIds as $idx => $pid) {
                if ($pid == $id && in_array($types[$idx] ?? '', $typeArray)) {
                    $rowAmount = (float)($amounts[$idx] ?? 0);
                    if ($rowAmount <= 0) continue;

                    $narrText = '';
                    if (isset($narrIds[$idx])) {
                        if (is_numeric($narrIds[$idx])) {
                            $narrText = DB::table('narrations')->where('id', $narrIds[$idx])->value('narration');
                        } else {
                            $narrText = $narrIds[$idx];
                        }
                    }
                    
                    $hType = strtolower($iv->account_head ?? '');
                    $depositAccName = '';
                    if ($hType === 'vendor') {
                        $depositAccName = DB::table('vendors')->where('id', $iv->account_id)->value('name');
                    } elseif (in_array($hType, ['customer', 'walkin', 'subcustomer'])) {
                        $depositAccName = DB::table('customers')->where('id', $iv->account_id)->value('customer_name');
                    } else {
                        $depositAccName = DB::table('accounts')->where('id', $iv->account_id)->value('title');
                    }
                    
                    $descParts = [];
                    if ($narrText) $descParts[] = $narrText;
                    if (!empty($iv->remarks)) $descParts[] = $iv->remarks;
                    
                    $baseDesc = !empty($descParts) ? implode(' ; ', $descParts) : 'Income Voucher';
                    $desc = $depositAccName ? $baseDesc . ' ; ' . $depositAccName : $baseDesc;
                    $rowRef = is_array($refNos) ? trim((string)($refNos[$idx] ?? '')) : trim((string)$iv->reference_no);
                    if (strtolower($rowRef) === 'null') $rowRef = '';
                    if ($rowRef !== '') {
                        $refLabel = (stripos($rowRef, 'ref') !== false) ? $rowRef : ('Ref# ' . $rowRef);
                        $desc .= ' (' . $refLabel . ')';
                    }

                    $transactions[] = [
                        'created_at' => $iv->created_at,
                        'id' => $iv->id . '_' . $idx,
                        'date' => $iv->entry_date ?: $iv->created_at,
                        'ref' => 'IV',
                        'inv' => $iv->ivid,
                        'desc' => $desc,
                        'price' => 0, 'qty' => 0, 
                        'debit' => 0,
                        'credit' => $rowAmount,
                        'priority' => 60
                    ];
                }
            }
        }

        // 8. Customer Claims
        $claimDateCol = $this->getDateColumn('customer_claims');
        $claims = $this->ledgerQuery(\App\Models\CustomerClaim::class)->with(['product', 'replacementProduct'])
            ->where('party_id', $id)
            ->whereIn('party_type', $typeArray)
            ->where('status', 'Posted')
            ->whereBetween(DB::raw($claimDateCol), [$start, $end])
            ->get();
            
        foreach ($claims as $claim) {
            if ($claim->claim_type === 'item_return' || $claim->claim_type === 'claim_hold') {
                continue;
            }

            $productName = $claim->product->name ?? 'Battery';
            $salesPrice = (float) $claim->sales_price;
            $claimDate = $claim->entry_date ?: substr((string) $claim->created_at, 0, 10);
            $claimInv = preg_replace('/[^0-9]/', '', $claim->claim_no ?? '0');

            if ($salesPrice > 0) {
                $transactions[] = [
                    'created_at' => $claim->created_at,
                    'id' => 'clm_' . $claim->id . '_f',
                    'date' => $claimDate,
                    'ref' => 'CLM',
                    'inv' => $claimInv,
                    'desc' => 'Claim Received: ' . $productName . ' (' . $claim->claim_no . ')',
                    'price' => 0, 'qty' => 1, 'debit' => 0, 'credit' => $salesPrice,
                    'priority' => 30
                ];
            }
            if ($claim->claim_type === 'credit_note' && (float)$claim->replacement_sales_price > 0) {
                $transactions[] = [
                    'created_at' => $claim->created_at,
                    'id' => 'clm_' . $claim->id . '_r',
                    'date' => $claimDate,
                    'ref' => 'CLM',
                    'inv' => $claimInv,
                    'desc' => 'Claim Replacement: ' . ($claim->replacementProduct->name ?? 'Battery') . ' (' . $claim->claim_no . ')',
                    'price' => 0, 'qty' => 1, 'debit' => (float)$claim->replacement_sales_price, 'credit' => 0,
                    'priority' => 31
                ];
            }
        }
        // 12. Claim Credit Notes (CIR) - item-wise like PRJ
        $crnDateCol = $this->getDateColumn('claim_credit_notes');
        $crNotes = $this->ledgerQuery(\App\Models\ClaimCreditNote::class)->where('party_id', $id)
            ->whereIn('party_type', $typeArray)
            ->where('status', 'Posted')
            ->whereBetween(DB::raw($crnDateCol), [$start, $end])
            ->with(['items.product.brandRelation'])
            ->get();
        foreach ($crNotes as $crn) {
            $crnDate = $crn->date ?? $crn->entry_date ?? substr((string)$crn->created_at, 0, 10);
            $crnInv = preg_replace('/[^0-9]/', '', $crn->voucher_no ?? '0');
            $itemSum = 0;

            foreach ($crn->items as $item) {
                $brand = $item->product->brandRelation->name ?? '';
                $qty = (float)$item->quantity;
                $lineDebit = (float)($item->line_total ?? 0);
                if ($lineDebit <= 0 && $qty > 0) {
                    $lineDebit = max(0, (float)($item->amount ?? 0) - (float)($item->discount_amount ?? 0));
                }
                $price = ($qty > 0 && $lineDebit > 0) ? ($lineDebit / $qty) : (float)($item->price ?? 0);
                $itemSum += $lineDebit;

                $transactions[] = [
                    'created_at' => $crn->created_at,
                    'id' => 'crn_item_' . $item->id,
                    'date' => $crnDate,
                    'ref' => 'CIR',
                    'inv' => $crnInv,
                    'desc' => ($brand ? $brand . ' - ' : '') . ($item->product->name ?? 'Product'),
                    'price' => $price,
                    'qty' => $qty,
                    'debit' => $lineDebit,
                    'credit' => 0,
                    'priority' => 32,
                ];
            }

            $whtAmount = (float)($crn->wht_amount ?? 0);
            if ($whtAmount > 0) {
                $whtHeadName = 'WHT ' . ($crn->wht_percent ?? 0) . '%';
                if (!empty($crn->wht_account_id)) {
                    $whtAcc = $this->ledgerQuery(Account::class)->find($crn->wht_account_id);
                    if ($whtAcc) {
                        $whtHeadName = $whtAcc->title;
                    }
                }
                $transactions[] = [
                    'created_at' => $crn->created_at,
                    'id' => 'crn_' . $crn->id . '_wht',
                    'date' => $crnDate,
                    'ref' => 'CIR',
                    'inv' => $crnInv,
                    'desc' => $whtHeadName,
                    'price' => 0,
                    'qty' => 0,
                    'debit' => $whtAmount,
                    'credit' => 0,
                    'priority' => 33,
                ];
            }

            $netTotal = (float)($crn->net_total ?? 0);
            $postedSum = $itemSum + $whtAmount;

            if ($crn->items->isEmpty()) {
                $transactions[] = [
                    'created_at' => $crn->created_at,
                    'id' => 'crn_' . $crn->id,
                    'date' => $crnDate,
                    'ref' => 'CIR',
                    'inv' => $crnInv,
                    'desc' => 'CIR: ' . $crn->voucher_no,
                    'price' => 0,
                    'qty' => 0,
                    'debit' => $netTotal,
                    'credit' => 0,
                    'priority' => 32,
                ];
            } elseif (abs($postedSum - $netTotal) > 0.01) {
                $diff = $netTotal - $postedSum;
                $transactions[] = [
                    'created_at' => $crn->created_at,
                    'id' => 'crn_' . $crn->id . '_adj',
                    'date' => $crnDate,
                    'ref' => 'CIR',
                    'inv' => $crnInv,
                    'desc' => 'Claim Credit Note Adjustment',
                    'price' => 0,
                    'qty' => 0,
                    'debit' => $diff > 0 ? $diff : 0,
                    'credit' => $diff < 0 ? abs($diff) : 0,
                    'priority' => 34,
                ];
            }
        }

        $this->sortLedgerDetailsByCreatedAt($transactions);

        return $transactions;
    }

}
