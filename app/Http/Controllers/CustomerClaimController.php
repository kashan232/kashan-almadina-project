<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Warehouse;
use App\Models\Category;
use App\Models\ProductPrice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use App\Models\CustomerClaim;
use App\Models\WarehouseStock;
use App\Models\StockHold;
use App\Models\Account;
use App\Services\PartyLedgerService;
use App\Services\CustomerClaimImportService;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Validator;

class CustomerClaimController extends Controller
{
    public function index(Request $request)
    {
        $query = CustomerClaim::with(['party', 'vendor', 'customer', 'product', 'warehouse', 'originalWarehouse', 'replacementProduct', 'replacementFromWarehouse', 'creator']);

        if ($request->start_date) {
            $query->whereDate('claim_date', '>=', $request->start_date);
        }
        if ($request->end_date) {
            $query->whereDate('claim_date', '<=', $request->end_date);
        }
        if ($request->status) {
            $query->where('status', $request->status);
        }
        if ($request->claim_type) {
            $query->where('claim_type', $request->claim_type);
        }
        if ($request->user_group_id) {
            $groupId = (string) $request->user_group_id;
            $query->where(function($q) use ($groupId) {
                $q->whereJsonContains('user_group_ids', $groupId);
            });
        }

        $claims = $query->latest()->get();
        $userGroups = \App\Models\UserGroup::orderBy('group_name')->get();

        return view('admin_panel.customer_claims.index', compact('claims', 'userGroups'));
    }

    public function create()
    {
        $products = Product::where('status', 1)->orderBy('name')->get();
        $warehouses = Warehouse::orderBy('warehouse_name')->get();
        
        $isAdmin = auth()->user()->roles->pluck('name')->contains('Admin') || auth()->id() == 1;
        
        $userGroups = auth()->user()->userGroups->pluck('id')->toArray();
        $assignedClaimWarehouse = null;
        $allClaimWarehouses = [];

        if ($isAdmin) {
            $allClaimWarehouses = Warehouse::withoutGlobalScopes()
                ->where('claim_type', 'customer')
                ->orderBy('warehouse_name')
                ->get();
        } else {
            if (!empty($userGroups)) {
                $assignedClaimWarehouse = Warehouse::withoutGlobalScopes()
                    ->where('claim_type', 'customer')
                    ->where(function($q) use ($userGroups) {
                        foreach($userGroups as $gId) {
                            $q->orWhereJsonContains('user_group_ids', (string)$gId)
                              ->orWhereJsonContains('user_group_ids', (int)$gId);
                        }
                    })->first();
            }
        }

        $cashAccounts = Account::withoutGlobalScopes()
            ->where(function($q) {
                $q->where('head_id', 50000)->orWhereHas('head', fn($h) => $h->where('name', 'CASH'));
            })
            ->when(!$isAdmin && !empty($userGroups), function($q) use ($userGroups) {
                $q->where(function($sub) use ($userGroups) {
                    foreach ($userGroups as $gid) {
                        $sub->orWhereJsonContains('user_group_ids', (string)$gid)
                            ->orWhereJsonContains('user_group_ids', (int)$gid);
                    }
                });
            })
            ->orderByRaw("CASE WHEN title LIKE '%Counter Cash%' THEN 1 WHEN title LIKE '%CASH KHI%' THEN 2 ELSE 3 END")
            ->get();

        $incomeAccounts = Account::withoutGlobalScopes()
            ->where(function($q) {
                $q->where('head_id', 70000)->orWhereHas('head', fn($h) => $h->where('name', 'INCOME'));
            })
            ->where('title', 'like', '%Claim Income%')
            ->when(!$isAdmin && !empty($userGroups), function($q) use ($userGroups) {
                $q->where(function($sub) use ($userGroups) {
                    foreach ($userGroups as $gid) {
                        $sub->orWhereJsonContains('user_group_ids', (string)$gid)
                            ->orWhereJsonContains('user_group_ids', (int)$gid);
                    }
                });
            })
            ->orderBy('title')
            ->get();

        if ($cashAccounts->isEmpty()) {
            $cashAccounts = Account::withoutGlobalScopes()
                ->where(function($q) {
                    $q->where('head_id', 50000)->orWhereHas('head', fn($h) => $h->where('name', 'CASH'));
                })
                ->orderBy('title')
                ->get();
        }
        if ($incomeAccounts->isEmpty()) {
            $incomeAccounts = Account::withoutGlobalScopes()
                ->where('title', 'like', '%Claim Income%')
                ->orderBy('title')
                ->get();
        }

        $defaultCashAccountId = $this->resolveDefaultCashAccountId(null, $userGroups);
        $defaultIncomeAccountId = $this->resolveDefaultIncomeAccountId(null, $userGroups);

        $claimNo = CustomerClaim::generateClaimNo();
        
        return view('admin_panel.customer_claims.create', compact('products', 'warehouses', 'claimNo', 'assignedClaimWarehouse', 'isAdmin', 'allClaimWarehouses', 'cashAccounts', 'incomeAccounts', 'defaultCashAccountId', 'defaultIncomeAccountId'));
    }

    public function edit($id)
    {
        $claim = CustomerClaim::findOrFail($id);
        if ($claim->status === 'Posted') {
            // Usually we show read-only, which we handled in blade
        }
        $products = Product::where('status', 1)->orderBy('name')->get();
        $warehouses = Warehouse::orderBy('warehouse_name')->get();
        
        $isAdmin = auth()->user()->roles->pluck('name')->contains('Admin') || auth()->id() == 1;
        
        $userGroups = auth()->user()->userGroups->pluck('id')->toArray();
        $assignedClaimWarehouse = null;
        $allClaimWarehouses = [];

        if ($isAdmin) {
            $allClaimWarehouses = Warehouse::withoutGlobalScopes()
                ->where('claim_type', 'customer')
                ->orderBy('warehouse_name')
                ->get();
        } else {
            if (!empty($userGroups)) {
                $assignedClaimWarehouse = Warehouse::withoutGlobalScopes()
                    ->where('claim_type', 'customer')
                    ->where(function($q) use ($userGroups) {
                        foreach($userGroups as $gId) {
                            $q->orWhereJsonContains('user_group_ids', (string)$gId)
                              ->orWhereJsonContains('user_group_ids', (int)$gId);
                        }
                    })->first();
            }
        }

        $cashAccounts = Account::withoutGlobalScopes()
            ->where(function($q) {
                $q->where('head_id', 50000)->orWhereHas('head', fn($h) => $h->where('name', 'CASH'));
            })
            ->when(!$isAdmin && !empty($userGroups), function($q) use ($userGroups) {
                $q->where(function($sub) use ($userGroups) {
                    foreach ($userGroups as $gid) {
                        $sub->orWhereJsonContains('user_group_ids', (string)$gid)
                            ->orWhereJsonContains('user_group_ids', (int)$gid);
                    }
                });
            })
            ->orderByRaw("CASE WHEN title LIKE '%Counter Cash%' THEN 1 WHEN title LIKE '%CASH KHI%' THEN 2 ELSE 3 END")
            ->get();

        $incomeAccounts = Account::withoutGlobalScopes()
            ->where(function($q) {
                $q->where('head_id', 70000)->orWhereHas('head', fn($h) => $h->where('name', 'INCOME'));
            })
            ->where('title', 'like', '%Claim Income%')
            ->when(!$isAdmin && !empty($userGroups), function($q) use ($userGroups) {
                $q->where(function($sub) use ($userGroups) {
                    foreach ($userGroups as $gid) {
                        $sub->orWhereJsonContains('user_group_ids', (string)$gid)
                            ->orWhereJsonContains('user_group_ids', (int)$gid);
                    }
                });
            })
            ->orderBy('title')
            ->get();

        if ($cashAccounts->isEmpty()) {
            $cashAccounts = Account::withoutGlobalScopes()
                ->where(function($q) {
                    $q->where('head_id', 50000)->orWhereHas('head', fn($h) => $h->where('name', 'CASH'));
                })
                ->orderBy('title')
                ->get();
        }
        if ($incomeAccounts->isEmpty()) {
            $incomeAccounts = Account::withoutGlobalScopes()
                ->where('title', 'like', '%Claim Income%')
                ->orderBy('title')
                ->get();
        }

        $defaultCashAccountId = $claim->cash_account_id ?: $this->resolveDefaultCashAccountId($claim, $userGroups);
        $defaultIncomeAccountId = $claim->income_account_id ?: $this->resolveDefaultIncomeAccountId($claim, $userGroups);
        
        return view('admin_panel.customer_claims.edit', compact('claim', 'products', 'warehouses', 'assignedClaimWarehouse', 'isAdmin', 'allClaimWarehouses', 'cashAccounts', 'incomeAccounts', 'defaultCashAccountId', 'defaultIncomeAccountId'));
    }

        public function checkDuplicateCard(Request $request)
    {
        $cardNo = trim($request->card_no ?? '');
        $mfgDate = trim($request->mfg_date ?? '');
        $id = $request->id;

        if ($cardNo !== '' && $mfgDate !== '') {
            $query = CustomerClaim::withoutGlobalScopes()
                ->whereRaw('TRIM(card_no) = ?', [$cardNo])
                ->whereRaw('TRIM(mfg_date) = ?', [$mfgDate]);
            if ($id) {
                $query->where('id', '!=', $id);
            }
            $existing = $query->first(['id', 'claim_no', 'claim_date', 'card_no', 'mfg_date']);
            if ($existing) {
                return response()->json([
                    'exists' => true,
                    'claim_no' => $existing->claim_no,
                    'claim_date' => $existing->claim_date,
                    'msg' => "Yeh Card No '{$cardNo}' aur same MFG Date '{$mfgDate}' pehle se Claim # {$existing->claim_no} me darj hai!"
                ]);
            }
        }

        return response()->json(['exists' => false]);
    }

    public function ajaxSave(Request $request)
    {
        $id = $request->id;
        $claim = $id ? CustomerClaim::find($id) : new CustomerClaim();

        if ($claim && $claim->status === 'Posted') {
            return response()->json(['ok' => false, 'msg' => 'Posted record cannot be edited.']);
        }

        $rules = [
            'claim_date' => 'required|date',
            'claim_type' => 'required',
            'party_id' => 'required',
            'product_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['ok' => false, 'msg' => 'Validation error', 'errors' => $validator->errors()]);
        }

        $cardNo = trim($request->card_no ?? '');
        $mfgDate = trim($request->mfg_date ?? '');

        if ($cardNo !== '' && $mfgDate !== '') {
            $duplicateQuery = CustomerClaim::withoutGlobalScopes()
                ->whereRaw('TRIM(card_no) = ?', [$cardNo])
                ->whereRaw('TRIM(mfg_date) = ?', [$mfgDate]);
            if ($id) {
                $duplicateQuery->where('id', '!=', $id);
            }
            $existing = $duplicateQuery->first();
            if ($existing) {
                return response()->json([
                    'ok' => false,
                    'msg' => "Is Card No ({$cardNo}) aur same MFG Date ({$mfgDate}) ka claim pehle se darj hai (Claim # {$existing->claim_no})! Ek hi Card No same MFG Date ke sath dobara create nahi ho sakta."
                ]);
            }
        }


        if (($request->original_warehouse_id === '0' || $request->original_warehouse_id === 0) && !auth()->user()->canAccessShop()) {
            return response()->json(['ok' => false, 'msg' => 'You do not have access to Shop inventory.']);
        }

        if ($request->claim_type === 'credit_note' && ($request->replacement_from_warehouse_id === '0' || $request->replacement_from_warehouse_id === 0) && !auth()->user()->canAccessShop()) {
            return response()->json(['ok' => false, 'msg' => 'You do not have access to Shop inventory for replacement.']);
        }

        try {
            DB::beginTransaction();

            if (!$id) {
                $claim->claim_no = CustomerClaim::generateClaimNo();
            }
            
            $claim->entry_date = $request->entry_date ?? date('Y-m-d');
            $claim->entry_time = $request->entry_time ?? date('H:i');
            $claim->claim_date = $request->claim_date ?? $claim->entry_date;
            $claim->claim_type = $request->claim_type;
            $claim->party_type = $request->party_type;
            $claim->party_id = $request->party_id;
            $claim->product_id = $request->product_id;
            $claim->mfg_date = $request->mfg_date;
            $claim->sales_price = $request->sales_price ?? 0;
            $claim->retail_price = $request->retail_price ?? $request->sales_price ?? 0;
            $claim->card_no = $request->card_no;
            $claim->bill_date = $request->bill_date;
            $claim->original_warehouse_id = $request->original_warehouse_id;
            $claim->claim_warehouse_id = $request->claim_warehouse_id;
            $claim->claim_income = $request->claim_income ?? $request->claim_amount ?? 0;
            $claim->cash_account_id = $request->cash_account_id ?: $this->resolveDefaultCashAccountId($claim);
            $claim->income_account_id = $request->income_account_id ?: $this->resolveDefaultIncomeAccountId($claim);
            $claim->fault_found = $request->fault_found;
            $claim->remarks = $request->remarks;
            
            if ($request->claim_type === 'credit_note') {
                $claim->replacement_product_id = $request->replacement_product_id;
                $claim->replacement_retail_price = $request->replacement_retail_price ?? 0;
                $claim->replacement_sales_price = $request->replacement_sales_price ?? 0;
                $claim->replacement_from_warehouse_id = $request->replacement_from_warehouse_id;
                $claim->replacement_to_warehouse_id = $request->replacement_to_warehouse_id;
            }

            $currentStatus = $claim->status;
            $newStatus = $request->action === 'post' ? 'Posted' : 'Draft';
            
            $claim->status = $newStatus;
            $claim->created_by = auth()->id();
            $claim->save();

            if ($newStatus === 'Posted' && $currentStatus !== 'Posted') {
                $this->syncInventory($claim);
                app(PartyLedgerService::class)->postCustomerClaim($claim);
            }

            DB::commit();

            return response()->json([
                'ok' => true, 
                'msg' => 'Claim Saved Successfully', 
                'id' => $claim->id,
                'claim_no' => $claim->claim_no,
                'status' => $claim->status
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['ok' => false, 'msg' => $e->getMessage()]);
        }
    }

    public function post($id)
    {
        $claim = CustomerClaim::findOrFail($id);
        if ($claim->status === 'Posted') {
            return back()->with('error', 'Already posted.');
        }

        try {
            DB::beginTransaction();
            $claim->status = 'Posted';
            $claim->save();

            $this->syncInventory($claim);
            app(PartyLedgerService::class)->postCustomerClaim($claim);
            DB::commit();

            return back()->with('success', 'Claim posted and inventory updated successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Post failed: ' . $e->getMessage());
        }
    }

    public function destroy($id)
    {
        $claim = CustomerClaim::findOrFail($id);
        if ($claim->status === 'Posted') {
            return back()->with('error', 'Posted claims cannot be deleted.');
        }
        $claim->delete();
        return back()->with('success', 'Customer Claim deleted successfully.');
    }

    public function showImport()
    {
        return view('admin_panel.customer_claims.import');
    }

    public function downloadImportTemplate(CustomerClaimImportService $service)
    {
        return $service->downloadTemplateResponse();
    }

    public function processImport(Request $request, CustomerClaimImportService $service)
    {
        $request->validate([
            'excel_file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
        ]);

        $targetStatus = $request->input('target_status', 'Posted');
        $file = $request->file('excel_file');

        try {
            $result = $service->importFromFile($file->getRealPath(), auth()->id() ?? 1, $targetStatus);

            if ($result['imported'] === 0 && !empty($result['errors'])) {
                return redirect()->back()
                    ->with('error', 'Import failed: ' . implode(' | ', array_slice($result['errors'], 0, 5)))
                    ->with('import_errors', $result['errors']);
            }

            $msg = "Successfully imported {$result['imported']} Customer Claim(s) as {$targetStatus}.";
            $redirect = redirect()->route('customer-claims.index')->with('success', $msg);

            if (!empty($result['errors'])) {
                $redirect->with('warning', count($result['errors']) . " row(s) had issues and were skipped.")
                         ->with('import_errors', $result['errors']);
            }

            return $redirect;
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Import failed: ' . $e->getMessage());
        }
    }

    public function syncInventory(CustomerClaim $claim)
    {
        // 1. Faulty Item Movement
        // Add to claim warehouse
        if (isset($claim->claim_warehouse_id)) {
            $this->adjustStock($claim->claim_warehouse_id, $claim->product_id, 1);
        }

        if ($claim->claim_type === 'item_return') {
            // Subtract from original warehouse
            if (isset($claim->original_warehouse_id)) {
                $this->adjustStock($claim->original_warehouse_id, $claim->product_id, -1);
            }
        } elseif ($claim->claim_type === 'credit_note') {
            // 2. Replacement Item (Credit Note)
            if ($claim->replacement_product_id && isset($claim->replacement_from_warehouse_id)) {
                $this->adjustStock($claim->replacement_from_warehouse_id, $claim->replacement_product_id, -1);
            }
        } elseif ($claim->claim_type === 'claim_hold') {
            // 3. Handle Claim Hold (Reservation) - prevent duplicate creation
            StockHold::updateOrCreate(
                [
                    'remarks' => 'Reserved via Customer Claim Hold: ' . $claim->claim_no,
                ],
                [
                    'entry_date'   => $claim->entry_date,
                    'entry_time'   => $claim->entry_time,
                    'party_type'   => $claim->party_type,
                    'party_id'     => $claim->party_id,
                    'warehouse_id' => $claim->original_warehouse_id ?? $claim->claim_warehouse_id,
                    'product_id'   => $claim->product_id,
                    'hold_qty'     => 1,
                    'status'       => 0,
                    'meta'         => ['claim_id' => $claim->id, 'claim_no' => $claim->claim_no]
                ]
            );
        }
    }

    private function adjustStock($warehouseId, $productId, $qty)
    {
        app(\App\Services\StockService::class)->adjust((int) $productId, $warehouseId, (float) $qty);
    }

    public function resolveDefaultCashAccountId($claim = null, $userGroups = null)
    {
        if ($claim && $claim->cash_account_id) {
            return $claim->cash_account_id;
        }

        $groups = [];
        if ($claim && !empty($claim->user_group_ids)) {
            $groups = is_array($claim->user_group_ids) ? $claim->user_group_ids : (json_decode($claim->user_group_ids, true) ?? []);
        } elseif (!empty($userGroups)) {
            $groups = $userGroups;
        } elseif (auth()->check()) {
            $groups = auth()->user()->userGroups->pluck('id')->toArray();
        }

        $account = Account::withoutGlobalScopes()
            ->where(function($q) {
                $q->where('head_id', 50000)->orWhereHas('head', fn($h) => $h->where('name', 'CASH'));
            })
            ->where(function($q) use ($groups) {
                if (!empty($groups)) {
                    foreach ($groups as $gid) {
                        $q->orWhereJsonContains('user_group_ids', (string)$gid)
                          ->orWhereJsonContains('user_group_ids', (int)$gid);
                    }
                }
            })
            ->orderByRaw("CASE WHEN title LIKE '%Counter Cash%' THEN 1 WHEN title LIKE '%CASH KHI%' THEN 2 ELSE 3 END")
            ->first();

        return $account ? $account->id : 50005;
    }

    public function resolveDefaultIncomeAccountId($claim = null, $userGroups = null)
    {
        if ($claim && $claim->income_account_id) {
            return $claim->income_account_id;
        }

        $groups = [];
        if ($claim && !empty($claim->user_group_ids)) {
            $groups = is_array($claim->user_group_ids) ? $claim->user_group_ids : (json_decode($claim->user_group_ids, true) ?? []);
        } elseif (!empty($userGroups)) {
            $groups = $userGroups;
        } elseif (auth()->check()) {
            $groups = auth()->user()->userGroups->pluck('id')->toArray();
        }

        $account = Account::withoutGlobalScopes()
            ->where('title', 'like', '%Claim Income%')
            ->where(function($q) use ($groups) {
                if (!empty($groups)) {
                    foreach ($groups as $gid) {
                        $q->orWhereJsonContains('user_group_ids', (string)$gid)
                          ->orWhereJsonContains('user_group_ids', (int)$gid);
                    }
                }
            })
            ->first();

        return $account ? $account->id : 70007;
    }

    public function printThermal($id)
    {
        $claim = CustomerClaim::with([
            'party',
            'vendor',
            'customer',
            'product',
            'warehouse',
            'originalWarehouse',
            'replacementProduct',
            'replacementFromWarehouse',
            'creator',
        ])->findOrFail($id);

        return view('admin_panel.customer_claims.print_thermal', compact('claim'));
    }
}
