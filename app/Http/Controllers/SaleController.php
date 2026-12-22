<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Product;
use App\Models\Account;
use App\Models\AccountHead;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\VendorLedger;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Models\Productbooking;
use App\Models\ProductBookingItem;
use App\Models\WarehouseStock;
use App\Models\Voucher;
use App\Models\ReceiptsVoucher;
use App\Services\PartyLedgerService;
use App\Services\StockHoldPostingService;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaleController extends Controller
{
    /* -------- Lists & screens -------- */
    public function index(Request $request)
    {
        if ($request->ajax() || $request->has('draw')) {
            return $this->getSalesDatatable($request);
        }

        $userGroups = \App\Models\UserGroup::orderBy('group_name')->get();

        return view('admin_panel.sale.index', [
            'sales' => collect([]),
            'userGroups' => $userGroups
        ]);
    }

    public function getSalesDatatable(Request $request)
    {
        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 25);
        $searchValue = trim($request->input('search.value', ''));
        
        $orderColumnIdx = $request->input('order.0.column', 2);
        $orderDir = strtolower($request->input('order.0.dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        
        $statusFilter = $request->input('status', '');
        $startDate = $request->input('start_date', '');
        $endDate = $request->input('end_date', '');
        $userGroupId = $request->input('user_group_id', '');

        $userGroupsMap = \App\Models\UserGroup::pluck('group_name', 'id')->toArray();
        $mapRowGroups = function($s) use ($userGroupsMap) {
            $gIds = [];
            if (!empty($s->user_group_ids)) {
                $raw = is_string($s->user_group_ids) ? json_decode($s->user_group_ids, true) : $s->user_group_ids;
                if (is_array($raw)) $gIds = array_merge($gIds, $raw);
            }
            $party = ($s->p_type === 'vendor') ? $s->vendor : $s->customer;
            if ($party && !empty($party->user_group_ids)) {
                $raw = is_string($party->user_group_ids) ? json_decode($party->user_group_ids, true) : $party->user_group_ids;
                if (is_array($raw)) $gIds = array_merge($gIds, $raw);
            }
            $gIds = array_unique(array_filter($gIds));
            $names = [];
            foreach ($gIds as $id) {
                if (isset($userGroupsMap[$id])) $names[] = $userGroupsMap[$id];
            }
            return $names;
        };

        $applyGroupFilter = function($query) use ($userGroupId) {
            if (!empty($userGroupId)) {
                $groupId = (string) $userGroupId;
                $groupIdInt = (int) $userGroupId;
                $query->where(function($q) use ($groupId, $groupIdInt) {
                    $q->whereJsonContains('user_group_ids', $groupId)
                      ->orWhereJsonContains('user_group_ids', $groupIdInt)
                      ->orWhereHas('customer', function($cq) use ($groupId, $groupIdInt) {
                          $cq->whereJsonContains('user_group_ids', $groupId)
                            ->orWhereJsonContains('user_group_ids', $groupIdInt);
                      })
                      ->orWhereHas('vendor', function($vq) use ($groupId, $groupIdInt) {
                          $vq->whereJsonContains('user_group_ids', $groupId)
                            ->orWhereJsonContains('user_group_ids', $groupIdInt);
                      });
                });
            }
        };

        $applySearchFilter = function($query) use ($searchValue) {
            if (!empty($searchValue)) {
                $query->where(function($q) use ($searchValue) {
                    $q->where('invoice_no', 'like', "%{$searchValue}%")
                      ->orWhere('manual_invoice', 'like', "%{$searchValue}%")
                      ->orWhereHas('customer', function($cq) use ($searchValue) {
                          $cq->where('customer_name', 'like', "%{$searchValue}%");
                      })
                      ->orWhereHas('vendor', function($vq) use ($searchValue) {
                          $vq->where('name', 'like', "%{$searchValue}%");
                      })
                      ->orWhereHas('items.product', function($pq) use ($searchValue) {
                          $pq->where('name', 'like', "%{$searchValue}%");
                      });
                });
            }
        };

        $csrfToken = csrf_token();

        if ($statusFilter === 'Unposted') {
            $bQuery = Productbooking::with(['customer', 'vendor', 'items.product', 'items.warehouse', 'user']);
            if (!empty($startDate)) $bQuery->whereDate('created_at', '>=', $startDate);
            if (!empty($endDate)) $bQuery->whereDate('created_at', '<=', $endDate);
            $applyGroupFilter($bQuery);
            $recordsTotal = (clone $bQuery)->count();
            $applySearchFilter($bQuery);
            $recordsFiltered = (clone $bQuery)->count();
            if ($orderColumnIdx == 4) {
                $bQuery->orderBy('created_at', $orderDir)
                    ->orderByRaw("CAST(invoice_no AS UNSIGNED) {$orderDir}");
            } else {
                $bQuery->orderByRaw("CAST(invoice_no AS UNSIGNED) {$orderDir}")
                    ->orderBy('id', $orderDir);
            }
            if ($length > 0) $bQuery->skip($start)->take($length);
            $rows = $bQuery->get();
        } elseif ($statusFilter === 'Posted') {
            $sQuery = Sale::with(['customer', 'vendor', 'items.product', 'items.warehouse', 'user']);
            if (!empty($startDate)) $sQuery->whereDate('created_at', '>=', $startDate);
            if (!empty($endDate)) $sQuery->whereDate('created_at', '<=', $endDate);
            $applyGroupFilter($sQuery);
            $recordsTotal = (clone $sQuery)->count();
            $applySearchFilter($sQuery);
            $recordsFiltered = (clone $sQuery)->count();

            if ($orderColumnIdx == 4) {
                $sQuery->orderBy('created_at', $orderDir)
                    ->orderByRaw("CAST(invoice_no AS UNSIGNED) {$orderDir}");
            } else {
                $sQuery->orderByRaw("CAST(invoice_no AS UNSIGNED) {$orderDir}")
                    ->orderBy('id', $orderDir);
            }

            if ($length > 0) $sQuery->skip($start)->take($length);
            $rows = $sQuery->get();
        } else {
            // Status: All -> include both Posted (Sale) and Unposted (Productbooking)
            $bQuery = Productbooking::query();
            $sQuery = Sale::query();

            if (!empty($startDate)) {
                $bQuery->whereDate('created_at', '>=', $startDate);
                $sQuery->whereDate('created_at', '>=', $startDate);
            }
            if (!empty($endDate)) {
                $bQuery->whereDate('created_at', '<=', $endDate);
                $sQuery->whereDate('created_at', '<=', $endDate);
            }
            $applyGroupFilter($bQuery);
            $applyGroupFilter($sQuery);

            $recordsTotal = (clone $sQuery)->count() + (clone $bQuery)->count();

            $applySearchFilter($bQuery);
            $applySearchFilter($sQuery);

            $bFiltered = (clone $bQuery)->count();
            $sFiltered = (clone $sQuery)->count();
            $recordsFiltered = $sFiltered + $bFiltered;

            if ($bFiltered === 0) {
                $sQuery->with(['customer', 'vendor', 'items.product', 'items.warehouse', 'user']);
                if ($orderColumnIdx == 4) {
                    $sQuery->orderBy('created_at', $orderDir)
                        ->orderByRaw("CAST(invoice_no AS UNSIGNED) {$orderDir}");
                } else {
                    $sQuery->orderByRaw("CAST(invoice_no AS UNSIGNED) {$orderDir}")
                        ->orderBy('id', $orderDir);
                }
                if ($length > 0) $sQuery->skip($start)->take($length);
                $rows = $sQuery->get();
            } else {
                $fetchLimit = $length > 0 ? ($start + $length + 50) : null;

                $bMetaQ = (clone $bQuery)->select('id', 'invoice_no', 'entry_date', 'created_at');
                $sMetaQ = (clone $sQuery)->select('id', 'invoice_no', 'entry_date', 'created_at');

                if ($orderColumnIdx == 4) {
                    $bMetaQ->orderBy('created_at', $orderDir)->orderBy('id', $orderDir);
                    $sMetaQ->orderBy('created_at', $orderDir)->orderBy('id', $orderDir);
                } else {
                    $bMetaQ->orderByRaw("CAST(invoice_no AS UNSIGNED) {$orderDir}")->orderBy('id', $orderDir);
                    $sMetaQ->orderByRaw("CAST(invoice_no AS UNSIGNED) {$orderDir}")->orderBy('id', $orderDir);
                }

                if ($fetchLimit !== null) {
                    $bMetaQ->take($fetchLimit);
                    $sMetaQ->take($fetchLimit);
                }

                $combinedMeta = collect();
                foreach ($bMetaQ->get() as $bm) {
                    $combinedMeta->push([
                        'source' => 'booking',
                        'id' => $bm->id,
                        'inv' => (int) preg_replace('/[^0-9]/', '', (string) $bm->invoice_no),
                        'date' => $bm->entry_date ? \Carbon\Carbon::parse($bm->entry_date)->timestamp : ($bm->created_at ? $bm->created_at->timestamp : 0),
                        'created' => $bm->created_at ? $bm->created_at->timestamp : 0,
                    ]);
                }
                foreach ($sMetaQ->get() as $sm) {
                    $combinedMeta->push([
                        'source' => 'sale',
                        'id' => $sm->id,
                        'inv' => (int) preg_replace('/[^0-9]/', '', (string) $sm->invoice_no),
                        'date' => $sm->entry_date ? \Carbon\Carbon::parse($sm->entry_date)->timestamp : ($sm->created_at ? $sm->created_at->timestamp : 0),
                        'created' => $sm->created_at ? $sm->created_at->timestamp : 0,
                    ]);
                }

                $descending = ($orderDir === 'desc');
                $combinedMeta = $combinedMeta->sort(function ($a, $b) use ($orderColumnIdx, $descending) {
                    if ($orderColumnIdx == 2) {
                        $cmp = $a['inv'] <=> $b['inv'];
                        if ($cmp === 0) $cmp = $a['created'] <=> $b['created'];
                    } else {
                        $cmp = $a['date'] <=> $b['date'];
                        if ($cmp === 0) $cmp = $a['created'] <=> $b['created'];
                    }
                    return $descending ? -$cmp : $cmp;
                })->values();

                $pageMeta = $length > 0 ? $combinedMeta->slice($start, $length)->values() : $combinedMeta;

                $bookingIds = $pageMeta->where('source', 'booking')->pluck('id')->all();
                $saleIds = $pageMeta->where('source', 'sale')->pluck('id')->all();

                $bookingsMap = !empty($bookingIds)
                    ? Productbooking::with(['customer', 'vendor', 'items.product', 'items.warehouse', 'user'])->whereIn('id', $bookingIds)->get()->keyBy('id')
                    : collect();
                $salesMap = !empty($saleIds)
                    ? Sale::with(['customer', 'vendor', 'items.product', 'items.warehouse', 'user'])->whereIn('id', $saleIds)->get()->keyBy('id')
                    : collect();

                $rows = collect();
                foreach ($pageMeta as $pm) {
                    $model = ($pm['source'] === 'booking') ? $bookingsMap->get($pm['id']) : $salesMap->get($pm['id']);
                    if ($model) $rows->push($model);
                }
            }
        }

        $rows = $rows->values();
        $data = [];
        foreach ($rows as $i => $s) {
            $entryStatus = ($s instanceof Productbooking) ? 'Unposted' : 'Posted';
            $s->p_type = ($entryStatus === 'Posted') ? ($s->partyType ?? 'customer') : ($s->party_type ?? 'customer');
            $groupNames = $mapRowGroups($s);

            $partyName = ($s->p_type === 'vendor') 
                ? ($s->vendor->name ?? 'N/A') 
                : ($s->customer->customer_name ?? 'N/A');

            $whNames = $s->items->map(function($it) {
                return $it->warehouse_id == 0 ? 'Shop' : ($it->warehouse->warehouse_name ?? 'N/A');
            })->unique()->implode(', ');

            $invTotal = ((float)$s->sub_total2 > 0) ? (float)$s->sub_total2 : (float)$s->items->sum('amount');
            $saleReceipts = ($s->receipt1 ?? 0) + ($s->receipt2 ?? 0);
            $netPayable = ((float)$s->total_balance != 0) 
                ? (float)$s->total_balance 
                : ($invTotal - (float)($s->discount_amount ?? 0));

            if ($s->p_type === 'vendor') {
                $partyTypeBadge = '<span class="badge bg-info-subtle text-info border border-info px-1 py-0" style="font-size: 10px;">Vendor</span>';
            } elseif ($s->p_type === 'customer') {
                $partyTypeBadge = '<span class="badge bg-primary-subtle text-primary border border-primary px-1 py-0" style="font-size: 10px;">Customer</span>';
            } else {
                $partyTypeBadge = '<span class="badge bg-secondary-subtle text-secondary border border-secondary px-1 py-0" style="font-size: 10px;">' . ucfirst($s->p_type ?? 'N/A') . '</span>';
            }

            $groupBadges = '';
            if (!empty($groupNames)) {
                foreach ($groupNames as $gName) {
                    $groupBadges .= '<span class="badge bg-secondary-subtle text-dark border px-1 py-0 me-1" style="font-size: 10px;">' . e($gName) . '</span>';
                }
            } else {
                $groupBadges = '<span class="text-muted small">-</span>';
            }

            // Items HTML (CLEAN, NO SCROLLBAR!)
            $itemsHtml = '';
            foreach ($s->items as $it) {
                $pName = e($it->product->name ?? 'Product #' . $it->product_id);
                $itemsHtml .= '<div class="sale-item-entry" title="' . $pName . '">' . $pName . '</div>';
            }

            // Item Qty HTML (CLEAN, NO SCROLLBAR!)
            $itemQtyHtml = '';
            foreach ($s->items as $it) {
                $itemQtyHtml .= '<div class="sale-qty-entry text-primary fw-bold">' . number_format($it->sales_qty ?? 0, 0) . '</div>';
            }

            if ($entryStatus === 'Posted') {
                $statusBadge = '<span class="badge bg-success rounded-pill px-3">Posted</span>';
            } else {
                $statusBadge = '<span class="badge bg-warning text-dark rounded-pill px-3">Unposted</span>';
            }

            if ($entryStatus === 'Unposted') {
                $actionsHtml = '<div class="d-flex gap-1 justify-content-center">
                    <form action="' . url('/sale/' . $s->id . '/post') . '" method="POST" class="d-inline">
                        <input type="hidden" name="_token" value="' . $csrfToken . '">
                        <button type="submit" class="btn btn-primary btn-xs px-2 py-0" title="Post now" style="font-size: 10px;">
                            <i class="fa fa-send"></i> Post
                        </button>
                    </form>
                    <a class="btn btn-outline-warning btn-xs px-1 py-0" href="' . url('/Booking/edit/' . $s->id) . '" title="Edit" style="height: 20px;">
                        <i class="fa fa-edit text-dark"></i>
                    </a>
                    <a href="' . url('/sale/invoice/' . $s->id) . '" target="_blank" class="btn btn-outline-primary btn-xs px-1 py-0" title="Print Invoice" style="height: 20px; font-size: 10px; line-height: 18px;">
                        <i class="fa fa-print"></i> Inv
                    </a>
                    <a href="' . url('/sale/dc/' . $s->id) . '" target="_blank" class="btn btn-outline-secondary btn-xs px-1 py-0" title="Delivery Challan (DC)" style="height: 20px; font-size: 10px; line-height: 18px;">
                        <i class="fa fa-truck"></i> DC
                    </a>
                    <form action="' . url('/sale/' . $s->id) . '" method="POST" class="d-inline" onsubmit="return confirm(\'Delete this unposted booking?\')">
                        <input type="hidden" name="_token" value="' . $csrfToken . '">
                        <input type="hidden" name="_method" value="DELETE">
                        <button type="submit" class="btn btn-outline-danger btn-xs px-1 py-0" title="Delete" style="height: 20px;">
                            <i class="fa fa-trash"></i>
                        </button>
                    </form>
                </div>';
            } else {
                $actionsHtml = '<div class="d-flex gap-1 justify-content-center">
                    <a href="' . url('/sale/invoice/' . $s->id) . '" target="_blank" class="btn btn-outline-primary btn-xs px-1 py-0" title="Print Invoice" style="height: 20px; font-size: 10px; line-height: 18px;">
                        <i class="fa fa-print"></i> Inv
                    </a>
                    <a href="' . url('/sale/dc/' . $s->id) . '" target="_blank" class="btn btn-outline-dark btn-xs px-1 py-0" title="Delivery Challan (DC)" style="height: 20px; font-size: 10px; line-height: 18px;">
                        <i class="fa fa-truck"></i> DC
                    </a>
                    <a href="' . url('/sale/' . $s->id . '/view') . '" class="btn btn-outline-info btn-xs px-1 py-0" title="View Sale" style="height: 20px;">
                        <i class="fa fa-eye"></i>
                    </a>
                </div>';
            }

            $data[] = [
                'index' => $start + $i + 1,
                'type' => '<span class="text-muted small">SJ</span>',
                'inv_no' => '<span class="fw-bold text-primary">' . (int) preg_replace('/[^0-9]/', '', $s->invoice_no) . '</span>',
                'manual_inv' => e($s->manual_invoice ?? '-'),
                'date' => '<span class="small">' . \Carbon\Carbon::parse($s->entry_date ?? $s->created_at)->format('d-M-Y') . '</span>',
                'party_type' => $partyTypeBadge,
                'customer' => '<span class="fw-bold text-dark small">' . e($partyName) . '</span>',
                'group' => $groupBadges,
                'warehouse' => '<div class="text-muted" style="font-size: 10px;"><i class="fa fa-building-o me-1"></i>' . e(\Illuminate\Support\Str::limit($whNames ?: '-', 20)) . '</div>',
                'items' => $itemsHtml,
                'item_qty' => $itemQtyHtml,
                'total_qty' => '<span class="fw-bold text-info">' . number_format($s->items->sum('sales_qty'), 0) . '</span>',
                'inv_total' => '<span class="fw-bold">' . number_format($invTotal, 0) . '</span>',
                'discount' => '<span class="text-danger">' . number_format($s->discount_amount ?? 0, 0) . '</span>',
                'ac_allocation' => number_format($saleReceipts, 0),
                'net_payable' => '<span class="fw-bold text-primary">' . number_format($netPayable, 0) . '</span>',
                'created_by' => '<span class="text-dark small">' . e($s->user->name ?? 'System') . '</span>',
                'status' => $statusBadge,
                'actions' => $actionsHtml,
            ];
        }

        return response()->json([
            'draw' => (int) $request->input('draw', 1),
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data' => $data,
        ]);
    }

    protected function getSaleProducts()
    {
        return Product::withInactive()->with(['latestPrice', 'warehouseStocks'])->orderBy('name')->get();
    }

    public function add_sale()
    {
        $warehouses = Warehouse::all();
        $customers = Customer::all();
        $accounts = Account::all();
        $accountHeads = AccountHead::all();
        $products = $this->getSaleProducts();

        // Get next invoice from Sale model generator (ensures INVSLE-003 -> INVSLE-004)
        $nextInvoiceNumber = Sale::generateInvoiceNo();

        return view('admin_panel.sale.add_sale', compact('warehouses', 'customers', 'nextInvoiceNumber', 'accounts', 'accountHeads', 'products'));
    }


    public function Booking()
    {
        $sales = Productbooking::with('items')->latest()->get();
        return view('admin_panel.sale.booking.index', compact('sales'));
    }

    public function editBooking($id)
    {
        $booking = Productbooking::with('items.product', 'customer')->findOrFail($id);
        $warehouses = Warehouse::all();
        $customers = Customer::all();
        $accountHeads = AccountHead::all();
        $accounts = Account::all();
        $nextInvoiceNumber = $booking->invoice_no;
        $products = $this->getSaleProducts();

        return view('admin_panel.sale.add_sale', compact('booking', 'warehouses', 'customers', 'nextInvoiceNumber', 'accountHeads', 'accounts', 'products'));
    }

    public function edit($id)
    {
        $sale = Sale::with('items.product', 'customer')->findOrFail($id);
        $warehouses = Warehouse::all();
        $customers = Customer::all();
        $accountHeads = AccountHead::all();
        $accounts = Account::all();
        $nextInvoiceNumber = $sale->invoice_no;
        $products = $this->getSaleProducts();

        return view('admin_panel.sale.add_sale', compact('sale', 'warehouses', 'customers', 'nextInvoiceNumber', 'accountHeads', 'accounts', 'products'));
    }

    public function show($id)
    {
        $sale = Sale::with(['items.product', 'items.warehouse', 'customer', 'vendor'])->findOrFail($id);
        $warehouses = Warehouse::all();
        $customers = Customer::all();
        $accountHeads = AccountHead::all();
        $accounts = Account::all();
        $nextInvoiceNumber = $sale->invoice_no;
        $viewMode = true;
        $products = $this->getSaleProducts();

        return view('admin_panel.sale.add_sale', compact(
            'sale',
            'warehouses',
            'customers',
            'nextInvoiceNumber',
            'accountHeads',
            'accounts',
            'viewMode',
            'products'
        ));
    }

    public function update(Request $request, $id)
    {
        $sale = Sale::findOrFail($id);

        // Aggregate all receipts from common form input array
        $receiptHeads = $request->input('receipt_head_id', []);
        $receiptAccounts = $request->input('receipt_account_id', []);
        $receiptNarrations = $request->input('receipt_narration', []);
        $rawReceiptAmountsArr = $request->input('receipt_amount', []);
        $receiptAmountsArr = array_map(function($val) { return (float) str_replace(',', '', (string)$val); }, $rawReceiptAmountsArr);
        $totalReceipts = array_sum($receiptAmountsArr);

        $discAmount = (float) str_replace(',', '', $request->discountAmount ?? 0);
        $discPercent = (float) str_replace(',', '', $request->discountPercent ?? 0);
        $orderDiscMode = $request->input('order_discount_mode', 'percent');
        if ($discAmount > 0 && $discPercent <= 0) {
            $orderDiscMode = 'amount';
        } elseif ($discPercent > 0 && $discAmount <= 0) {
            $orderDiscMode = 'percent';
        }

        $sale->update([
            'manual_invoice' => $request->Invoice_main ?? null,
            'customer_id' => $request->customer ?? null,
            'sub_customer' => $request->customerType ?? null,
            'filer_type' => $request->filerType ?? null,
            'address' => $request->address ?? null,
            'tel' => $request->tel ?? null,
            'remarks' => $request->remarks ?? null,
            'sub_total1' => $request->subTotal1 ?? 0,
            'sub_total2' => $request->subTotal2 ?? 0,
            'discount_percent' => $discPercent,
            'discount_amount' => $discAmount,
            'order_discount_mode' => $orderDiscMode,
            'discount_head' => $request->discount_head ?? null,
            'discount_account_id' => $request->discount_account_id ?? null,
            'previous_balance' => $request->previousBalance ?? 0,
            'total_balance' => $request->totalBalance ?? 0,
            'receipt1' => $totalReceipts,
            'receipt2' => 0,
            'receipt_heads' => json_encode($receiptHeads),
            'receipt_accounts' => json_encode($receiptAccounts),
            'receipt_narrations' => json_encode($receiptNarrations),
            'receipt_amounts_json' => json_encode($receiptAmountsArr),
            'final_balance1' => $request->finalBalance1 ?? 0,
            'final_balance2' => $request->finalBalance2 ?? 0,
            'entry_date' => $request->entry_date,
            'entry_time' => $request->entry_time,
        ]);

        SaleItem::where('sale_id', $sale->id)->delete();

        $productIds = $request->input('product_id', []);
        $warehouseIds = $request->input('warehouse_name', []);
        $stocks = $request->input('stock', []);
        $salesPrices = $request->input('sales-price', []);
        $salesQtys = $request->input('sales-qty', []);
        $retailPrices = $request->input('retail-price', []);
        $salesRates = $request->input('sales-rate', []);
        $discPercents = $request->input('discount-percent', []);
        $discAmounts = $request->input('discount-amount', []);
        $amounts = $request->input('sales-amount', []);

        foreach ($warehouseIds as $i => $warehouse_id) {
            $productId = $productIds[$i] ?? null;
            $qty = (float) str_replace(',', '', $salesQtys[$i] ?? 0);

            if (($warehouse_id === null || $warehouse_id === '') || empty($productId) || $qty <= 0) {
                continue;
            }

            // Security Gate: Shop Stock
            if ($warehouse_id == 0 && !auth()->user()->canAccessShop()) {
                return back()->with('error', 'Unauthorized access to Shop Stock.');
            }

            // Security Gate: Warehouse Isolation
            if ($warehouse_id != 0 && !\App\Models\Warehouse::where('id', $warehouse_id)->exists()) {
                return back()->with('error', 'Unauthorized access to Warehouse.');
            }

            SaleItem::create([
                'sale_id' => $sale->id,
                'warehouse_id' => $warehouse_id,
                'product_id' => $productId,
                'stock' => (float) str_replace(',', '', $stocks[$i] ?? 0),
                'price_level' => 0,
                'sales_price' => (float) str_replace(',', '', $salesPrices[$i] ?? 0),
                'sales_qty' => $qty,
                'retail_price' => (float) str_replace(',', '', $retailPrices[$i] ?? 0),
                'sales_rate' => (float) str_replace(',', '', $salesRates[$i] ?? 0),
                'discount_percent' => (float) str_replace(',', '', $discPercents[$i] ?? 0),
                'discount_amount' => (float) str_replace(',', '', $discAmounts[$i] ?? 0),
                'amount' => (float) str_replace(',', '', $amounts[$i] ?? 0),
            ]);
        }

        $this->syncSaleReceiptVoucher($sale->fresh());

        return back()->with('success', 'Sale updated successfully.');
    }

    /* -------- Legacy store (direct form submit) -------- */
    public function store(Request $request)
    {
        $isBooking = $request->has('booking');
        
        // Aggregate all receipts from common form input array
        $receiptAmounts = $request->input('receipt_amount', []);
        $totalReceipts = array_sum(array_map(function($val) { return (float) str_replace(',', '', $val); }, $receiptAmounts));

        $discAmount = (float) str_replace(',', '', $request->discountAmount ?? 0);
        $discPercent = (float) str_replace(',', '', $request->discountPercent ?? 0);
        $orderDiscMode = $request->input('order_discount_mode', 'percent');
        if ($discAmount > 0 && $discPercent <= 0) {
            $orderDiscMode = 'amount';
        } elseif ($discPercent > 0 && $discAmount <= 0) {
            $orderDiscMode = 'percent';
        }

        if ($isBooking) {
                $booking = Productbooking::create([
                    'invoice_no' => $request->Invoice_no,
                    'manual_invoice' => $request->Invoice_main,
                    'customer_id' => $request->customer,
                    'party_type' => $request->input('partyType') ?? null,
                    'sub_customer' => $request->customerType,
                    'filer_type' => $request->filerType,
                    'address' => $request->address,
                    'tel' => $request->tel,
                    'remarks' => $request->remarks,
                    'sub_total1' => (float) str_replace(',', '', $request->subTotal1 ?? 0),
                    'sub_total2' => (float) str_replace(',', '', $request->subTotal2 ?? 0),
                    'discount_percent' => $discPercent,
                    'discount_amount' => $discAmount,
                    'order_discount_mode' => $orderDiscMode,
                    'previous_balance' => (float) str_replace(',', '', $request->previousBalance ?? 0),
                    'total_balance' => (float) str_replace(',', '', $request->totalBalance ?? 0),
                    'receipt1' => $totalReceipts,
                    'receipt2' => 0,
                    'final_balance1' => (float) str_replace(',', '', $request->finalBalance1 ?? 0),
                    'final_balance2' => (float) str_replace(',', '', $request->finalBalance2 ?? 0),
                    'weight' => $request->weight ?? null,
                    'entry_date' => $request->entry_date,
                    'entry_time' => $request->entry_time,
                ]);

            $totalQty = 0;
            foreach ($request->warehouse_name ?? [] as $i => $warehouse_id) {
                $productId = $request->input("product_id.$i");
                $qty = (float) str_replace(',', '', $request->input("sales-qty.$i", 0));
                if (($warehouse_id === null || $warehouse_id === '') || empty($productId) || $qty <= 0) {
                    continue;
                }

                // Security Gate: Shop Stock
                if ($warehouse_id == 0 && !auth()->user()->canAccessShop()) {
                    return back()->with('error', 'Unauthorized access to Shop Stock.');
                }

                // Security Gate: Warehouse Isolation
                if ($warehouse_id != 0 && !\App\Models\Warehouse::where('id', $warehouse_id)->exists()) {
                    return back()->with('error', 'Unauthorized access to Warehouse.');
                }

                $totalQty += $qty;

                ProductBookingItem::create([
                    'booking_id' => $booking->id,
                    'warehouse_id' => $warehouse_id,
                    'product_id' => $productId,
                    'stock' => (float) str_replace(',', '', $request->input("stock.$i", 0)),
                    'price_level' => (float) str_replace(',', '', $request->input("price.$i", 0)),
                    'sales_price' => (float) str_replace(',', '', $request->input("sales-price.$i", 0)),
                    'sales_qty' => $qty,
                    'retail_price' => (float) str_replace(',', '', $request->input("retail-price.$i", 0)),
                    'sales_rate' => (float) str_replace(',', '', $request->input("sales-rate.$i", 0)),
                    'discount_percent' => (float) str_replace(',', '', $request->input("discount-percent.$i", 0)),
                    'discount_amount' => (float) str_replace(',', '', $request->input("discount-amount.$i", 0)),
                    'amount' => (float) str_replace(',', '', $request->input("sales-amount.$i", 0)),
                ]);
            }
            $booking->quantity = $totalQty;
            $booking->save();

            return back()->with('success', 'Booking saved successfully!');
        }

        // Direct Sale (stock minus)
        return DB::transaction(function () use ($request, $discAmount, $discPercent, $orderDiscMode) {
            $invoiceNo = Sale::generateInvoiceNo();
            $sale = Sale::create([
                'invoice_no' => $invoiceNo,
                'manual_invoice' => $request->Invoice_main ?? null,
                'partyType' => $request->input('partyType') ?? null,
                'customer_id' => $request->customer ?? null,
                'sub_customer' => $request->customerType ?? null,
                'filer_type' => $request->filerType ?? null,
                'address' => $request->address ?? null,
                'tel' => $request->tel ?? null,
                'remarks' => $request->remarks ?? null,
                'sub_total1' => (float) str_replace(',', '', $request->subTotal1 ?? 0),
                'sub_total2' => (float) str_replace(',', '', $request->subTotal2 ?? 0),
                'discount_percent' => $discPercent,
                'discount_amount' => $discAmount,
                'order_discount_mode' => $orderDiscMode,
                'previous_balance' => (float) str_replace(',', '', $request->previousBalance ?? 0),
                'total_balance' => (float) str_replace(',', '', $request->totalBalance ?? 0),
                'receipt1' => (float) str_replace(',', '', $request->receipt1 ?? 0),
                'receipt2' => (float) str_replace(',', '', $request->receipt2 ?? 0),
                'final_balance1' => (float) str_replace(',', '', $request->finalBalance1 ?? 0),
                'final_balance2' => (float) str_replace(',', '', $request->finalBalance2 ?? 0),
                'weight' => $request->weight ?? null,
                'entry_date' => $request->entry_date,
                'entry_time' => $request->entry_time,
            ]);

            foreach ($request->warehouse_name ?? [] as $i => $warehouse_id) {
                $productId = $request->input("product_id.$i");
                $saleQty = (float) str_replace(',', '', $request->input("sales-qty.$i", 0));

                if (($warehouse_id === null || $warehouse_id === '') || empty($productId) || $saleQty <= 0) {
                    continue;
                }

                // Security Gate: Shop Stock
                if ($warehouse_id == 0 && !auth()->user()->canAccessShop()) {
                    return back()->with('error', 'Unauthorized access to Shop Stock.');
                }

                // Security Gate: Warehouse Isolation
                if ($warehouse_id != 0 && !\App\Models\Warehouse::where('id', $warehouse_id)->exists()) {
                    return back()->with('error', 'Unauthorized access to Warehouse.');
                }

                $saleQty = (float) str_replace(',', '', $request->input("sales-qty.$i", 0));

                // Stock Logic: − Credit from selected warehouse
                app(StockService::class)->subtract((int) $productId, $warehouse_id, $saleQty, false);

                SaleItem::create([
                    'sale_id' => $sale->id,
                    'warehouse_id' => $warehouse_id,
                    'product_id' => $productId,
                    'stock' => (float) str_replace(',', '', $request->input("stock.$i", 0)),
                    'price_level' => (float) str_replace(',', '', $request->input("price.$i", 0)),
                    'sales_price' => (float) str_replace(',', '', $request->input("sales-price.$i", 0)),
                    'sales_qty' => $saleQty,
                    'retail_price' => (float) str_replace(',', '', $request->input("retail-price.$i", 0)),
                    'sales_rate' => (float) str_replace(',', '', $request->input("sales-rate.$i", 0)),
                    'discount_percent' => (float) str_replace(',', '', $request->input("discount-percent.$i", 0)),
                    'discount_amount' => (float) str_replace(',', '', $request->input("discount-amount.$i", 0)),
                    'amount' => (float) str_replace(',', '', $request->input("sales-amount.$i", 0)),
                ]);
            }

            return back()->with('success', 'Sale saved successfully!');
        });
    }

    /* -------- AJAX: Save as booking (no stock minus) -------- */
    public function ajaxSave(Request $request)
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'partyType'    => 'required',
            'customer'     => 'required',
            'product_id'   => 'required|array|min:1',
            'sales-qty'    => 'required|array',
            'sales-qty.*'  => 'required|numeric|min:0.001',
        ], [
            'partyType.required'   => 'Please select party type.',
            'customer.required'    => 'Please select a customer.',
            'product_id.required'  => 'Add at least one item.',
            'sales-qty.*.required' => 'Qty required.',
            'sales-qty.*.min'      => 'Qty > 0.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok'     => false, 
                'errors' => $validator->errors(),
                'msg'    => 'Validation failed. Please check the fields.'
            ], 422);
        }

        return DB::transaction(function () use ($request) {
            $attempts = 0;
            $maxAttempts = 5;

            $bookingId = $request->input('booking_id');
            if ($bookingId) {
                $booking = Productbooking::findOrFail($bookingId);
                ProductBookingItem::where('booking_id', $booking->id)->delete();
            } else {
                // NEW booking path -> must ensure invoice_no unique
                do {
                    $attempts++;
                    $invoiceNo = Sale::generateInvoiceNo();

                    $booking = new Productbooking();
                    $booking->invoice_no = $invoiceNo;
                    try {
                        $booking->save(); // temporary save to get ID and lock invoice_no
                        break;
                    } catch (\Exception $ex) {
                        if ($attempts >= $maxAttempts) throw $ex;
                        continue;
                    }
                } while ($attempts < $maxAttempts);
            }

            // Common field updates
            $booking->manual_invoice = $request->Invoice_main;
            $booking->party_type     = $request->input('partyType');
            $booking->customer_id    = $request->customer;
            $booking->sub_customer   = $request->customerType;
            $booking->filer_type     = $request->filerType;
            $booking->address        = $request->address;
            $booking->tel            = $request->tel;
            $booking->remarks        = $request->remarks;
            $booking->sub_total1     = (float) str_replace(',', '', $request->subTotal1 ?? 0);
            $booking->sub_total2     = (float) str_replace(',', '', $request->subTotal2 ?? 0);
            $booking->discount_percent = (float) str_replace(',', '', $request->discountPercent ?? 0);
            $booking->discount_amount  = (float) str_replace(',', '', $request->discountAmount ?? 0);
            $orderDiscMode = $request->input('order_discount_mode', 'percent');
            if ($booking->discount_amount > 0 && $booking->discount_percent <= 0) {
                $orderDiscMode = 'amount';
            } elseif ($booking->discount_percent > 0 && $booking->discount_amount <= 0) {
                $orderDiscMode = 'percent';
            }
            $booking->order_discount_mode = $orderDiscMode;
            $booking->discount_head  = $request->discount_head;
            $booking->discount_account_id = $request->discount_account_id;
            $booking->previous_balance = (float) str_replace(',', '', $request->previousBalance ?? 0);
            $booking->total_balance    = (float) str_replace(',', '', $request->totalBalance ?? 0);
            
            // Sum up all receipt amounts and also save the details
            $receiptHeads = $request->input('receipt_head_id', []);
            $receiptAccounts = $request->input('receipt_account_id', []);
            $receiptNarrations = $request->input('receipt_narration', []);
            $rawReceiptAmountsArr = $request->input('receipt_amount', []);
            $receiptAmountsArr = array_map(function($val) { return (float) str_replace(',', '', (string)$val); }, $rawReceiptAmountsArr);
            
            $totalReceipts = array_sum($receiptAmountsArr);
            
            $booking->receipt1 = $totalReceipts;
            $booking->receipt2 = 0;
            $booking->receipt_heads = json_encode($receiptHeads);
            $booking->receipt_accounts = json_encode($receiptAccounts);
            $booking->receipt_narrations = json_encode($receiptNarrations);
            $booking->receipt_amounts_json = json_encode($receiptAmountsArr);

            $booking->final_balance1 = (float) str_replace(',', '', $request->finalBalance1 ?? 0);
            $booking->final_balance2 = (float) str_replace(',', '', $request->finalBalance2 ?? 0);
            $booking->weight         = $request->weight;
            $booking->entry_date     = $request->entry_date;
            $booking->entry_time     = $request->entry_time;

            $productIds = $request->input('product_id', []);
            $warehouseIds = $request->input('warehouse_name', []);
            $stocks = $request->input('stock', []);
            $salesPrices = $request->input('sales-price', []);
            $salesQtys = $request->input('sales-qty', []);
            $retailPrices = $request->input('retail-price', []);
            $salesRates = $request->input('sales-rate', []);
            $discPercents = $request->input('discount-percent', []);
            $discAmounts = $request->input('discount-amount', []);
            $amounts = $request->input('sales-amount', []);

            $totalQty = 0;
            // Use warehouse_name as the primary loop key since it's now always present
            foreach ($warehouseIds as $i => $warehouse_id) {
                $productId = $productIds[$i] ?? null;
                $qty = (float) str_replace(',', '', $salesQtys[$i] ?? 0);

                if (($warehouse_id === null || $warehouse_id === '') || empty($productId) || $qty <= 0) {
                    continue;
                }

                // Security Gate: Shop Stock
                if ($warehouse_id == 0 && !auth()->user()->canAccessShop()) {
                    return response()->json(['ok' => false, 'msg' => 'Unauthorized access to Shop Stock.'], 403);
                }

                // Security Gate: Warehouse Isolation
                if ($warehouse_id != 0 && !\App\Models\Warehouse::where('id', $warehouse_id)->exists()) {
                    return response()->json(['ok' => false, 'msg' => 'Unauthorized access to Warehouse.'], 403);
                }

                $totalQty += $qty;

                $inputSalesPrice = (float) str_replace(',', '', $salesPrices[$i] ?? 0);
                $productDefaultPrice = \App\Models\Product::find($productId)->latestPrice->sale_net_amount ?? 0;
                $salesPriceToSave = $inputSalesPrice > 0 ? $inputSalesPrice : $productDefaultPrice;

                ProductBookingItem::create([
                    'booking_id' => $booking->id,
                    'warehouse_id' => $warehouse_id,
                    'product_id' => $productId,
                    'stock' => (float) str_replace(',', '', $stocks[$i] ?? 0),
                    'sales_price' => $salesPriceToSave,
                    'sales_qty' => $qty,
                    'retail_price' => (float) str_replace(',', '', $retailPrices[$i] ?? 0),
                    'sales_rate' => (float) str_replace(',', '', $salesRates[$i] ?? 0),
                    'discount_percent' => (float) str_replace(',', '', $discPercents[$i] ?? 0),
                    'discount_amount' => (float) str_replace(',', '', $discAmounts[$i] ?? 0),
                    'amount' => (float) str_replace(',', '', $amounts[$i] ?? 0),
                ]);
            }

            $booking->quantity = $totalQty;
            $booking->is_sale_order = $request->has('is_sale_order') ? 1 : 0;
            $booking->save();

            return response()->json(['ok' => true, 'booking_id' => $booking->id, 'invoice_no' => $booking->invoice_no]);
        });
    }

    /* -------- AJAX: Post booking -> Sale (stock minus) -------- */
    public function ajaxPost(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $bookingId = $request->input('booking_id');

            if ($bookingId) {
                $booking = Productbooking::with('items')->findOrFail($bookingId);

                $invNo = $booking->invoice_no;
                if (Sale::where('invoice_no', $invNo)->exists()) {
                    $invNo = Sale::generateInvoiceNo();
                }

                $saleOrderMode = $booking->order_discount_mode ?? 'percent';
                if ((float)$booking->discount_amount > 0 && (float)$booking->discount_percent <= 0) {
                    $saleOrderMode = 'amount';
                } elseif ((float)$booking->discount_percent > 0 && (float)$booking->discount_amount <= 0) {
                    $saleOrderMode = 'percent';
                }

                $sale = Sale::create([
                    'invoice_no' => $invNo,
                    'is_sale_order' => $booking->is_sale_order,
                    'manual_invoice' => $booking->manual_invoice,
                    'partyType' => $booking->party_type,
                    'customer_id' => $booking->customer_id,
                    'sub_customer' => $booking->sub_customer,
                    'filer_type' => $booking->filer_type,
                    'address' => $booking->address,
                    'tel' => $booking->tel,
                    'remarks' => $booking->remarks,
                    'sub_total1' => $booking->sub_total1,
                    'sub_total2' => $booking->sub_total2,
                    'discount_percent' => $booking->discount_percent,
                    'discount_amount' => $booking->discount_amount,
                    'order_discount_mode' => $saleOrderMode,
                    'discount_head' => $booking->discount_head,
                    'discount_account_id' => $booking->discount_account_id,
                    'previous_balance' => $booking->previous_balance,
                    'total_balance' => $booking->total_balance,
                    'receipt1' => $booking->receipt1,
                    'receipt2' => $booking->receipt2,
                    'receipt_heads' => $booking->receipt_heads,
                    'receipt_accounts' => $booking->receipt_accounts,
                    'receipt_narrations' => $booking->receipt_narrations,
                    'receipt_amounts_json' => $booking->receipt_amounts_json,
                    'final_balance1' => $booking->final_balance1,
                    'final_balance2' => $booking->final_balance2,
                    'weight' => $booking->weight,
                    'entry_date' => $booking->entry_date,
                    'entry_time' => $booking->entry_time,
                    'created_by' => $booking->created_by,
                    'user_group_ids' => $booking->user_group_ids,
                ]);

                // If Sale Order, create a Stock Hold Voucher (Prevent Double)
                $holdVoucher = null;
                if ($sale->is_sale_order) {
                    $holdVoucher = \App\Models\StockHoldVoucher::where('sale_id', $sale->id)->first();
                    if (!$holdVoucher) {
                        $firstWh = (int) ($booking->items->first()->warehouse_id ?? 0);
                        $holdVoucher = \App\Models\StockHoldVoucher::create([
                            'sale_id' => $sale->id,
                            'voucher_no' => \App\Models\StockHoldVoucher::generateVoucherNo(),
                            'party_type' => $sale->partyType,
                            'party_id' => $sale->customer_id,
                            'warehouse_id' => $firstWh,
                            'date' => now(),
                            'status' => 'Posted',
                            'remarks' => 'Auto-Hold from Sale Order #' . $sale->invoice_no,
                        ]);
                    } else {
                        // Hold already exists, skip creating items to avoid double
                        $holdVoucher = null; 
                    }
                }

                $holdPosting = app(StockHoldPostingService::class);

                foreach ($booking->items as $it) {
                    if (!$it) continue;
                    
                    $salesQty = (float) data_get($it, 'sales_qty', 0);
                    $salesPrice = (float) data_get($it, 'sales_price', 0);
                    $retail = (float) data_get($it, 'retail_price', 0);
                    $discPct = (float) data_get($it, 'discount_percent', 0);
                    $discAmt = (float) data_get($it, 'discount_amount', 0);
                    $amount = (float) data_get($it, 'amount', 0);

                    // Stock Logic: Skip deduction if is_sale_order (reserve only)
                    if (!$sale->is_sale_order) {
                        app(StockService::class)->subtract(
                            (int) $it->product_id,
                            $it->warehouse_id,
                            $salesQty,
                            false
                        );
                    } elseif ($holdVoucher) {
                        $effectiveQty = $holdPosting->applyHoldEffects(
                            (int) $it->warehouse_id,
                            (int) $it->product_id,
                            $salesQty,
                            $sale->partyType,
                            (int) $sale->customer_id,
                            (int) $holdVoucher->id,
                            true
                        );
                        if ($effectiveQty <= 0) {
                            continue;
                        }
                        \App\Models\StockHold::create([
                            'stock_hold_voucher_id' => $holdVoucher->id,
                            'sale_id' => $sale->id,
                            'party_type' => $sale->partyType,
                            'party_id' => $sale->customer_id,
                            'product_id' => $it->product_id,
                            'warehouse_id' => $it->warehouse_id,
                            'hold_qty' => $effectiveQty,
                            'sale_qty' => $salesQty,
                            'entry_date' => now(),
                            'status' => 0,
                        ]);
                    }

                    $productDefaultPrice = \App\Models\Product::find($it->product_id)->latestPrice->sale_net_amount ?? 0;
                    $salesPriceToSave = $salesPrice > 0 ? $salesPrice : $productDefaultPrice;

                    SaleItem::create([
                        'sale_id' => $sale->id,
                        'warehouse_id' => $it->warehouse_id,
                        'product_id' => $it->product_id,
                        'stock' => (float) data_get($it, 'stock', 0),
                        'price_level' => (float) data_get($it, 'price_level', 0),
                        'sales_price' => $salesPriceToSave,
                        'sales_qty' => $salesQty,
                        'retail_price' => $retail,
                        'sales_rate' => (float) data_get($it, 'sales_rate', 0),
                        'discount_percent' => $discPct,
                        'discount_amount' => $discAmt,
                        'amount' => $amount,
                    ]);
                }

                // --- Ledger & Accounts Update ---
                $this->performPosting($sale);

                // FIX: Delete the booking (draft) after it has been converted to a Sale
                $booking->items()->delete();
                $booking->delete();

                return response()->json([
                    'ok' => true,
                    'sale_id' => $sale->id,
                    'invoice_url' => route('sale.invoice', $sale->id),
                    'dc_url' => route('sale.dc', $sale->id),
                ]);
            }

            // Direct form -> sale (rare path)
            $request->merge(['booking' => false]);
            $this->store($request);
            $sale = Sale::latest('id')->first();
            if ($sale) {
                $this->performPosting($sale);
            }

            return response()->json([
                'ok' => true,
                'sale_id' => $sale->id,
                'invoice_url' => route('sale.invoice', $sale->id),
                'dc_url' => route('sale.dc', $sale->id),
            ]);
        });
    }

    /* -------- Post booking -> Sale (from list) -------- */
    public function post($id)
    {
        return DB::transaction(function () use ($id) {
            $booking = Productbooking::with('items')->findOrFail($id);
            
            $invNo = $booking->invoice_no;
            if (Sale::where('invoice_no', $invNo)->exists()) {
                $invNo = Sale::generateInvoiceNo();
            }

            $saleOrderMode = $booking->order_discount_mode ?? 'percent';
            if ((float)$booking->discount_amount > 0 && (float)$booking->discount_percent <= 0) {
                $saleOrderMode = 'amount';
            } elseif ((float)$booking->discount_percent > 0 && (float)$booking->discount_amount <= 0) {
                $saleOrderMode = 'percent';
            }

            $sale = Sale::create([
                'invoice_no' => $invNo,
                'is_sale_order' => $booking->is_sale_order,
                'manual_invoice' => $booking->manual_invoice,
                'partyType' => $booking->party_type,
                'customer_id' => $booking->customer_id,
                'sub_customer' => $booking->sub_customer,
                'filer_type' => $booking->filer_type,
                'address' => $booking->address,
                'tel' => $booking->tel,
                'remarks' => $booking->remarks,
                'sub_total1' => $booking->sub_total1,
                'sub_total2' => $booking->sub_total2,
                'discount_percent' => $booking->discount_percent,
                'discount_amount' => $booking->discount_amount,
                'order_discount_mode' => $saleOrderMode,
                'discount_head' => $booking->discount_head,
                'discount_account_id' => $booking->discount_account_id,
                'previous_balance' => $booking->previous_balance,
                'total_balance' => $booking->total_balance,
                'receipt1' => $booking->receipt1,
                'receipt2' => $booking->receipt2,
                'receipt_heads' => $booking->receipt_heads,
                'receipt_accounts' => $booking->receipt_accounts,
                'receipt_narrations' => $booking->receipt_narrations,
                'receipt_amounts_json' => $booking->receipt_amounts_json,
                'final_balance1' => $booking->final_balance1,
                'final_balance2' => $booking->final_balance2,
                'weight' => $booking->weight,
                'entry_date' => $booking->entry_date,
                'entry_time' => $booking->entry_time,
                'created_by' => $booking->created_by,
                'user_group_ids' => $booking->user_group_ids,
            ]);

            // If Sale Order, create a Stock Hold Voucher (Prevent Double)
            $holdVoucher = null;
            if ($sale->is_sale_order) {
                $holdVoucher = \App\Models\StockHoldVoucher::where('sale_id', $sale->id)->first();
                if (!$holdVoucher) {
                    $firstWh = (int) ($booking->items->first()->warehouse_id ?? 0);
                    $holdVoucher = \App\Models\StockHoldVoucher::create([
                        'sale_id' => $sale->id,
                        'voucher_no' => \App\Models\StockHoldVoucher::generateVoucherNo(),
                        'party_type' => $sale->partyType,
                        'party_id' => $sale->customer_id,
                        'warehouse_id' => $firstWh,
                        'date' => now(),
                        'status' => 'Posted',
                        'remarks' => 'Auto-Hold from Sale Order #' . $sale->invoice_no,
                    ]);
                } else {
                    $holdVoucher = null; // Already exists
                }
            }

            $holdPosting = app(StockHoldPostingService::class);

            foreach ($booking->items as $it) {
                $salesQty = (float)($it->sales_qty ?? 0);
                
                // Stock Logic: Skip deduction if is_sale_order (reserve only)
                if (!$sale->is_sale_order) {
                    app(StockService::class)->subtract(
                        (int) $it->product_id,
                        $it->warehouse_id,
                        $salesQty,
                        false
                    );
                } elseif ($holdVoucher) {
                    $effectiveQty = $holdPosting->applyHoldEffects(
                        (int) $it->warehouse_id,
                        (int) $it->product_id,
                        $salesQty,
                        $sale->partyType,
                        (int) $sale->customer_id,
                        (int) $holdVoucher->id,
                        true
                    );
                    if ($effectiveQty <= 0) {
                        continue;
                    }
                    \App\Models\StockHold::create([
                        'stock_hold_voucher_id' => $holdVoucher->id,
                        'sale_id' => $sale->id,
                        'party_type' => $sale->partyType,
                        'party_id' => $sale->customer_id,
                        'product_id' => $it->product_id,
                        'warehouse_id' => $it->warehouse_id,
                        'hold_qty' => $effectiveQty,
                        'sale_qty' => $salesQty,
                        'entry_date' => now(),
                        'status' => 0,
                    ]);
                }

                SaleItem::create([
                    'sale_id' => $sale->id,
                    'warehouse_id' => $it->warehouse_id,
                    'product_id' => $it->product_id,
                    'stock' => (float)($it->stock ?? 0),
                    'price_level' => (float)($it->price_level ?? 0),
                    'sales_price' => (float)($it->sales_price ?? 0),
                    'sales_qty' => $salesQty,
                    'retail_price' => (float)($it->retail_price ?? 0),
                    'sales_rate' => (float)($it->sales_rate ?? 0),
                    'discount_percent' => (float)($it->discount_percent ?? 0),
                    'discount_amount' => (float)($it->discount_amount ?? 0),
                    'amount' => (float)($it->amount ?? 0),
                ]);
            }

            // --- Ledger & Accounts Update ---
            $this->performPosting($sale);

            $booking->items()->delete();
            $booking->delete();

            return redirect()->route('sale.index')->with('success', 'Sale posted successfully.');
        });
    }

    /* -------- Delete Unposted Booking -------- */
    public function destroy($id)
    {
        $booking = Productbooking::findOrFail($id);
        $booking->items()->delete();
        $booking->delete();
        return redirect()->route('sale.index')->with('success', 'Booking deleted successfully.');
    }

    /* -------- Prints -------- */
    public function invoice($id)
    {
        if ($id instanceof Sale) {
            $sale = $id;
        } else {
            $sale = Sale::with(['items.product.brandRelation', 'items.warehouse', 'customer', 'vendor'])->find($id);
            if (!$sale) {
                $sale = Productbooking::with(['items.product.brandRelation', 'items.warehouse', 'customer', 'vendor'])->findOrFail($id);
            }
        }
        $sale->loadMissing(['items.product.brandRelation', 'items.warehouse', 'customer', 'vendor']);

        return view('admin_panel.sale.prints.invoice', compact('sale'));
    }
    public function print2($id)
    {
        if ($id instanceof Sale) {
            $sale = $id;
        } else {
            $sale = Sale::with(['items.product.brandRelation', 'items.warehouse', 'customer', 'vendor'])->find($id);
            if (!$sale) {
                $sale = Productbooking::with(['items.product.brandRelation', 'items.warehouse', 'customer', 'vendor'])->findOrFail($id);
            }
        }
        $sale->loadMissing(['items.product.brandRelation', 'items.warehouse', 'customer', 'vendor']);

        return view('admin_panel.sale.prints.print2', compact('sale'));
    }
    public function dc($id)
    {
        if ($id instanceof Sale) {
            $sale = $id;
        } else {
            $sale = Sale::with(['items.product.brandRelation', 'items.warehouse', 'customer', 'vendor'])->find($id);
            if (!$sale) {
                $sale = Productbooking::with(['items.product.brandRelation', 'items.warehouse', 'customer', 'vendor'])->findOrFail($id);
            }
        }
        $sale->loadMissing(['items.product.brandRelation', 'items.warehouse', 'customer', 'vendor']);

        return view('admin_panel.sale.prints.dc', compact('sale'));
    }

    public function bookingPrint($id)
    {
        return $this->invoice($id);
    }
    public function bookingPrint2($id)
    {
        return $this->print2($id);
    }
    public function bookingDc($id)
    {
        return $this->dc($id);
    }

    /* -------- Support APIs -------- */
    public function getProductsByWarehouse($warehouseId)
    {
        // JSON: [{id, name}]
        $rows = WarehouseStock::with('product:id,name')->where('warehouse_id', $warehouseId)->get()->map(fn($ws) => ['id' => $ws->product_id, 'name' => optional($ws->product)->name ?? '']);

        if ($rows->isEmpty()) {
            $rows = Product::select('id', 'name')->when(\Schema::hasColumn('products', 'status'), fn($q) => $q->where('status', 1))->orderBy('name')->get();
        }
        return response()->json($rows->values());
    }

    // Get ALL products for sale (not filtered by warehouse)
    public function getAllSaleProducts()
    {
        $products = Product::select('id', 'name')
            ->when(\Schema::hasColumn('products', 'status'), fn($q) => $q->where('status', 1))
            ->orderBy('name')
            ->get();
        
        return response()->json($products->values());
    }

    // public function getStock($productId)
    // {
    //     $product = Product::with('latestPrice')->find($productId);
    //     if (!$product) return response()->json(['error'=>'Product not found'],404);

    //     $price = optional($product->prices->first())->sale_retail_price ?? 0;
    //     return response()->json([
    //         'stock'=> (float)($product->stock ?? 0),
    //         'price'=> (float)$price,
    //     ]);
    // }

    public function getStock(Request $request, $productId)
    {
        $product = Product::with('latestPrice')->find($productId);
        if (!$product) {
            return response()->json(['error' => 'Product not found'], 404);
        }

        $warehouseId = $request->get('warehouse_id', 0);
        $stock = 0;

        if ($warehouseId == 0) {
            $stock = $product->stock;
        } else {
            $ws = WarehouseStock::where('warehouse_id', $warehouseId)
                ->where('product_id', $productId)
                ->first();
            $stock = $ws ? $ws->quantity : 0;
        }

        // Fetch the latest price record
        $price = $product->latestPrice;

        return response()->json([
            'stock' => (float) ($stock ?? 0),
            'sales_price' => (float) ($price->sale_net_amount ?? 0),
            'retail_price' => (float) ($price->sale_retail_price ?? 0),
            'purchase_price' => (float) ($price->purchase_net_amount ?? 0),
            'purchase_net_amount' => (float) ($price->purchase_net_amount ?? 0),
            'purchase_retail_price' => (float) ($price->purchase_retail_price ?? ($price->sale_retail_price ?? 0)),
        ]);
    }
    // SaleController.php
    public function filterCustomers(Request $request)
    {
        // Default type is 'customer', if not provided
        $type = $request->query('type', 'customer');
        $isAdmin = \Illuminate\Support\Facades\Auth::user()->roles->pluck('name')->contains('Admin') || \Illuminate\Support\Facades\Auth::id() == 1;
        $userId = \Illuminate\Support\Facades\Auth::id();
        $userGroupIds = \Illuminate\Support\Facades\Auth::user()->userGroups()->pluck('user_groups.id')->toArray();

        // Check if the type is 'vendor'
        if ($type === 'vendor') {
            $query = Vendor::query();
            if (!$isAdmin) {
                $query->where(function($q) use ($userId, $userGroupIds) {
                    if (empty($userGroupIds)) {
                        $q->where('created_by', $userId);
                    } else {
                        $q->where(function($sub) use ($userGroupIds) {
                            foreach ($userGroupIds as $groupId) {
                                $sub->orWhereJsonContains('user_group_ids', (string)$groupId);
                                $sub->orWhereJsonContains('user_group_ids', (int)$groupId);
                            }
                        });
                    }
                });
            }
            $rows = $query->orderBy('name')->get(['id', 'name', 'phone']); 

            return response()->json(
                $rows->map(
                    fn($v) => [
                        'id' => $v->id,
                        'text' => $v->name . ($v->phone ? ' (' . $v->phone . ')' : ''), 
                        'customer_id' => $v->id,
                    ],
                ),
            );
        }

        // Check if the type is 'walking'
        if ($type === 'walking') {
            $query = Customer::where('customer_type', 'Walking Customer');
            if (!$isAdmin) {
                $query->where(function($q) use ($userId, $userGroupIds) {
                    if (empty($userGroupIds)) {
                        $q->where('created_by', $userId);
                    } else {
                        $q->where(function($sub) use ($userGroupIds) {
                            foreach ($userGroupIds as $groupId) {
                                $sub->orWhereJsonContains('user_group_ids', (string)$groupId);
                                $sub->orWhereJsonContains('user_group_ids', (int)$groupId);
                            }
                        });
                    }
                });
            }
            $rows = $query->orderBy('customer_name')->get(['id', 'customer_id', 'customer_name']);
            return response()->json(
                $rows->map(
                    fn($c) => [
                        'id' => $c->id,
                        'text' => $c->customer_name,
                        'customer_id' => $c->customer_id,
                    ],
                ),
            );
        }

        // Default: Fetch customers for 'customer' type
        $query = Customer::where('customer_type', 'Main Customer');
        if (!$isAdmin) {
            $query->where(function($q) use ($userId, $userGroupIds) {
                if (empty($userGroupIds)) {
                    $q->where('created_by', $userId);
                } else {
                    $q->where(function($sub) use ($userGroupIds) {
                        foreach ($userGroupIds as $groupId) {
                            $sub->orWhereJsonContains('user_group_ids', (string)$groupId);
                            $sub->orWhereJsonContains('user_group_ids', (int)$groupId);
                        }
                    });
                }
            });
        }
        $rows = $query->orderBy('customer_name')->get(['id', 'customer_id', 'customer_name']);

        return response()->json(
            $rows->map(
                fn($c) => [
                    'id' => $c->id,
                    'text' => $c->customer_name,
                    'customer_id' => $c->customer_id,
                ],
            ),
        );
    }

    public function getCustomerData($id, Request $request)
    {
        $type = strtolower($request->query('type', 'customer'));
        $ledger = app(PartyLedgerService::class);

        if ($type === 'vendor') {
            $v = Vendor::find($id);
            if (!$v) {
                return response()->json(['error' => 'Vendor not found'], 404);
            }

            return response()->json([
                'address' => $v->address,
                'mobile' => $v->phone,
                'remarks' => '',
                'previous_balance' => $ledger->latestClosing('vendor', (int) $id),
            ]);
        }

        $c = Customer::find($id);
        if (!$c) {
            return response()->json(['error' => 'Customer not found'], 404);
        }

        return response()->json([
            'filer_type' => $c->filer_type,
            'customer_type' => $c->customer_type,
            'address' => $c->address,
            'mobile' => $c->mobile,
            'remarks' => $c->remarks ?? '',
            'previous_balance' => $ledger->latestClosing($type, (int) $id),
        ]);
    }

    public function getVendorData($id)
    {
        $vendor = Vendor::find($id);
        if (!$vendor) {
            return response()->json(['error' => 'Vendor not found'], 404);
        }

        return response()->json([
            'address' => $vendor->address,
            'mobile' => $vendor->phone,
            'remarks' => '',
            'previous_balance' => app(PartyLedgerService::class)->latestClosing('vendor', (int) $id),
        ]);
    }

    // OPTIONAL: delete selected customer via AJAX
    public function deleteCustomer(Customer $customer)
    {
        // yahan authorization lagana better hai (Policy/Gate)
        $customer->delete();
        return response()->json(['ok' => true]);
    }

    public function getAccountList(Request $request)
    {
        // Get all accounts with 'cashbank' scope (assuming you filter by this scope)
        $accounts = Account::get(['id', 'title']);

        return response()->json($accounts);
    }


    public function create_stock_hold()
    {
        $Vendor = Vendor::get();
        $Warehouses = Warehouse::get();
        $AccountHeads = AccountHead::get();
        $customers = Customer::all();

        return view('admin_panel.stock_hold.create_stock_hold', compact('Warehouses', 'customers'));
    }


    public function search(Request $request)
    {
        $q = $request->get('q', '');
        $rows = \App\Models\Product::query()
            ->select('id', 'name', 'stock')
            ->where('name', 'like', "%{$q}%")
            ->limit(20)
            ->get()
            ->map(function ($p) {
                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'stock' => $p->stock ?? 0,
                ];
            });

        return response()->json($rows);
    }



    // Return list of parties depending on type (vendor/customer/walkin)
    public function partyList(Request $request)
    {
        $type = strtolower($request->query('type', 'customer'));

        if ($type === 'vendor') {
            $rows = \App\Models\Vendor::orderBy('name')->get();
            return response()->json(
                $rows->map(fn($v) => [
                    'id' => $v->id,
                    'text' => $v->id . ' - ' . $v->name
                ])->values()
            );
        }

        if ($type === 'walkin' || $type === 'walking') {
            $rows = \App\Models\Customer::where('customer_type', 'Walking Customer')
                ->orderBy('customer_name')
                ->get()
                ->map(fn($c) => ['id' => $c->id, 'text' => $c->customer_id . ' - ' . $c->customer_name]);
            return response()->json($rows);
        }

        // default customers
        $rows = \App\Models\Customer::where('customer_type', 'Main Customer')
            ->orderBy('customer_name')
            ->get()
            ->map(fn($c) => ['id' => $c->id, 'text' => $c->customer_id . ' - ' . $c->customer_name]);
        return response()->json($rows);
    }

    // Given a party id + type, return list of invoices (productbookings) for that party
    public function partyInvoices($id, Request $request)
    {
        $type = strtolower($request->query('type', 'customer')); // vendor/customer/walkin

        // party stored in productbookings as customer_id and party_type
        $invoices = Productbooking::where('party_type', $type)
            ->where('customer_id', $id)
            ->orderBy('id', 'desc')
            ->get(['id', 'invoice_no']);

        // map to {id, text}
        $list = $invoices->map(fn($r) => ['id' => $r->id, 'text' => $r->invoice_no])->values();

        return response()->json($list);
    }

    // Return items for a productbooking (invoice)
    public function invoiceItems($id)
    {
        $items = ProductBookingItem::where('booking_id', $id)
            ->with('product:id,name')
            ->get()
            ->map(function ($it) use ($id) {
                return [
                    'item_id' => $it->id,                  // unique booking item id (not product_id)
                    'product_id' => $it->product_id,
                    'warehouse_id' => $it->warehouse_id ?? null,
                    'item_name' => optional($it->product)->name ?: ($it->item_name ?? 'Unknown'),
                    'sales_qty' => (float) ($it->sales_qty ?? $it->quantity ?? 0),
                    'hold_qty' => (float) ($it->hold_qty ?? 0), // if you store previous holds
                    'sale_id' => $id,                       // include sale/invoice id
                ];
            });

        return response()->json($items);
    }

    private function performPosting(Sale $sale)
    {
        $partyId = $sale->customer_id;
        $pType = strtolower($sale->partyType ?? 'customer');

        // sub_total2 is Total Sale Amount after row discounts but before order discount
        $itemsSum = (float) $sale->items()->sum('amount');
        if (((float)($sale->sub_total2 ?? 0) <= 0 || (float)($sale->total_balance ?? 0) == 0) && $itemsSum > 0) {
            $sale->sub_total1 = $itemsSum;
            $sale->sub_total2 = $itemsSum;
            $sale->total_balance = $itemsSum;
            $sale->final_balance1 = $itemsSum;
            $sale->final_balance2 = $itemsSum;
            $sale->save();
        }
        $saleAmount = ((float)($sale->sub_total2 ?? 0) > 0) ? (float)$sale->sub_total2 : $itemsSum;
        $orderDiscount = (float)($sale->discount_amount ?? 0);
        $receiptAmount = (float)($sale->receipt1 + $sale->receipt2);

        $date = $sale->entry_date ?? now()->format('Y-m-d');
        $invoiceNo = $sale->invoice_no;

        app(PartyLedgerService::class)->postSale(
            $pType,
            (int) $partyId,
            $saleAmount,
            $orderDiscount + $receiptAmount,
            $date,
            $invoiceNo
        );

        // 3. Create Vouchers for documentation
        if ($orderDiscount > 0 && $sale->discount_account_id) {
            $discountAccount = \App\Models\Account::find($sale->discount_account_id);
            if ($discountAccount) {
                // Sale Discount is an expense. Debit increases expense.
                $discountAccount->current_balance = ($discountAccount->current_balance ?? 0) + $orderDiscount;
                $discountAccount->save();

                \App\Models\JournalVoucher::create([
                    'jvid' => 'SJ-DISC-' . $invoiceNo,
                    'entry_date' => $date,
                    'status' => 'posted',
                    'total_debit' => $orderDiscount,
                    'total_credit' => $orderDiscount,
                    'party_type' => json_encode([(string)$discountAccount->head_id, $pType]),
                    'party_id' => json_encode([$discountAccount->id, $partyId]),
                    'debit' => json_encode([$orderDiscount, 0]), // Self Account (Dr)
                    'credit' => json_encode([0, $orderDiscount]), // Party Account (Cr)
                    'remarks' => 'Sale Discount: ' . ($discountAccount->title ?? 'Discount'),
                ]);
            }
        } elseif ($orderDiscount > 0) {
            Voucher::create([
                'voucher_type'  => 'Discount voucher',
                'date'          => $date,
                'sales_officer' => auth()->user()->name,
                'type'          => 'Credit',
                'person'        => $partyId,
                'sub_head'      => 'Sale Discount',
                'narration'     => 'Discount on Sale: ' . $invoiceNo,
                'amount'        => $orderDiscount,
                'status'        => 'posted'
            ]);
        }

        $this->syncSaleReceiptVoucher($sale);
    }

    /**
     * Create, update, or remove the auto-generated ReceiptsVoucher for a Sale
     * and keep cash/bank Account balances in sync.
     */
    private function syncSaleReceiptVoucher(Sale $sale): void
    {
        $partyId = $sale->customer_id;
        $pType = strtolower($sale->partyType ?? 'customer');
        $date = $sale->entry_date ?? now()->format('Y-m-d');
        $invoiceNo = $sale->invoice_no;
        $receiptAmount = (float)($sale->receipt1 + $sale->receipt2);

        $receiptHeads = json_decode($sale->receipt_heads, true);
        $receiptAccounts = json_decode($sale->receipt_accounts, true);
        $receiptNarrations = json_decode($sale->receipt_narrations, true);
        $rawReceiptAmounts = json_decode($sale->receipt_amounts_json, true);

        $cleanReceiptAmounts = [];
        if (is_array($rawReceiptAmounts)) {
            foreach ($rawReceiptAmounts as $ramt) {
                $cleanReceiptAmounts[] = (float) str_replace(',', '', (string)$ramt);
            }
        }
        $cleanTotalReceipts = (float) str_replace(',', '', (string)$receiptAmount);

        $existingRv = ReceiptsVoucher::where('remarks', 'Auto-generated from Sale: ' . $invoiceNo)->first();

        if ($existingRv) {
            $oldAccounts = json_decode($existingRv->row_account_id, true) ?? [];
            $oldAmounts = json_decode($existingRv->amount, true) ?? [];
            if (is_array($oldAccounts)) {
                foreach ($oldAccounts as $idx => $accId) {
                    $oldAmt = (float) str_replace(',', '', (string)($oldAmounts[$idx] ?? 0));
                    if ($oldAmt > 0 && $accId) {
                        $acc = Account::find($accId);
                        if ($acc) {
                            $acc->current_balance = ($acc->current_balance ?? 0) - $oldAmt;
                            $acc->save();
                        }
                    }
                }
            }

            if ($receiptAmount <= 0) {
                $existingRv->delete();
                return;
            }

            $existingRv->update([
                'receipt_date' => $date,
                'entry_date' => $date,
                'entry_time' => $sale->entry_time ?? now()->format('H:i'),
                'type' => $pType,
                'party_id' => $partyId,
                'tel' => $sale->tel,
                'narration_id' => json_encode($receiptNarrations),
                'row_account_head' => json_encode($receiptHeads),
                'row_account_id' => json_encode($receiptAccounts),
                'amount' => json_encode($cleanReceiptAmounts),
                'total_amount' => $cleanTotalReceipts,
                'status' => 'posted',
            ]);
        } elseif ($receiptAmount > 0) {
            ReceiptsVoucher::create([
                'rvid' => ReceiptsVoucher::generateInvoiceNo(),
                'receipt_date' => $date,
                'entry_date' => $date,
                'entry_time' => $sale->entry_time ?? now()->format('H:i'),
                'type' => $pType,
                'party_id' => $partyId,
                'tel' => $sale->tel,
                'remarks' => 'Auto-generated from Sale: ' . $invoiceNo,
                'narration_id' => json_encode($receiptNarrations),
                'row_account_head' => json_encode($receiptHeads),
                'row_account_id' => json_encode($receiptAccounts),
                'amount' => json_encode($cleanReceiptAmounts),
                'total_amount' => $cleanTotalReceipts,
                'status' => 'posted',
            ]);
        }

        if ($receiptAmount > 0 && is_array($receiptAccounts)) {
            foreach ($receiptAccounts as $idx => $accId) {
                $accAmt = (float)($cleanReceiptAmounts[$idx] ?? 0);
                if ($accAmt > 0 && $accId) {
                    $acc = Account::find($accId);
                    if ($acc) {
                        $acc->current_balance = ($acc->current_balance ?? 0) + $accAmt;
                        $acc->save();
                    }
                }
            }
        }
    }
}
