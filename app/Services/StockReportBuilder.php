<?php

namespace App\Services;

use App\Models\ClaimAcceptanceItem;
use App\Models\ClaimCreditNoteItem;
use App\Models\ClaimItemReceiptItem;
use App\Models\Customer;
use App\Models\CustomerClaim;
use App\Models\Product;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturnItem;
use App\Models\SaleItem;
use App\Models\SaleReturnItem;
use App\Models\StockAdjustmentItem;
use App\Models\StockHold;
use App\Models\StockHoldVoucher;
use App\Models\StockRelease;
use App\Models\StockReleaseVoucher;
use App\Models\StockTransferProduct;
use App\Models\StockWastageDetail;
use App\Models\UserGroup;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class StockReportBuilder
{
    private array $filters = [];

    private Collection $movements;

    /** @var array<string, array<string, float>> */
    private array $ledger = [];

    private ?array $resolvedWarehouses = null;

    private ?Collection $filteredProducts = null;

    private const COLS = [
        'pur', 'pur_ret', 'sales', 'sales_ret',
        'clm_rep', 'clm_in', 'clm_out',
        'cla_in', 'cla_out',
        'cli_in', 'cli_out',
        'trf_in', 'trf_out',
        'waste', 'hold', 'release',
    ];

    public function buildLedger(Request $request): array
    {
        $this->filters = $this->extractFilters($request);
        $fromDate = $request->from_date;
        $toDate = $request->to_date;
        $this->movements = collect();

        $this->collectPurchases();
        $this->collectPurchaseReturns();
        $this->collectSales();
        $this->collectSaleReturns();
        $this->collectCustomerClaims();
        $this->collectClaimAcceptances();
        $this->collectClaimItemReceipts();
        $this->collectClaimCreditNotes();
        $this->collectTransfers();
        $this->collectWastage();
        $this->collectHolds();
        $this->collectReleases();
        $this->collectAdjustments();

        $ledgers = [];
        foreach ($this->filteredProductIds() as $productId) {
            foreach ($this->resolvedWarehouseIds() as $warehouseId) {
                $ledger = $this->compileLedger((int) $productId, (int) $warehouseId, $fromDate, $toDate);
                if ($ledger !== null) {
                    $ledgers[] = $ledger;
                }
            }
        }

        return [
            'ledgers' => $ledgers,
            'from_date' => $fromDate,
            'to_date' => $toDate,
        ];
    }

    public function build(Request $request): array
    {
        $this->filters = $this->extractFilters($request);
        $fromDate = $request->from_date;
        $toDate = $request->to_date;
        $this->movements = collect();

        $this->collectPurchases();
        $this->collectPurchaseReturns();
        $this->collectSales();
        $this->collectSaleReturns();
        $this->collectCustomerClaims();
        $this->collectClaimAcceptances();
        $this->collectClaimItemReceipts();
        $this->collectClaimCreditNotes();
        $this->collectTransfers();
        $this->collectWastage();
        $this->collectHolds();
        $this->collectReleases();
        $this->collectAdjustments();

        $this->aggregateLedger();

        $productIds = $this->filteredProductIds();
        $warehouseIds = $this->resolvedWarehouseIds();

        $rows = [];
        foreach ($warehouseIds as $warehouseId) {
            foreach ($productIds as $productId) {
                $row = $this->buildRow((int) $productId, (int) $warehouseId, $fromDate, $toDate);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        $grouped = collect($rows)->groupBy('warehouse_id')->sortKeys();

        return [
            'grouped' => $grouped,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'opening_label' => $fromDate
                ? Carbon::parse($fromDate)->subDay()->format('d-m-y')
                : '',
            'closing_label' => $toDate
                ? Carbon::parse($toDate)->format('d-m-y')
                : '',
            'grand' => $this->sumRows($rows),
        ];
    }

    public function buildMerged(Request $request): array
    {
        $data = $this->build($request);
        $grouped = $data['grouped'];
        
        $selectedWhIds = $request->warehouse ?? [];
        $whNames = [];
        if (!empty($selectedWhIds)) {
            foreach ($selectedWhIds as $wId) {
                if ((string)$wId === '0') {
                    $whNames[] = 'Shop';
                } else {
                    $name = Warehouse::withoutGlobalScopes()->where('id', $wId)->value('warehouse_name');
                    if ($name) $whNames[] = $name;
                }
            }
        }

        $mergedLabel = !empty($whNames) ? implode(' + ', $whNames) : 'Shop + Warehouses (Merged)';

        $itemsMap = [];

        foreach ($grouped as $whId => $rows) {
            foreach ($rows as $row) {
                $pid = $row['product_id'];
                if (!isset($itemsMap[$pid])) {
                    $itemsMap[$pid] = $row;
                    $itemsMap[$pid]['warehouse_id'] = 99999;
                    $itemsMap[$pid]['warehouse_label'] = $mergedLabel;
                } else {
                    $itemsMap[$pid]['opening'] += $row['opening'];
                    $itemsMap[$pid]['closing'] += $row['closing'];
                    foreach (self::COLS as $col) {
                        $itemsMap[$pid][$col] += $row[$col] ?? 0;
                    }
                }
            }
        }

        $mergedGrouped = collect([99999 => collect(array_values($itemsMap))]);

        return array_merge($data, [
            'grouped' => $mergedGrouped,
            'is_merged' => true,
        ]);
    }

    private function extractFilters(Request $request): array
    {
        $this->resolvedWarehouses = null;
        $this->filteredProducts = null;
        $this->ledger = [];
        $this->movements = collect();
        return [
            'user_groups' => $request->user_group ?? [],
            'claim_types' => $request->claim_type ?? [],
            'warehouses' => $request->warehouse ?? [],
            'categories' => $request->category ?? [],
            'subcategories' => $request->subcategory ?? [],
            'brands' => $request->brand ?? [],
            'items' => $request->item ?? [],
            'from_date' => $request->from_date,
            'to_date' => $request->to_date,
            'totalGroups' => UserGroup::count(),
            'totalClaimTypes' => 3,
            'totalWarehouses' => Warehouse::withoutGlobalScopes()->count() + 1,
            'totalCategories' => \App\Models\Category::count(),
            'totalSubcategories' => \App\Models\Subcategory::count(),
            'totalBrands' => \App\Models\Brand::count(),
            'totalProducts' => Product::count(),
        ];
    }

    private function shouldApplyFilter(array $selected, int $total): bool
    {
        return !empty($selected) && ($total === 0 || count($selected) < $total);
    }

    private function key(int $productId, int $warehouseId): string
    {
        return $productId . '|' . $warehouseId;
    }

    private function addMovement(
        int $productId,
        int $warehouseId,
        string $date,
        string $column,
        float $qty,
        float $balanceEffect,
        string $refId = '',
        string $typeCode = '',
        string $partyName = '',
        float $price = 0,
        float $amount = 0,
        int $txnId = 0
    ): void {
        if ($qty == 0.0 && $balanceEffect == 0.0) {
            return;
        }

        if (!$this->productMatchesFilters($productId)) {
            return;
        }

        if (!$this->warehouseMatchesFilter($warehouseId)) {
            return;
        }

        $this->movements->push([
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'date' => $date,
            'column' => $column,
            'qty' => abs($qty),
            'balance_effect' => $balanceEffect,
            'ref_id' => $this->formatLedgerRef($refId !== '' ? $refId : ($txnId > 0 ? (string) $txnId : '')),
            'txn_id' => $txnId,
            'type_code' => $typeCode,
            'party_name' => $partyName,
            'price' => $price,
            'amount' => $amount,
        ]);
    }

    private function applyUserGroupFilter($query): void
    {
        if (!$this->shouldApplyFilter($this->filters['user_groups'], $this->filters['totalGroups'])) {
            return;
        }

        $groups = $this->filters['user_groups'];
        $query->where(function ($sub) use ($groups) {
            foreach ($groups as $gid) {
                $sub->orWhereJsonContains('user_group_ids', (string) $gid)
                    ->orWhereJsonContains('user_group_ids', (int) $gid);
            }
        });
    }

    private function productMatchesFilters(int $productId): bool
    {
        if ($this->filteredProducts === null) {
            $this->filteredProducts = $this->filteredProductIds()->flip();
        }

        return isset($this->filteredProducts[$productId]);
    }

    private function filteredProductIds(): Collection
    {
        $query = Product::query()
            ->orderByRaw('COALESCE(brand_id, 999999) asc')
            ->orderByRaw('COALESCE(sub_category_id, 999999) asc')
            ->orderBy('id', 'asc');

        if ($this->shouldApplyFilter($this->filters['items'], $this->filters['totalProducts'])) {
            $query->whereIn('id', $this->filters['items']);
        }
        if ($this->shouldApplyFilter($this->filters['brands'], $this->filters['totalBrands'])) {
            $query->whereIn('brand_id', $this->filters['brands']);
        }
        if ($this->shouldApplyFilter($this->filters['categories'], $this->filters['totalCategories'])) {
            $query->whereIn('category_id', $this->filters['categories']);
        }
        if ($this->shouldApplyFilter($this->filters['subcategories'], $this->filters['totalSubcategories'])) {
            $query->whereIn('sub_category_id', $this->filters['subcategories']);
        }

        return $query->pluck('id');
    }

    private function warehouseMatchesFilter(int $warehouseId): bool
    {
        $whIds = $this->resolvedWarehouseIds();
        return in_array($warehouseId, $whIds, true);
    }

    private function resolvedWarehouseIds(): array
    {
        if ($this->resolvedWarehouses !== null) {
            return $this->resolvedWarehouses;
        }

        $applyGroup = $this->shouldApplyFilter($this->filters['user_groups'], $this->filters['totalGroups']);
        $applyWh = $this->shouldApplyFilter($this->filters['warehouses'], $this->filters['totalWarehouses']);
        $applyType = $this->shouldApplyFilter($this->filters['claim_types'], $this->filters['totalClaimTypes']);

        if ($applyWh) {
            $candidateIds = array_map('intval', $this->filters['warehouses']);
        } elseif ($applyGroup) {
            $selectedGroups = array_map('intval', $this->filters['user_groups']);
            $candidateIds = [];

            $allowsShop = UserGroup::whereIn('id', $selectedGroups)->where('allow_shop', 1)->exists();
            if ($allowsShop) {
                $candidateIds[] = 0;
            }

            $warehouses = Warehouse::withoutGlobalScopes()->get(['id', 'user_group_ids']);
            foreach ($warehouses as $wh) {
                $whGroups = array_map('intval', (array) ($wh->user_group_ids ?? []));
                if (!empty(array_intersect($selectedGroups, $whGroups))) {
                    $candidateIds[] = (int) $wh->id;
                }
            }
        } else {
            $candidateIds = array_merge([0], Warehouse::withoutGlobalScopes()->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        if (!$applyType) {
            return $this->resolvedWarehouses = $candidateIds;
        }

        $selectedTypes = $this->filters['claim_types'];
        $whTypes = Warehouse::withoutGlobalScopes()->pluck('claim_type', 'id')->all();

        $filtered = [];
        foreach ($candidateIds as $wId) {
            $type = $wId === 0 ? 'none' : ($whTypes[$wId] ?? 'none');
            if (empty($type)) {
                $type = 'none';
            }
            if (in_array($type, $selectedTypes, true)) {
                $filtered[] = $wId;
            }
        }

        return $this->resolvedWarehouses = $filtered;
    }

    private function warehouseLabel(int $warehouseId): string
    {
        if ($warehouseId === 0) {
            return 'Shop';
        }

        static $names = null;
        if ($names === null) {
            $names = Warehouse::withoutGlobalScopes()->pluck('warehouse_name', 'id')->all();
        }

        return $names[$warehouseId] ?? ('WH #' . $warehouseId);
    }

    private function pickDate($model, array $columns): string
    {
        foreach ($columns as $col) {
            $val = data_get($model, $col);
            if (!empty($val)) {
                return Carbon::parse($val)->toDateString();
            }
        }

        return Carbon::parse($model->created_at ?? now())->toDateString();
    }

    private function formatLedgerRef(string $ref): string
    {
        $digits = preg_replace('/[^0-9]/', '', $ref);

        return $digits !== '' ? $digits : $ref;
    }

    private function resolveStockPartyLabel(
        ?string $partyType,
        ?int $partyId,
        $voucher = null,
        ?StockHold $holdLine = null
    ): string {
        $rawType = strtolower((string) ($partyType ?: $voucher?->party_type ?: $holdLine?->party_type ?: ''));
        if (str_contains($rawType, 'customer')) {
            $partyType = 'customer';
        } elseif (str_contains($rawType, 'vendor')) {
            $partyType = 'vendor';
        } elseif (in_array($rawType, ['walkin', 'walking', 'walk-in'], true)) {
            return 'WALK IN CUSTOMER';
        } else {
            $partyType = $rawType;
        }

        $partyId = (int) ($partyId ?: $voucher?->party_id ?: $voucher?->purchasable_id ?: $voucher?->vendor_id ?: $holdLine?->party_id ?: 0);

        if ($partyType === 'customer' && $partyId) {
            $customer = $holdLine?->partyCustomer ?? $voucher?->partyCustomer ?? $voucher?->customer ?? Customer::find($partyId);
            if ($customer) {
                $name = strtoupper($customer->customer_name ?? 'CUSTOMER');
                $code = $customer->customer_id ?? $partyId;
                return $code ? $name . ' (' . $code . ')' : $name;
            }
        }

        if (($partyType === 'vendor' || !$partyType) && $partyId) {
            $vendor = $holdLine?->partyVendor ?? $voucher?->partyVendor ?? $voucher?->vendor ?? Vendor::find($partyId);
            if ($vendor) {
                $name = strtoupper($vendor->name ?? 'VENDOR');
                $code = $vendor->vendor_id ?? $partyId;
                return $code ? $name . ' (' . $code . ')' : $name;
            }
        }

        if ($voucher && method_exists($voucher, 'purchasable') && $voucher->purchasable) {
            $p = $voucher->purchasable;
            $name = strtoupper($p->name ?? $p->customer_name ?? '');
            if ($name) return $name;
        }

        return 'UNKNOWN PARTY';
    }

    private function collectPurchases(): void
    {
        PurchaseItem::with(['purchase' => fn ($q) => $q->withoutGlobalScopes()->with(['vendor', 'purchasable'])])
            ->whereHas('purchase', function ($q) {
                $q->withoutGlobalScopes()->where('status', 'Posted');
                $this->applyUserGroupFilter($q);
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $purchase = $item->purchase;
                    if (!$purchase) {
                        continue;
                    }
                    $wh = (int) ($purchase->warehouse_id ?? 0);
                    $date = $this->pickDate($purchase, ['current_date', 'entry_date']);
                    $qty = (float) $item->qty;
                    $price = (float) ($item->price ?? 0);
                    $party = $this->resolveStockPartyLabel(
                        $purchase->purchasable_type ?: 'vendor',
                        $purchase->purchasable_id ?: $purchase->vendor_id,
                        $purchase
                    );
                    $this->addMovement(
                        (int) $item->product_id,
                        $wh,
                        $date,
                        'pur',
                        $qty,
                        $qty,
                        (string) ($purchase->invoice_no ?? ''),
                        'PJ',
                        $party,
                        $price,
                        (float) ($item->form_line_total ?? ($price * $qty)),
                        (int) ($purchase->id ?? 0)
                    );
                }
            });
    }

    private function collectPurchaseReturns(): void
    {
        PurchaseReturnItem::with(['purchaseReturn' => fn ($q) => $q->withoutGlobalScopes()->with('purchasable')])
            ->whereHas('purchaseReturn', function ($q) {
                $q->withoutGlobalScopes()->where('status', 'Posted');
                $this->applyUserGroupFilter($q);
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $ret = $item->purchaseReturn;
                    if (!$ret) {
                        continue;
                    }
                    $wh = (int) ($ret->warehouse_id ?? 0);
                    $date = $this->pickDate($ret, ['current_date', 'entry_date']);
                    $qty = (float) $item->qty;
                    $price = (float) ($item->price ?? 0);
                    $party = $this->resolveStockPartyLabel(
                        $ret->purchasable_type ?: 'vendor',
                        $ret->purchasable_id ?: $ret->vendor_id,
                        $ret
                    );
                    $this->addMovement(
                        (int) $item->product_id,
                        $wh,
                        $date,
                        'pur_ret',
                        $qty,
                        -$qty,
                        (string) ($ret->invoice_no ?? ''),
                        'PRJ',
                        $party,
                        $price,
                        (float) ($item->line_total ?? ($price * $qty)),
                        (int) ($ret->id ?? 0)
                    );
                }
            });
    }

    private function collectSales(): void
    {
        SaleItem::with(['sale' => fn ($q) => $q->withoutGlobalScopes()->with('customer')])
            ->whereHas('sale', function ($q) {
                $q->withoutGlobalScopes()->where('is_sale_order', 0);
                $this->applyUserGroupFilter($q);
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $sale = $item->sale;
                    if (!$sale) {
                        continue;
                    }
                    $wh = (int) ($item->warehouse_id ?? 0);
                    $date = $this->pickDate($sale, ['entry_date']);
                    $qty = (float) $item->sales_qty;
                    $price = (float) ($item->sales_rate ?: $item->sales_price ?: 0);
                    $customer = $sale->customer;
                    $party = $customer
                        ? strtoupper($customer->customer_name ?? 'CUSTOMER') . ' (' . ($customer->customer_id ?? $customer->id) . ')'
                        : 'WALK IN CUSTOMER';
                    $this->addMovement(
                        (int) $item->product_id,
                        $wh,
                        $date,
                        'sales',
                        $qty,
                        -$qty,
                        (string) ($sale->invoice_no ?? ''),
                        'SJ',
                        $party,
                        $price,
                        (float) ($item->amount ?? ($price * $qty)),
                        (int) ($sale->id ?? 0)
                    );
                }
            });
    }

    private function collectSaleReturns(): void
    {
        SaleReturnItem::with(['saleReturn' => fn ($q) => $q->withoutGlobalScopes()->with('customer')])
            ->whereHas('saleReturn', function ($q) {
                $q->withoutGlobalScopes()->where('status', 'Posted');
                $this->applyUserGroupFilter($q);
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $ret = $item->saleReturn;
                    if (!$ret) {
                        continue;
                    }
                    $wh = (int) ($item->warehouse_id ?? 0);
                    $date = $this->pickDate($ret, ['current_date', 'entry_date']);
                    $qty = (float) $item->sales_qty;
                    $price = (float) ($item->sales_price ?? 0);
                    $customer = $ret->customer;
                    $party = $customer
                        ? strtoupper($customer->customer_name ?? 'CUSTOMER') . ' (' . ($customer->customer_id ?? $customer->id) . ')'
                        : 'WALK IN CUSTOMER';
                    $this->addMovement(
                        (int) $item->product_id,
                        $wh,
                        $date,
                        'sales_ret',
                        $qty,
                        $qty,
                        (string) ($ret->invoice_no ?? ''),
                        'SRJ',
                        $party,
                        $price,
                        (float) ($item->amount ?? ($price * $qty)),
                        (int) ($ret->id ?? 0)
                    );
                }
            });
    }

    private function collectCustomerClaims(): void
    {
        CustomerClaim::withoutGlobalScopes()
            ->with('party')
            ->where('status', 'Posted')
            ->when(true, fn ($q) => $this->applyUserGroupFilter($q))
            ->chunkById(200, function ($claims) {
                foreach ($claims as $claim) {
                    $date = $this->pickDate($claim, ['claim_date', 'entry_date']);
                    $party = $claim->party_name;
                    $price = (float) ($claim->sales_price ?: $claim->replacement_sales_price ?: 0);
                    $ref = (string) ($claim->claim_no ?? '');
                    $claimId = (int) ($claim->id ?? 0);

                    // Customer Claim Receipt (Claim In)
                    $this->addMovement(
                        (int) $claim->product_id,
                        (int) $claim->claim_warehouse_id,
                        $date,
                        'clm_in',
                        1,
                        1,
                        $ref,
                        'CLM',
                        $party,
                        $price,
                        $price,
                        $claimId
                    );

                    // If replacement product is actually selected for Credit Note
                    if ($claim->claim_type === 'credit_note' && !empty($claim->replacement_product_id)) {
                        $repProdId = (int) $claim->replacement_product_id;
                        $repWhId   = (int) ($claim->replacement_from_warehouse_id ?? $claim->original_warehouse_id ?? 0);

                        $this->addMovement(
                            $repProdId,
                            $repWhId,
                            $date,
                            'clm_rep',
                            1,
                            -1,
                            $ref,
                            'CLM',
                            $party,
                            (float) ($claim->replacement_sales_price ?? $price),
                            (float) ($claim->replacement_sales_price ?? $price),
                            $claimId
                        );
                    }

                    if ($claim->claim_type === 'item_return') {
                        $outWh = (int) ($claim->original_warehouse_id ?? 0);
                        $this->addMovement(
                            (int) $claim->product_id,
                            $outWh,
                            $date,
                            'clm_out',
                            1,
                            -1,
                            $ref,
                            'CLM',
                            $party,
                            $price,
                            $price,
                            $claimId
                        );
                    }

                    // Customer Claim entries do not add to SH (Stock Hold) column
                }
            });
    }

    private function collectClaimAcceptances(): void
    {
        ClaimAcceptanceItem::with(['voucher' => fn ($q) => $q->withoutGlobalScopes()])
            ->whereHas('voucher', function ($q) {
                $q->withoutGlobalScopes()->where('status', 'Posted');
                $this->applyUserGroupFilter($q);
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $v = $item->voucher;
                    if (!$v) {
                        continue;
                    }
                    $date = $this->pickDate($v, ['date', 'entry_date']);
                    $qty = (float) $item->quantity;
                    $pid = (int) $item->product_id;
                    $ref = (string) ($v->voucher_no ?? $v->id ?? '');
                    $party = method_exists($v, 'partyName') ? $v->partyName() : '';
                    $this->addMovement($pid, (int) $v->from_warehouse_id, $date, 'cla_out', $qty, -$qty, $ref, 'CLA', $party, 0, 0);
                    $this->addMovement($pid, (int) $v->to_warehouse_id, $date, 'cla_in', $qty, $qty, $ref, 'CLA', $party, 0, 0);
                }
            });
    }

    private function collectClaimItemReceipts(): void
    {
        ClaimItemReceiptItem::with(['receipt' => fn ($q) => $q->withoutGlobalScopes()])
            ->whereHas('receipt', function ($q) {
                $q->withoutGlobalScopes()->where('status', 'Posted');
                $this->applyUserGroupFilter($q);
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $v = $item->receipt;
                    if (!$v) {
                        continue;
                    }
                    $date = $this->pickDate($v, ['date', 'entry_date']);
                    $qty = (float) $item->quantity;
                    $pid = (int) $item->product_id;
                    $ref = (string) ($v->voucher_no ?? $v->id ?? '');
                    $party = method_exists($v, 'partyName') ? $v->partyName() : '';
                    $this->addMovement($pid, (int) $v->from_warehouse_id, $date, 'cli_out', $qty, -$qty, $ref, 'CLI', $party, 0, 0);
                    $this->addMovement($pid, (int) $v->to_warehouse_id, $date, 'cli_in', $qty, $qty, $ref, 'CLI', $party, 0, 0);
                }
            });
    }

    private function collectClaimCreditNotes(): void
    {
        ClaimCreditNoteItem::with(['creditNote' => fn ($q) => $q->withoutGlobalScopes()])
            ->whereHas('creditNote', function ($q) {
                $q->withoutGlobalScopes()->where('status', 'Posted');
                $this->applyUserGroupFilter($q);
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $note = $item->creditNote;
                    if (!$note) {
                        continue;
                    }
                    $date = $this->pickDate($note, ['date', 'entry_date']);
                    $qty = (float) $item->quantity;
                    $pid = (int) $item->product_id;
                    $ref = (string) ($note->voucher_no ?? $note->id ?? '');
                    $party = method_exists($note, 'partyName') ? $note->partyName() : '';
                    $price = (float) ($item->price ?? 0);
                    $this->addMovement($pid, (int) $note->from_warehouse_id, $date, 'cli_out', $qty, -$qty, $ref, 'CLM', $party, $price, $price * $qty);
                }
            });
    }

    private function collectTransfers(): void
    {
        StockTransferProduct::with(['transfer' => fn ($q) => $q->withoutGlobalScopes()])
            ->whereHas('transfer', function ($q) {
                $q->withoutGlobalScopes()->whereIn('status', ['Posted', 'accepted']);
                $this->applyUserGroupFilter($q);
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $tr = $item->transfer;
                    if (!$tr) {
                        continue;
                    }
                    $date = $this->pickDate($tr, ['entry_date', 'date']);
                    $qty = (float) $item->quantity;
                    $pid = (int) $item->product_id;
                    $fromWh = $tr->from_shop ? 0 : (int) $tr->from_warehouse_id;
                    $toWh = $tr->to_shop ? 0 : (int) $tr->to_warehouse_id;
                    $ref = (string) ($tr->transfer_no ?? $tr->id ?? '');
                    $price = (float) ($item->price ?? 0);
                    $this->addMovement($pid, $fromWh, $date, 'trf_out', $qty, -$qty, $ref, 'TOG', 'Transfer Out', $price, $price * $qty);
                    $this->addMovement($pid, $toWh, $date, 'trf_in', $qty, $qty, $ref, 'TOG', 'Transfer In', $price, $price * $qty);
                }
            });
    }

    private function collectWastage(): void
    {
        StockWastageDetail::with(['wastage' => fn ($q) => $q->withoutGlobalScopes()])
            ->whereHas('wastage', function ($q) {
                $q->withoutGlobalScopes()->where('status', 'Posted');
                $this->applyUserGroupFilter($q);
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $w = $item->wastage;
                    if (!$w) {
                        continue;
                    }
                    $wh = (int) ($w->warehouse_id ?? 0);
                    $date = $this->pickDate($w, ['date', 'entry_date']);
                    $qty = (float) $item->qty;
                    $ref = (string) ($w->gwn_id ?? $w->id ?? '');
                    $this->addMovement((int) $item->product_id, $wh, $date, 'waste', $qty, -$qty, $ref, 'WOG', 'Wastage', 0, 0);
                }
            });
    }

    private function resolveHoldWarehouseId(StockHold $item): int
    {
        $voucher = $item->voucher;

        return (int) ($item->warehouse_id ?? ($voucher->warehouse_id ?? 0));
    }

    /** Report queries bypass group scope but must ignore soft-deleted hold lines. */
    private function stockHoldReportQuery()
    {
        return StockHold::withoutGlobalScopes()->whereNull('deleted_at');
    }

    /** Live hold rows — same scope as /warehouse_stocks (group + soft-delete). */
    private function activeHoldQuery()
    {
        return StockHold::query();
    }

    /** Net reserved qty — original hold minus posted releases on formal hold lines. */
    private function currentHoldQty(int $productId, ?int $warehouseId = null): float
    {
        return StockHold::netReservedForProduct($productId, $warehouseId);
    }

    private function currentHoldQtyForWarehouses(int $productId, array $warehouseIds): float
    {
        $total = 0.0;
        foreach ($warehouseIds as $warehouseId) {
            $total += $this->currentHoldQty($productId, (int) $warehouseId);
        }

        return $total;
    }

    /** Same warehouse resolution as StockHoldController::resolveReleaseWarehouseId. */
    private function resolveReleaseWarehouseId(StockReleaseVoucher $voucher, StockRelease $item): int
    {
        if ($item->hold_id) {
            $hold = $item->relationLoaded('hold')
                ? $item->hold
                : StockHold::withoutGlobalScopes()->find($item->hold_id);
            if ($hold && $hold->warehouse_id !== null && $hold->warehouse_id !== '') {
                return (int) $hold->warehouse_id;
            }
        }

        if ($voucher->hold_voucher_id) {
            $holdVoucher = StockHoldVoucher::withoutGlobalScopes()->find($voucher->hold_voucher_id);
            if ($holdVoucher && $holdVoucher->warehouse_id !== null && $holdVoucher->warehouse_id !== '') {
                return (int) $holdVoucher->warehouse_id;
            }
        }

        return (int) ($item->warehouse_id ?: $voucher->warehouse_id);
    }

    private function collectHolds(): void
    {
        $this->stockHoldReportQuery()
            ->with([
                'voucher.partyCustomer',
                'voucher.partyVendor',
                'partyCustomer',
                'partyVendor',
                'sale.customer',
                'sale.vendor',
            ])
            ->withSum(StockHold::postedReleasesWithSum(), 'release_qty')
            ->where(function ($q) {
                $q->whereHas('voucher', function ($v) {
                    $v->withoutGlobalScopes()->where('status', 'Posted');
                })->orWhere(function ($sub) {
                    $sub->whereNull('stock_hold_voucher_id')
                        ->where(function ($s) {
                            $s->whereIn('status', ['Posted', 'posted', '0', 0])
                              ->orWhereNotNull('meta->claim_id')
                              ->orWhereNotNull('sale_id');
                        });
                });
            })
            ->when(true, fn ($q) => $this->applyUserGroupFilter($q))
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $voucher = $item->voucher;
                    $sale = $item->sale;

                    // Original posted hold qty — release does not reduce this ledger movement.
                    $qty = $item->grossHoldQty();
                    if ($qty <= 0) {
                        continue;
                    }

                    $date = $this->pickDate($voucher ?: $sale ?: $item, ['date', 'entry_date']);
                    $wh = $this->resolveHoldWarehouseId($item);
                    $ref = (string) ($voucher->voucher_no ?? $sale->invoice_no ?? $item->id ?? '');
                    $partyType = $item->party_type ?: ($voucher->party_type ?? ($sale->partyType ?? ($sale->party_type ?? null)));
                    $partyId = (int) ($item->party_id ?: ($voucher->party_id ?? ($sale->customer_id ?? ($sale->vendor_id ?? 0))));

                    $party = $this->resolveStockPartyLabel(
                        $partyType,
                        $partyId ?: null,
                        $voucher,
                        $item
                    );
                    if (!$party && $sale) {
                        $party = strtoupper($sale->customer?->customer_name ?? $sale->vendor?->name ?? 'SALE ORDER');
                    }

                    // Hold: reserve adds to stock balance (+qty), EXCEPT claim hold reservations which do not affect physical stock balance
                    $isClaimHoldRes = !empty($item->meta['claim_id']);
                    $balanceEffect = $isClaimHoldRes ? 0.0 : $qty;

                    $this->addMovement((int) $item->product_id, $wh, $date, 'hold', $qty, $balanceEffect, $ref, 'SH', $party, 0, 0, (int) ($voucher->id ?? $sale->id ?? $item->id ?? 0));
                }
            });
    }

    private function collectReleases(): void
    {
        StockRelease::withoutGlobalScopes()
            ->with([
                'voucher.partyCustomer',
                'voucher.partyVendor',
                'hold.partyCustomer',
                'hold.partyVendor',
            ])
            ->where(function ($q) {
                $q->whereHas('voucher', function ($v) {
                    $v->withoutGlobalScopes()->where('status', 'Posted');
                })->orWhere(function ($sub) {
                    $sub->whereNull('stock_release_voucher_id')
                        ->whereIn('status', ['Posted', 'posted']);
                });
            })
            ->when(true, fn ($q) => $this->applyUserGroupFilter($q))
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $voucher = $item->voucher;
                    $qty = (float) $item->release_qty;
                    if ($qty <= 0) {
                        continue;
                    }

                    $date = $voucher
                        ? $this->pickDate($voucher, ['date', 'entry_date'])
                        : $this->pickDate($item, ['entry_date']);
                    $wh = $voucher
                        ? $this->resolveReleaseWarehouseId($voucher, $item)
                        : (int) ($item->warehouse_id ?? $item->hold?->warehouse_id ?? 0);
                    $ref = $voucher
                        ? (string) ($voucher->voucher_no ?? '')
                        : (string) ($item->id ?? '');
                    $party = $this->resolveStockPartyLabel(
                        $item->party_type ?: $item->hold?->party_type,
                        (int) ($item->party_id ?: $item->hold?->party_id ?: 0) ?: null,
                        $voucher,
                        $item->hold
                    );
                    // Release deducts physical stock (-qty), separate from hold qty.
                    $this->addMovement((int) $item->product_id, $wh, $date, 'release', $qty, -$qty, $ref, 'SR', $party, 0, 0, (int) ($voucher?->id ?? $item->id ?? 0));
                }
            });
    }

    private function collectAdjustments(): void
    {
        StockAdjustmentItem::with(['adjustment'])
            ->whereHas('adjustment', function ($q) {
                $q->where('status', 'Posted')
                    ->where('remarks', 'not like', 'Opening Stock Distribution for Product:%');
            })
            ->chunkById(500, function ($items) {
                foreach ($items as $item) {
                    $adj = $item->adjustment;
                    if (!$adj) {
                        continue;
                    }
                    $wh = (int) ($adj->warehouse_id ?? 0);
                    $date = $this->pickDate($adj, ['date', 'entry_date']);
                    $qty = (float) $item->qty;
                    $ref = (string) ($adj->adj_id ?? $adj->id ?? '');
                    $this->addMovement((int) $item->product_id, $wh, $date, 'adj', $qty, $qty, $ref, 'AV', 'Adjustment', 0, 0);
                }
            });
    }

    private function aggregateLedger(): void
    {
        foreach ($this->movements as $move) {
            $k = $this->key($move['product_id'], $move['warehouse_id']);
            if (!isset($this->ledger[$k])) {
                $this->ledger[$k] = [
                    'product_id' => $move['product_id'],
                    'warehouse_id' => $move['warehouse_id'],
                    'by_date' => [],
                ];
            }

            $date = $move['date'];
            if (!isset($this->ledger[$k]['by_date'][$date])) {
                $this->ledger[$k]['by_date'][$date] = [
                    'balance_effect' => 0,
                    'cols' => array_fill_keys(self::COLS, 0.0),
                ];
            }

            $this->ledger[$k]['by_date'][$date]['balance_effect'] += $move['balance_effect'];
            if ($move['column'] !== 'adj' && isset($this->ledger[$k]['by_date'][$date]['cols'][$move['column']])) {
                $this->ledger[$k]['by_date'][$date]['cols'][$move['column']] += $move['qty'];
            }
        }
    }

    private function getCurrentStock(int $productId, int $warehouseId): float
    {
        if ($warehouseId === 0) {
            return (float) Product::where('id', $productId)->value('stock');
        }

        return (float) (WarehouseStock::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->value('quantity') ?? 0);
    }

    /** @var array<int, Product>|null */
    private ?array $productOpeningCache = null;

    private function productOpeningProduct(int $productId): ?Product
    {
        if ($this->productOpeningCache === null) {
            $this->productOpeningCache = Product::withoutGlobalScopes()
                ->whereIn('id', $this->filteredProductIds())
                ->get(['id', 'opening_total_stock', 'opening_shop_stock', 'opening_warehouse_stocks', 'stock'])
                ->keyBy('id')
                ->all();
        }

        return $this->productOpeningCache[$productId] ?? null;
    }

    private function productHasOpeningStock(Product $product): bool
    {
        if ($product->opening_total_stock !== null && $product->opening_total_stock !== '') {
            return true;
        }

        if ($product->opening_shop_stock !== null && $product->opening_shop_stock !== '') {
            return true;
        }

        $warehouseStocks = $product->opening_warehouse_stocks;

        return is_array($warehouseStocks) && !empty($warehouseStocks);
    }

    private function resolveProductOpeningQty(int $productId, int $warehouseId): ?float
    {
        $product = $this->productOpeningProduct($productId);
        if (!$product || !$this->productHasOpeningStock($product)) {
            return null;
        }

        if ($warehouseId === 0) {
            return (float) ($product->opening_shop_stock ?? 0);
        }

        $warehouseStocks = is_array($product->opening_warehouse_stocks)
            ? $product->opening_warehouse_stocks
            : [];

        foreach ($warehouseStocks as $whId => $qty) {
            if ((int) $whId === $warehouseId) {
                return (float) $qty;
            }
        }

        return 0.0;
    }

    private function resolveLedgerOpening(Collection $txns, int $productId, int $warehouseId, ?string $fromDate, float $current): float
    {
        $baseOpening = $this->resolveProductOpeningQty($productId, $warehouseId);
        if ($baseOpening === null) {
            $effectAfterFrom = $txns->filter(fn ($m) => $fromDate && $m['date'] >= $fromDate)->sum('balance_effect');

            return $current - $effectAfterFrom;
        }

        $prePeriodEffect = $fromDate
            ? $txns->filter(fn ($m) => $m['date'] < $fromDate)->sum('balance_effect')
            : 0.0;

        return $baseOpening + $prePeriodEffect;
    }

    private function buildRow(int $productId, int $warehouseId, ?string $fromDate, ?string $toDate): ?array
    {
        $k = $this->key($productId, $warehouseId);
        $current = $this->getCurrentStock($productId, $warehouseId);
        $byDate = $this->ledger[$k]['by_date'] ?? [];

        $txns = $this->movements->filter(function ($m) use ($productId, $warehouseId) {
            return (int) $m['product_id'] === $productId && (int) $m['warehouse_id'] === $warehouseId;
        });

        $periodCols = array_fill_keys(self::COLS, 0.0);
        $periodBalance = 0.0;

        foreach ($byDate as $date => $data) {
            if ($this->dateInPeriod($date, $fromDate, $toDate)) {
                $periodBalance += $data['balance_effect'];
                foreach (self::COLS as $col) {
                    $periodCols[$col] += $data['cols'][$col] ?? 0;
                }
            }
        }

        // Same opening rules as Item Stock Ledger (product opening + pre-period movements).
        $baseOpening = $this->resolveProductOpeningQty($productId, $warehouseId);
        if ($baseOpening !== null) {
            $prePeriodEffect = $fromDate
                ? $txns->filter(fn ($m) => $m['date'] < $fromDate)->sum('balance_effect')
                : 0.0;
            $opening = $baseOpening + $prePeriodEffect;
        } else {
            // Apply requested reverse recovery formula:
            // Part 1: Stock deducts (SJ, PRJ, TOG Out, CLM-REP, CLM-OUT, WOG, SR, etc.)
            $part1 = ($periodCols['sales'] ?? 0) + ($periodCols['pur_ret'] ?? 0) + ($periodCols['trf_out'] ?? 0)
                   + ($periodCols['clm_rep'] ?? 0) + ($periodCols['clm_out'] ?? 0) + ($periodCols['cla_out'] ?? 0)
                   + ($periodCols['cli_out'] ?? 0) + ($periodCols['waste'] ?? 0) + ($periodCols['release'] ?? 0);
            
            // Part 2: Stock adds (PJ, SRJ, TOG In, CLM-IN, SH, etc.)
            $part2 = ($periodCols['pur'] ?? 0) + ($periodCols['sales_ret'] ?? 0) + ($periodCols['trf_in'] ?? 0)
                   + ($periodCols['clm_in'] ?? 0) + ($periodCols['cla_in'] ?? 0) + ($periodCols['cli_in'] ?? 0)
                   + ($periodCols['hold'] ?? 0);

            // Part 3: (Part 1 - Part 2) * 2 + Current Stock (02-10-2026)
            $diff = $part1 - $part2;
            $calculatedOpening = ($diff * 2) + $current;
            $opening = $calculatedOpening;
        }
        $closing = $opening + $periodBalance;

        if ($this->isZeroRow($opening, $closing, $periodCols)) {
            return null;
        }

        static $productsInfo = null;
        static $brandNames = null;
        if ($productsInfo === null) {
            $productsInfo = Product::all(['id', 'name', 'brand_id', 'sub_category_id'])->keyBy('id');
            $brandNames = \App\Models\Brand::pluck('name', 'id')->all();
        }

        $prod = $productsInfo[$productId] ?? null;
        $brandId = (int) ($prod?->brand_id ?? 0);
        $brandName = $brandNames[$brandId] ?? 'Other';
        $subCatId = (int) ($prod?->sub_category_id ?? 0);

        return array_merge([
            'product_id' => $productId,
            'product_name' => $prod?->name ?? ('Item #' . $productId),
            'brand_id' => $brandId,
            'brand_name' => $brandName,
            'sub_category_id' => $subCatId,
            'warehouse_id' => $warehouseId,
            'warehouse_label' => $this->warehouseLabel($warehouseId),
            'opening' => $opening,
            'closing' => $closing,
        ], $periodCols);
    }

    private function dateInPeriod(string $date, ?string $fromDate, ?string $toDate): bool
    {
        if ($fromDate && $date < $fromDate) {
            return false;
        }
        if ($toDate && $date > $toDate) {
            return false;
        }

        return true;
    }

    private function isZeroRow(float $opening, float $closing, array $cols): bool
    {
        if (abs($opening) > 0.0001 || abs($closing) > 0.0001) {
            return false;
        }

        foreach ($cols as $val) {
            if (abs($val) > 0.0001) {
                return false;
            }
        }

        return true;
    }

    private function compileLedger(int $productId, int $warehouseId, ?string $fromDate, ?string $toDate): ?array
    {
        $txns = $this->movements->filter(function ($m) use ($productId, $warehouseId) {
            return (int) $m['product_id'] === $productId && (int) $m['warehouse_id'] === $warehouseId;
        });

        $current = $this->getCurrentStock($productId, $warehouseId);
        $opening = $this->resolveLedgerOpening($txns, $productId, $warehouseId, $fromDate, $current);

        $periodTxns = $txns->filter(fn ($m) => $this->dateInPeriod($m['date'], $fromDate, $toDate))
            ->sortBy(fn ($m) => sprintf(
                '%s|%010d|%s',
                $m['date'],
                (int) ($m['txn_id'] ?? 0),
                $m['type_code'] ?? ''
            ));

        if ($periodTxns->isEmpty() && abs($opening) < 0.0001 && abs($current) < 0.0001) {
            return null;
        }

        static $productNames = null;
        if ($productNames === null) {
            $productNames = Product::pluck('name', 'id')->all();
        }

        $rows = [];
        $balance = $opening;
        $totals = array_merge(
            ['amount' => 0.0, 'opn_balance' => $opening],
            array_fill_keys(self::COLS, 0.0)
        );

        $rows[] = [
            'ref_id' => '0',
            'date' => $fromDate ? Carbon::parse($fromDate)->format('d-m-y') : '',
            'type_code' => 'B/F',
            'party_name' => '',
            'price' => null,
            'amount' => null,
            'opn_balance' => $opening,
            'cols' => array_fill_keys(self::COLS, 0.0),
            'balance' => $opening,
            'is_bf' => true,
        ];

        foreach ($periodTxns as $txn) {
            $balance += (float) $txn['balance_effect'];
            $cols = array_fill_keys(self::COLS, 0.0);
            $col = $txn['column'];
            if ($col !== 'adj' && isset($cols[$col])) {
                $cols[$col] = (float) $txn['qty'];
                $totals[$col] += (float) $txn['qty'];
            }

            $amount = (float) ($txn['amount'] ?? 0);
            $totals['amount'] += $amount;

            $rows[] = [
                'ref_id' => $txn['ref_id'] ?? '',
                'date' => Carbon::parse($txn['date'])->format('d-m-y'),
                'type_code' => $txn['type_code'] ?? strtoupper($col),
                'party_name' => $txn['party_name'] ?? '',
                'price' => (float) ($txn['price'] ?? 0),
                'amount' => $amount,
                'opn_balance' => null,
                'cols' => $cols,
                'balance' => $balance,
                'is_bf' => false,
            ];
        }

        $holdQty = $this->currentHoldQty($productId, $warehouseId);

        return [
            'product_id' => $productId,
            'product_name' => $productNames[$productId] ?? ('Item #' . $productId),
            'warehouse_id' => $warehouseId,
            'warehouse_label' => $this->warehouseLabel($warehouseId),
            'rows' => $rows,
            'totals' => array_merge($totals, ['balance' => $balance]),
            'hold_qty' => $holdQty,
        ];
    }

    private function sumRows(array $rows): array
    {
        $totals = array_fill_keys(array_merge(['opening', 'closing'], self::COLS), 0.0);
        foreach ($rows as $row) {
            foreach ($totals as $key => $_) {
                $totals[$key] += $row[$key] ?? 0;
            }
        }

        return $totals;
    }

    private function buildDatedHoldMap(?string $toDate): array
    {
        $holdMap = [];
        foreach ($this->movements as $m) {
            if ($toDate && $m['date'] > $toDate) {
                continue;
            }
            $wh = (int) $m['warehouse_id'];
            $pid = (int) $m['product_id'];
            if ($m['column'] === 'hold') {
                $holdMap[$wh][$pid] = ($holdMap[$wh][$pid] ?? 0.0) + (float) $m['qty'];
            } elseif ($m['column'] === 'release') {
                $holdMap[$wh][$pid] = ($holdMap[$wh][$pid] ?? 0.0) - (float) $m['qty'];
            }
        }

        return $holdMap;
    }

    public function buildRetail(Request $request): array
    {
        $ledgerData = $this->build($request);
        $closingMap = [];
        foreach ($ledgerData['grouped'] as $whId => $rows) {
            foreach ($rows as $row) {
                $closingMap[(int) $whId][(int) $row['product_id']] = (float) $row['closing'];
            }
        }
        $holdMap = $this->buildDatedHoldMap($request->to_date);

        $products = Product::query()
            ->with(['latestPrice', 'brandRelation', 'brand'])
            ->when($this->shouldApplyFilter($this->filters['items'], $this->filters['totalProducts']), fn ($q) => $q->whereIn('id', $this->filters['items']))
            ->when($this->shouldApplyFilter($this->filters['brands'], $this->filters['totalBrands']), fn ($q) => $q->whereIn('brand_id', $this->filters['brands']))
            ->when($this->shouldApplyFilter($this->filters['categories'], $this->filters['totalCategories']), fn ($q) => $q->whereIn('category_id', $this->filters['categories']))
            ->when($this->shouldApplyFilter($this->filters['subcategories'], $this->filters['totalSubcategories']), fn ($q) => $q->whereIn('sub_category_id', $this->filters['subcategories']))
            ->orderByRaw('COALESCE(brand_id, 999999) asc')
            ->orderByRaw('COALESCE(sub_category_id, 999999) asc')
            ->orderBy('id', 'asc')
            ->get();

        $groups = [];
        $grand = [
            'physical_qty' => 0.0,
            'physical_amount' => 0.0,
            'hold_qty' => 0.0,
            'hold_amount' => 0.0,
            'retail_amount' => 0.0,
        ];

        foreach ($this->resolvedWarehouseIds() as $warehouseId) {
            $brandBuckets = [];
            $whTotal = [
                'physical_qty' => 0.0,
                'physical_amount' => 0.0,
                'hold_qty' => 0.0,
                'hold_amount' => 0.0,
                'actual_qty' => 0.0,
                'retail_amount' => 0.0,
            ];

            foreach ($products as $product) {
                $retailPrice = (float) ($product->latestPrice->purchase_retail_price ?? 0);
                $physicalQty = (float) ($closingMap[(int) $warehouseId][(int) $product->id] ?? 0.0);
                $holdQty = (float) ($holdMap[(int) $warehouseId][(int) $product->id] ?? 0.0);

                if (abs($physicalQty) < 0.0001 && abs($holdQty) < 0.0001) {
                    continue;
                }

                $actualQty = $physicalQty - $holdQty;
                $physicalAmount = $physicalQty * $retailPrice;
                $holdAmount = $holdQty * $retailPrice;
                $retailAmount = $actualQty * $retailPrice;

                $brandId = (int) ($product->brand_id ?? 0);
                $brandName = $product->brandRelation?->name ?? $product->brand?->name ?? 'Other';

                if (!isset($brandBuckets[$brandId])) {
                    $brandBuckets[$brandId] = [
                        'brand_id' => $brandId,
                        'brand_name' => $brandName,
                        'rows' => [],
                        'totals' => [
                            'physical_qty' => 0.0,
                            'physical_amount' => 0.0,
                            'hold_qty' => 0.0,
                            'hold_amount' => 0.0,
                            'actual_qty' => 0.0,
                            'retail_amount' => 0.0,
                        ],
                    ];
                }

                $rowItem = [
                    'product_id' => (int) $product->id,
                    'sub_category_id' => (int) ($product->sub_category_id ?? 0),
                    'brand_id' => $brandId,
                    'brand_name' => $brandName,
                    'product_name' => $product->name,
                    'physical_qty' => $physicalQty,
                    'hold_qty' => $holdQty,
                    'actual_qty' => $actualQty,
                    'retail_price' => $retailPrice,
                    'retail_amount' => $retailAmount,
                ];

                $brandBuckets[$brandId]['rows'][] = $rowItem;
                $brandBuckets[$brandId]['totals']['physical_qty'] += $physicalQty;
                $brandBuckets[$brandId]['totals']['physical_amount'] += $physicalAmount;
                $brandBuckets[$brandId]['totals']['hold_qty'] += $holdQty;
                $brandBuckets[$brandId]['totals']['hold_amount'] += $holdAmount;
                $brandBuckets[$brandId]['totals']['actual_qty'] += $actualQty;
                $brandBuckets[$brandId]['totals']['retail_amount'] += $retailAmount;

                $whTotal['physical_qty'] += $physicalQty;
                $whTotal['physical_amount'] += $physicalAmount;
                $whTotal['hold_qty'] += $holdQty;
                $whTotal['hold_amount'] += $holdAmount;
                $whTotal['actual_qty'] += $actualQty;
                $whTotal['retail_amount'] += $retailAmount;
            }

            if (empty($brandBuckets)) {
                continue;
            }

            ksort($brandBuckets, SORT_NUMERIC);
            $flatRows = [];
            foreach ($brandBuckets as $b) {
                foreach ($b['rows'] as $r) {
                    $flatRows[] = $r;
                }
            }

            $groups[] = [
                'warehouse_id' => (int) $warehouseId,
                'warehouse_label' => $this->warehouseLabel((int) $warehouseId),
                'brand_groups' => array_values($brandBuckets),
                'rows' => $flatRows,
                'totals' => $whTotal,
            ];

            $grand['physical_qty'] += $whTotal['physical_qty'];
            $grand['physical_amount'] += $whTotal['physical_amount'];
            $grand['hold_qty'] += $whTotal['hold_qty'];
            $grand['hold_amount'] += $whTotal['hold_amount'];
            $grand['actual_qty'] = ($grand['actual_qty'] ?? 0) + $whTotal['actual_qty'];
            $grand['retail_amount'] = ($grand['retail_amount'] ?? 0) + $whTotal['retail_amount'];
        }

        return [
            'groups' => $groups,
            'grand' => $grand,
            'from_date' => $request->from_date,
            'to_date' => $request->to_date,
            'generated_at' => now(),
        ];
    }

    public function buildRetailMerged(Request $request): array
    {
        $data = $this->buildRetail($request);

        $selectedWhIds = $request->warehouse ?? [];
        $whNames = [];
        if (!empty($selectedWhIds)) {
            foreach ($selectedWhIds as $wId) {
                if ((string) $wId === '0') {
                    $whNames[] = 'Shop';
                } else {
                    $name = Warehouse::withoutGlobalScopes()->where('id', $wId)->value('warehouse_name');
                    if ($name) {
                        $whNames[] = $name;
                    }
                }
            }
        }
        $mergedLabel = !empty($whNames) ? implode(' + ', $whNames) : 'Shop + Warehouses (Merged)';

        $brandBuckets = [];
        $whTotal = [
            'physical_qty' => 0.0,
            'physical_amount' => 0.0,
            'hold_qty' => 0.0,
            'hold_amount' => 0.0,
            'actual_qty' => 0.0,
            'retail_amount' => 0.0,
        ];

        foreach ($data['groups'] as $group) {
            foreach ($group['rows'] as $row) {
                $brandId = (int) ($row['brand_id'] ?? 0);
                $pid = (int) $row['product_id'];
                $retailPrice = (float) ($row['retail_price'] ?? 0);
                $physicalQty = (float) ($row['physical_qty'] ?? 0);
                $holdQty = (float) ($row['hold_qty'] ?? 0);
                $actualQty = (float) ($row['actual_qty'] ?? ($physicalQty - $holdQty));
                $physicalAmount = $physicalQty * $retailPrice;
                $holdAmount = $holdQty * $retailPrice;
                $retailAmount = (float) ($row['retail_amount'] ?? ($actualQty * $retailPrice));

                if (!isset($brandBuckets[$brandId])) {
                    $brandBuckets[$brandId] = [
                        'brand_id' => $brandId,
                        'brand_name' => $row['brand_name'] ?? 'Other',
                        'rows' => [],
                        'totals' => [
                            'physical_qty' => 0.0,
                            'physical_amount' => 0.0,
                            'hold_qty' => 0.0,
                            'hold_amount' => 0.0,
                            'actual_qty' => 0.0,
                            'retail_amount' => 0.0,
                        ],
                    ];
                }

                if (!isset($brandBuckets[$brandId]['rows'][$pid])) {
                    $brandBuckets[$brandId]['rows'][$pid] = $row;
                } else {
                    $brandBuckets[$brandId]['rows'][$pid]['physical_qty'] += $physicalQty;
                    $brandBuckets[$brandId]['rows'][$pid]['hold_qty'] += $holdQty;
                    $brandBuckets[$brandId]['rows'][$pid]['actual_qty'] += $actualQty;
                    $brandBuckets[$brandId]['rows'][$pid]['retail_amount'] += $retailAmount;
                }

                $brandBuckets[$brandId]['totals']['physical_qty'] += $physicalQty;
                $brandBuckets[$brandId]['totals']['physical_amount'] += $physicalAmount;
                $brandBuckets[$brandId]['totals']['hold_qty'] += $holdQty;
                $brandBuckets[$brandId]['totals']['hold_amount'] += $holdAmount;
                $brandBuckets[$brandId]['totals']['actual_qty'] += $actualQty;
                $brandBuckets[$brandId]['totals']['retail_amount'] += $retailAmount;

                $whTotal['physical_qty'] += $physicalQty;
                $whTotal['physical_amount'] += $physicalAmount;
                $whTotal['hold_qty'] += $holdQty;
                $whTotal['hold_amount'] += $holdAmount;
                $whTotal['actual_qty'] += $actualQty;
                $whTotal['retail_amount'] += $retailAmount;
            }
        }

        $mergedGroups = [];
        if (!empty($brandBuckets)) {
            ksort($brandBuckets, SORT_NUMERIC);
            $flatRows = [];
            foreach ($brandBuckets as &$b) {
                $b['rows'] = array_values($b['rows']);
                usort($b['rows'], fn ($a, $c) => ($a['sub_category_id'] <=> $c['sub_category_id']) ?: ($a['product_id'] <=> $c['product_id']));
                foreach ($b['rows'] as $r) {
                    $flatRows[] = $r;
                }
            }
            unset($b);

            $mergedGroups[] = [
                'warehouse_id' => 99999,
                'warehouse_label' => $mergedLabel,
                'brand_groups' => array_values($brandBuckets),
                'rows' => $flatRows,
                'totals' => $whTotal,
            ];
        }

        return [
            'groups' => $mergedGroups,
            'grand' => $data['grand'],
            'from_date' => $data['from_date'],
            'to_date' => $data['to_date'],
            'generated_at' => $data['generated_at'],
        ];
    }

    public function buildHold(Request $request): array
    {
        $this->filters = $this->extractFilters($request);
        $this->movements = collect();
        $this->collectHolds();
        $this->collectReleases();
        $holdMap = $this->buildDatedHoldMap($request->to_date);

        $products = Product::query()
            ->with('brandRelation')
            ->when($this->shouldApplyFilter($this->filters['items'], $this->filters['totalProducts']), fn ($q) => $q->whereIn('id', $this->filters['items']))
            ->when($this->shouldApplyFilter($this->filters['brands'], $this->filters['totalBrands']), fn ($q) => $q->whereIn('brand_id', $this->filters['brands']))
            ->when($this->shouldApplyFilter($this->filters['categories'], $this->filters['totalCategories']), fn ($q) => $q->whereIn('category_id', $this->filters['categories']))
            ->when($this->shouldApplyFilter($this->filters['subcategories'], $this->filters['totalSubcategories']), fn ($q) => $q->whereIn('sub_category_id', $this->filters['subcategories']))
            ->orderByRaw('COALESCE(brand_id, 999999) asc')
            ->orderByRaw('COALESCE(sub_category_id, 999999) asc')
            ->orderBy('id', 'asc')
            ->get();

        $warehouseIds = $this->resolvedWarehouseIds();

        $brandBuckets = [];
        $grand = ['hold_qty' => 0.0];

        foreach ($products as $product) {
            $holdQty = 0.0;
            foreach ($warehouseIds as $warehouseId) {
                $holdQty += (float) ($holdMap[(int) $warehouseId][(int) $product->id] ?? 0.0);
            }
            if (abs($holdQty) < 0.0001) {
                continue;
            }

            $brandId = (int) ($product->brand_id ?? 0);
            $brandName = $product->brandRelation->name ?? 'No Brand';

            if (!isset($brandBuckets[$brandId])) {
                $brandBuckets[$brandId] = [
                    'brand_id' => $brandId,
                    'brand_name' => $brandName,
                    'rows' => [],
                    'totals' => ['hold_qty' => 0.0],
                ];
            }

            $brandBuckets[$brandId]['rows'][] = [
                'product_id' => (int) $product->id,
                'sub_category_id' => (int) ($product->sub_category_id ?? 0),
                'product_name' => $product->name,
                'hold_qty' => $holdQty,
            ];
            $brandBuckets[$brandId]['totals']['hold_qty'] += $holdQty;
            $grand['hold_qty'] += $holdQty;
        }

        ksort($brandBuckets, SORT_NUMERIC);
        $groups = array_values($brandBuckets);

        return [
            'groups' => $groups,
            'grand' => $grand,
            'from_date' => $request->from_date,
            'to_date' => $request->to_date,
            'generated_at' => now(),
        ];
    }
}
