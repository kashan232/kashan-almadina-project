<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\Account;
use App\Models\Customer;
use App\Models\InwardGatepass;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\StockHold;
use App\Models\UserGroup;
use App\Models\Vendor;

class HomeController extends Controller
{
    public function index(Request $request)
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $user = Auth::user();
        $isAdmin = $user->isAdmin();
        $period = $request->get('period', 'monthly'); // daily, weekly, monthly

        // Date range scoping based on selected filter
        $now = now();
        if ($period === 'daily') {
            $startDate = $now->copy()->startOfDay();
            $endDate = $now->copy()->endOfDay();
        } elseif ($period === 'weekly') {
            $startDate = $now->copy()->startOfWeek();
            $endDate = $now->copy()->endOfWeek();
        } else { // monthly (default)
            $startDate = $now->copy()->startOfMonth();
            $endDate = $now->copy()->endOfMonth();
        }

        $scopedUserId = $isAdmin ? null : $user->id;
        $fromStr = $startDate->toDateString();
        $toStr = $endDate->toDateString();

        // Base Query (actual sales only, excluding sale orders)
        $salesQuery = Sale::withoutGlobalScopes()
            ->where('is_sale_order', 0);

        // Non-admin users see ONLY their own sales
        if (!$isAdmin) {
            $salesQuery->where('created_by', $user->id);
        }

        // Filtered Actual Net Sales Amount for the active period
        $filteredSalesAmount = $this->calculateNetSales($fromStr, $toStr, $scopedUserId);

        $filteredSalesCount = (clone $salesQuery)
            ->whereBetween(DB::raw("COALESCE(NULLIF(entry_date, ''), DATE(created_at))"), [$fromStr, $toStr])
            ->count();

        // 1. User-Wise Sales Summary Cards
        // Admin sees all users who created sales; User sees only self
        $userSalesCardsQuery = Sale::withoutGlobalScopes()
            ->where('is_sale_order', 0)
            ->selectRaw('created_by, COUNT(*) as total_orders')
            ->whereBetween(DB::raw("COALESCE(NULLIF(entry_date, ''), DATE(created_at))"), [$fromStr, $toStr])
            ->groupBy('created_by');

        if (!$isAdmin) {
            $userSalesCardsQuery->where('created_by', $user->id);
        }

        $userSalesRaw = $userSalesCardsQuery->get()->keyBy('created_by');
        $userNetSales = $this->calculateNetSalesByUser($fromStr, $toStr, $scopedUserId);

        // Map with User names
        $userCards = [];
        if ($isAdmin) {
            $usersList = \App\Models\User::all();
            foreach ($usersList as $u) {
                $stat = $userSalesRaw->get($u->id);
                $userCards[] = [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'total_orders' => (int) ($stat->total_orders ?? 0),
                    'total_amount' => (float) ($userNetSales[$u->id] ?? 0),
                ];
            }
            // Sort by total_amount descending
            usort($userCards, fn($a, $b) => $b['total_amount'] <=> $a['total_amount']);
        } else {
            $stat = $userSalesRaw->get($user->id);
            $userCards[] = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'total_orders' => (int) ($stat->total_orders ?? 0),
                'total_amount' => (float) ($userNetSales[$user->id] ?? 0),
            ];
        }

        // 2. Chart Data Generation according to period
        $chartLabels = [];
        $chartSales = [];

        if ($period === 'daily') {
            // Last 7 days daily breakdown
            for ($i = 6; $i >= 0; $i--) {
                $dt = today()->subDays($i);
                $chartLabels[] = $dt->format('d M (D)');
                $dStr = $dt->toDateString();
                $chartSales[] = $this->calculateNetSales($dStr, $dStr, $scopedUserId);
            }
        } elseif ($period === 'weekly') {
            // Last 8 weeks breakdown
            for ($i = 7; $i >= 0; $i--) {
                $wStart = today()->subWeeks($i)->startOfWeek();
                $wEnd = today()->subWeeks($i)->endOfWeek();
                $chartLabels[] = 'W' . $wStart->format('W') . ' (' . $wStart->format('d M') . ')';
                $chartSales[] = $this->calculateNetSales($wStart->toDateString(), $wEnd->toDateString(), $scopedUserId);
            }
        } else {
            // Monthly breakdown (Last 6 Months)
            for ($i = 5; $i >= 0; $i--) {
                $mStart = today()->subMonths($i)->startOfMonth();
                $mEnd = today()->subMonths($i)->endOfMonth();
                $chartLabels[] = $mStart->format('M Y');
                $chartSales[] = $this->calculateNetSales($mStart->toDateString(), $mEnd->toDateString(), $scopedUserId);
            }
        }

        $chartData = [
            'labels' => $chartLabels,
            'sales'  => $chartSales,
        ];

        // 3. Group-Wise Expenses from Chart of Accounts
        $userGroupIds = $user->userGroups()->pluck('user_groups.id')->map(fn ($id) => (int) $id)->all();
        $allGroupsMap = UserGroup::pluck('group_name', 'id')->toArray();
        $glController = app(\App\Http\Controllers\GeneralLedgerController::class);

        $expenseAccountsQuery = Account::withoutGlobalScopes()
            ->where(function ($q) {
                $q->where('head_id', 60000)
                  ->orWhereHas('head', fn ($h) => $h->whereRaw("UPPER(name) LIKE '%EXPENSE%'"));
            });

        if (!$isAdmin && !empty($userGroupIds)) {
            $expenseAccountsQuery->where(function ($sub) use ($userGroupIds) {
                foreach ($userGroupIds as $gid) {
                    $sub->orWhereJsonContains('user_group_ids', (string) $gid)
                        ->orWhereJsonContains('user_group_ids', (int) $gid);
                }
            });
        } elseif (!$isAdmin && empty($userGroupIds)) {
            $expenseAccountsQuery->whereRaw('1 = 0');
        }

        $expenseAccounts = $expenseAccountsQuery->orderBy('title')->get();
        $groupExpenseMap = [];
        $totalExpenses = 0.0;

        foreach ($expenseAccounts as $acc) {
            $txs = $glController->fetchTransactions('account', $acc->id, $fromStr, $toStr);
            $accNet = 0.0;
            foreach ($txs as $t) {
                $accNet += (float) ($t['debit'] ?? 0) - (float) ($t['credit'] ?? 0);
            }
            $totalExpenses += $accNet;

            $accGroupIds = is_array($acc->user_group_ids)
                ? array_values(array_filter(array_map('intval', $acc->user_group_ids)))
                : [];

            if (empty($accGroupIds)) {
                $gKey = 'unassigned';
                if (!isset($groupExpenseMap[$gKey])) {
                    $groupExpenseMap[$gKey] = [
                        'group_name' => 'General / Unassigned',
                        'accounts' => [],
                        'total_amount' => 0.0,
                    ];
                }
                $groupExpenseMap[$gKey]['accounts'][] = [
                    'title' => $acc->title,
                    'amount' => $accNet,
                ];
                $groupExpenseMap[$gKey]['total_amount'] += $accNet;
            } else {
                foreach ($accGroupIds as $gid) {
                    if (!$isAdmin && !in_array($gid, $userGroupIds, true)) {
                        continue;
                    }
                    $gName = $allGroupsMap[$gid] ?? ('Group #' . $gid);
                    if (!isset($groupExpenseMap[$gid])) {
                        $groupExpenseMap[$gid] = [
                            'group_name' => $gName,
                            'accounts' => [],
                            'total_amount' => 0.0,
                        ];
                    }
                    $groupExpenseMap[$gid]['accounts'][] = [
                        'title' => $acc->title,
                        'amount' => $accNet,
                    ];
                    $groupExpenseMap[$gid]['total_amount'] += $accNet;
                }
            }
        }

        $groupExpenseCards = array_values($groupExpenseMap);
        usort($groupExpenseCards, fn ($a, $b) => $b['total_amount'] <=> $a['total_amount']);

        return view('admin_panel.dashboard', compact(
            'isAdmin',
            'period',
            'filteredSalesAmount',
            'filteredSalesCount',
            'userCards',
            'chartData',
            'totalExpenses',
            'groupExpenseCards'
        ));
    }

    public function dashboardReport()
    {
        $userId = Auth::id();
        // Dashboard Statistics
        $stats = [
            // Products
            'total_products' => Product::count(),
            
            // Inward Gatepass
            'total_inward' => InwardGatepass::count(),
            'inward_with_bills' => InwardGatepass::where('status', 'linked')->count(), 
            'inward_pending_bills' => InwardGatepass::where('status', 'pending')->count(), 
            
            // Purchases
            'total_purchases' => Purchase::count(),
            'total_purchase_amount' => Purchase::sum('net_amount') ?? 0, 
            
            // Vendors
            'total_vendors' => Vendor::count(),
            
            // Sales
            'total_sales' => Sale::count(),
            'total_sales_amount' => Sale::sum('total_balance') ?? 0,
            'today_sales' => Sale::whereDate('created_at', today())->count(),
            'today_sales_amount' => Sale::whereDate('created_at', today())->sum('total_balance') ?? 0,
            
            // Stock Holds
            'total_stock_holds' => \App\Models\StockHold::where('status', '0')->count(), 
            
            // Customers
            'total_customers' => Customer::count(),
            
            // Customer Credit
            'total_customer_credit' => Sale::sum('previous_balance') ?? 0,
            'pending_payments' => Sale::where('total_balance', '>', 0)->sum('total_balance') ?? 0,
        ];
        
        // Chart Data - Sales & Purchases
        $dailySales = []; $dailySalesLabels = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = today()->subDays($i);
            $dailySalesLabels[] = $date->format('D');
            $dailySales[] = Sale::whereDate('created_at', $date)->sum('total_balance') ?? 0;
        }
        $dailyPurchases = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = today()->subDays($i);
            $dailyPurchases[] = Purchase::whereDate('created_at', $date)->sum('net_amount') ?? 0;
        }
        
        $chartData = [
            'daily' => [
                'labels' => $dailySalesLabels,
                'sales' => $dailySales,
                'purchases' => $dailyPurchases,
            ],
        ];
        
        $recent_sales = Sale::with('customer')->latest()->take(5)->get();
        $recent_purchases = Purchase::with('vendor')->latest()->take(5)->get();
        $stock_holds_details = \App\Models\StockHold::where('status', '0')->latest()->take(10)->get(); 
        
        return view('admin_panel.reports.dashboard', compact('userId', 'stats', 'chartData', 'recent_sales', 'recent_purchases', 'stock_holds_details'));
    }

    /**
     * Calculate actual net sales (SJ - SRJ - CLM-CN + CLM-Rep) matching SalesReportController.
     */
    private function calculateNetSales(string $fromDate, string $toDate, ?int $userId = null): float
    {
        $salesSum = (float) DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.is_sale_order', 0)
            ->whereBetween(DB::raw("COALESCE(NULLIF(sales.entry_date, ''), DATE(sales.created_at))"), [$fromDate, $toDate])
            ->when($userId !== null, fn ($q) => $q->where('sales.created_by', $userId))
            ->sum('sale_items.amount');

        $returnsSum = (float) DB::table('sale_return_items')
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->whereBetween(DB::raw("COALESCE(NULLIF(sale_returns.entry_date, ''), sale_returns.`current_date`)"), [$fromDate, $toDate])
            ->when($userId !== null, fn ($q) => $q->where('sale_returns.created_by', $userId))
            ->sum('sale_return_items.amount');

        $claimsNet = (float) DB::table('customer_claims')
            ->where('status', 'Posted')
            ->where('claim_type', 'credit_note')
            ->whereBetween(DB::raw('DATE(claim_date)'), [$fromDate, $toDate])
            ->when($userId !== null, fn ($q) => $q->where('created_by', $userId))
            ->selectRaw('COALESCE(SUM((CASE WHEN replacement_product_id IS NOT NULL OR COALESCE(replacement_sales_price, 0) > 0 THEN COALESCE(replacement_sales_price, 0) ELSE 0 END) - COALESCE(sales_price, 0)), 0) as net_claim')
            ->value('net_claim');

        return round($salesSum - $returnsSum + $claimsNet, 2);
    }

    /**
     * Calculate actual net sales grouped by created_by user ID.
     */
    private function calculateNetSalesByUser(string $fromDate, string $toDate, ?int $userId = null): array
    {
        $totals = [];

        $salesByUser = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.is_sale_order', 0)
            ->whereBetween(DB::raw("COALESCE(NULLIF(sales.entry_date, ''), DATE(sales.created_at))"), [$fromDate, $toDate])
            ->when($userId !== null, fn ($q) => $q->where('sales.created_by', $userId))
            ->groupBy('sales.created_by')
            ->selectRaw('sales.created_by, COALESCE(SUM(sale_items.amount), 0) as amt')
            ->pluck('amt', 'created_by');

        foreach ($salesByUser as $uid => $amt) {
            $totals[$uid] = ($totals[$uid] ?? 0) + (float) $amt;
        }

        $returnsByUser = DB::table('sale_return_items')
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->whereBetween(DB::raw("COALESCE(NULLIF(sale_returns.entry_date, ''), sale_returns.`current_date`)"), [$fromDate, $toDate])
            ->when($userId !== null, fn ($q) => $q->where('sale_returns.created_by', $userId))
            ->groupBy('sale_returns.created_by')
            ->selectRaw('sale_returns.created_by, COALESCE(SUM(sale_return_items.amount), 0) as amt')
            ->pluck('amt', 'created_by');

        foreach ($returnsByUser as $uid => $amt) {
            $totals[$uid] = ($totals[$uid] ?? 0) - (float) $amt;
        }

        $claimsByUser = DB::table('customer_claims')
            ->where('status', 'Posted')
            ->where('claim_type', 'credit_note')
            ->whereBetween(DB::raw('DATE(claim_date)'), [$fromDate, $toDate])
            ->when($userId !== null, fn ($q) => $q->where('created_by', $userId))
            ->groupBy('created_by')
            ->selectRaw('created_by, COALESCE(SUM((CASE WHEN replacement_product_id IS NOT NULL OR COALESCE(replacement_sales_price, 0) > 0 THEN COALESCE(replacement_sales_price, 0) ELSE 0 END) - COALESCE(sales_price, 0)), 0) as amt')
            ->pluck('amt', 'created_by');

        foreach ($claimsByUser as $uid => $amt) {
            $totals[$uid] = ($totals[$uid] ?? 0) + (float) $amt;
        }

        return $totals;
    }
}
