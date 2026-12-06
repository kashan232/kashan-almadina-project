<?php

namespace App\Http\Controllers;

use App\Services\PartyLedgerService;
use App\Models\ClaimCreditNote;
use App\Models\ClaimCreditNoteItem;
use App\Models\ClaimAcceptanceItem;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\Vendor;
use App\Models\Customer;
use App\Models\AccountHead;
use App\Models\WarehouseStock;
use App\Models\VendorLedger;
use App\Models\CustomerLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ClaimCreditNoteController extends Controller
{
    public function index(Request $request)
    {
        $params = $request->all();
        if (!isset($params['claim_type'])) {
            $params['claim_type'] = 'credit';
        }
        return redirect()->route('claim-item-receipt.index', $params);
    }

    public function create()
    {
        $voucherNo = ClaimCreditNote::generateVoucherNo();
        $warehouses = Warehouse::orderBy('warehouse_name')->get();
        $AccountHeads = AccountHead::where('status', 1)->get();
        $products = Product::select('id', 'name')->orderBy('name')->get();
        return view('admin_panel.claim_credit_note.create', compact('voucherNo', 'warehouses', 'AccountHeads', 'products'));
    }

    public function edit($id)
    {
        $creditVoucher = ClaimCreditNote::with(['items.product', 'whtAccount'])->findOrFail($id);
        if ($creditVoucher->status === 'Posted') {
            return redirect()->route('claim-item-receipt.index')->with('error', 'Posted vouchers cannot be edited.');
        }
        $warehouses = Warehouse::orderBy('warehouse_name')->get();
        $companyWarehouses = Warehouse::withoutGlobalScope('exclude_claims')->where('claim_type', 'company')->orderBy('warehouse_name')->get();
        $AccountHeads = AccountHead::where('status', 1)->get();
        $products = Product::select('id', 'name')->orderBy('name')->get();
        return view('admin_panel.claim_item_receipt.create', compact('creditVoucher', 'warehouses', 'companyWarehouses', 'AccountHeads', 'products'));
    }

    public function show($id)
    {
        $creditVoucher = ClaimCreditNote::with(['items.product.brandRelation', 'vendor', 'customer', 'whtAccount'])->findOrFail($id);
        $warehouses = Warehouse::orderBy('warehouse_name')->get();
        $companyWarehouses = Warehouse::withoutGlobalScope('exclude_claims')->where('claim_type', 'company')->orderBy('warehouse_name')->get();
        $AccountHeads = AccountHead::where('status', 1)->get();
        $products = Product::select('id', 'name')->orderBy('name')->get();
        $viewMode = true;

        return view('admin_panel.claim_item_receipt.create', compact('creditVoucher', 'warehouses', 'companyWarehouses', 'AccountHeads', 'products', 'viewMode'));
    }

    public function fetchByBTR(Request $request)
    {
        $btr = $request->btr;
        $items = ClaimAcceptanceItem::with(['product:id,name,brand_id', 'product.brandRelation', 'product.latestPrice'])
            ->where('btr_no', $btr)
            ->where('status', 'Posted')
            ->get();

        if ($items->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'No items found for this BTR# or Acceptance not Posted.']);
        }

        $data = $items->map(function($item) {
            $product = $item->product;
            $priceInfo = $product->latestPrice;
            return [
                'product_id' => $item->product_id,
                'product_name' => $product->name ?? 'N/A',
                'brand_name' => $product->brandRelation->brand_name ?? '-',
                'price' => (float) ($priceInfo->purchase_net_amount ?? 0),
                'retail_price' => (float) ($priceInfo->purchase_retail_price ?? ($priceInfo->sale_retail_price ?? 0)),
                'quantity' => $item->quantity,
                'btr_no' => $item->btr_no
            ];
        });

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function ajaxSave(Request $request)
    {
        $id = $request->id;
        $status = $request->action === 'post' ? 'Posted' : 'Draft';
        
        $rules = [
            'date'              => 'required|date',
            'from_warehouse_id' => 'required',
            'to_warehouse_id'   => 'nullable',
            'party_type'        => 'required',
            'party_id'          => 'required',
            'product_id'        => 'required|array',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()], 422);
        }

        try {
            DB::beginTransaction();

            $voucher = $id ? ClaimCreditNote::with('items')->find($id) : null;
            if (!$voucher) {
                $voucher = new ClaimCreditNote();
            }

            $wasPosted = $voucher->exists && $voucher->status === 'Posted';
            if ($wasPosted) {
                $status = 'Posted';
                // Reverse previous posted stock, party ledger, and WHT impact before updating
                if ($voucher->from_warehouse_id) {
                    foreach ($voucher->items as $oldItem) {
                        $this->adjustStock($voucher->from_warehouse_id, $oldItem->product_id, (float) $oldItem->quantity);
                    }
                }
                $oldAmount = (float) $voucher->net_total;
                if ($oldAmount > 0 && $voucher->party_id) {
                    app(PartyLedgerService::class)->postClaimCredit(
                        $voucher->party_type ?? 'customer',
                        (int) $voucher->party_id,
                        $oldAmount,
                        $voucher->date ?? now()->toDateString(),
                        'Reversal CIR: ' . $voucher->voucher_no
                    );
                }
                if ((float) ($voucher->wht_amount ?? 0) > 0 && $voucher->wht_account_id) {
                    $whtAccount = \App\Models\Account::find($voucher->wht_account_id);
                    if ($whtAccount) {
                        $whtAccount->current_balance = ($whtAccount->current_balance ?? 0) + (float) $voucher->wht_amount;
                        $whtAccount->save();
                    }
                }
            }

            // If converting from ClaimItemReceipt to ClaimCreditNote, cleanup old ClaimItemReceipt
            if ($request->original_id && $request->original_type === 'receipt') {
                $oldReceipt = \App\Models\ClaimItemReceipt::find($request->original_id);
                if ($oldReceipt) {
                    if ($oldReceipt->status === 'Posted') {
                        return response()->json(['success' => false, 'message' => 'Cannot convert a posted Item Receipt.'], 422);
                    }
                    \App\Models\ClaimItemReceiptItem::where('claim_item_receipt_id', $oldReceipt->id)->delete();
                    $oldReceipt->delete();
                }
            }

            if (!$id) {
                $voucher->voucher_no = ClaimCreditNote::generateVoucherNo();
            }
            
            $voucher->date              = $request->date;
            $voucher->entry_date        = $request->entry_date ?? date('Y-m-d');
            $voucher->entry_time        = $request->entry_time ?? date('H:i');
            $voucher->do_no             = $request->do_no;
            $voucher->do_date           = $request->do_date;
            $voucher->party_type        = $request->party_type;
            $voucher->party_id          = $request->party_id;
            $voucher->from_warehouse_id = $request->from_warehouse_id;
            $voucher->to_warehouse_id   = $request->to_warehouse_id;
            $voucher->subtotal          = $request->subtotal;
            $voucher->total_discount    = $request->total_discount;
            $voucher->wht_percent       = $request->wht_percent;
            $voucher->wht_amount        = $request->wht_amount;
            $voucher->wht_account_id    = $request->wht_account_id;
            $voucher->wht_type          = $request->wht_type ?? 'percent';
            $voucher->net_total         = $request->net_total;
            $voucher->remarks           = $request->remarks;
            $voucher->status            = $status;
            $voucher->created_by        = auth()->id();
            $voucher->save();

            if ($id) {
                ClaimCreditNoteItem::where('claim_credit_note_id', $id)->delete();
            }

            foreach ($request->product_id as $index => $pid) {
                $qty = (float)($request->qty[$index] ?? $request->quantity[$index] ?? 0);
                if ($qty <= 0) continue;

                $price = (float)($request->price[$index] ?? 0);
                $retail = (float)($request->retail_price[$index] ?? 0);
                $disc_pct = (float)($request->discount_percent[$index] ?? 0);
                $disc_amt = (float)($request->discount_amount[$index] ?? 0);
                $line_total = (float)($request->line_total[$index] ?? 0);

                ClaimCreditNoteItem::create([
                    'claim_credit_note_id' => $voucher->id,
                    'product_id'           => $pid,
                    'btr_no'               => $request->btr_no[$index] ?? null,
                    'price'                => $price,
                    'retail_price'         => $retail,
                    'discount_percent'     => $disc_pct,
                    'discount_amount'      => $disc_amt,
                    'quantity'             => $qty,
                    'amount'               => $qty * $price,
                    'line_total'           => $line_total,
                    'status'               => $status
                ]);

                if ($status === 'Posted') {
                    // Deduct from Company Claim Stock (-) Cr
                    if ($voucher->from_warehouse_id) {
                        $this->adjustStock($voucher->from_warehouse_id, $pid, -$qty);
                    }
                }
            }

            if ($status === 'Posted') {
                // 2. Ledger Adjustment
                $this->updateLedger($voucher);
            }

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Claim Credit Note ' . ($status == 'Posted' ? 'Posted' : 'Saved') . ' successfully.',
                'id'      => $voucher->id,
                'status'  => $status
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function post($id)
    {
        try {
            DB::beginTransaction();
            $voucher = ClaimCreditNote::with('items')->findOrFail($id);
            if ($voucher->status === 'Posted') return back()->with('error', 'Already posted.');

            $voucher->update(['status' => 'Posted']);
            foreach ($voucher->items as $item) {
                $item->update(['status' => 'Posted']);
                if ($voucher->from_warehouse_id) {
                    $this->adjustStock($voucher->from_warehouse_id, $item->product_id, -$item->quantity);
                }
            }

            $this->updateLedger($voucher);

            DB::commit();
            return back()->with('success', 'Claim Credit Note Posted and Ledger updated.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', $e->getMessage());
        }
    }

    public function print($id)
    {
        $voucher = ClaimCreditNote::with(['items.product', 'vendor', 'customer', 'fromWarehouse', 'toWarehouse'])->findOrFail($id);
        return view('admin_panel.claim_credit_note.print', compact('voucher'));
    }

    public function destroy($id)
    {
        $voucher = ClaimCreditNote::findOrFail($id);
        if ($voucher->status === 'Posted') {
            return back()->with('error', 'Posted credit notes cannot be deleted.');
        }
        $voucher->items()->delete();
        $voucher->delete();
        return back()->with('success', 'Claim Credit Note deleted successfully.');
    }

    private function adjustStock($warehouseId, $productId, $qty)
    {
        app(\App\Services\StockService::class)->adjust((int) $productId, $warehouseId, (float) $qty);
    }

    private function updateLedger($voucher)
    {
        $amount = (float) $voucher->net_total;
        if ($amount <= 0) {
            return;
        }

        app(PartyLedgerService::class)->postClaimDebit(
            $voucher->party_type ?? 'customer',
            (int) $voucher->party_id,
            $amount,
            $voucher->date ?? now()->toDateString(),
            'CIR: ' . $voucher->voucher_no
        );

        // Update WHT account balance (Credit decreases Asset/Expense balance)
        if ((float)($voucher->wht_amount ?? 0) > 0 && $voucher->wht_account_id) {
            $whtAccount = \App\Models\Account::find($voucher->wht_account_id);
            if ($whtAccount) {
                $whtAccount->current_balance = ($whtAccount->current_balance ?? 0) - (float)$voucher->wht_amount;
                $whtAccount->save();
            }
        }
    }
}
