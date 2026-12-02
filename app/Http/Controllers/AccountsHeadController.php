<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountHead;
use App\Models\PurchaseAccountAllocaations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\UserGroup;
use App\Models\User;
use App\Support\ModuleIdSequence;
use App\Rules\GlobalUniqueName;

class AccountsHeadController extends Controller
{
    public function index()
    {
        $query = Account::withInactive()->with('head');
        $isAdmin = Auth::user()->roles->pluck('name')->contains('Admin') || Auth::id() == 1;
        
        if (!$isAdmin) {
            $userId = Auth::id();
            $userGroupIds = Auth::user()->userGroups()->pluck('user_groups.id')->toArray();
            
            $query->where(function($q) use ($userId, $userGroupIds) {
                $q->where('created_by', $userId);
                if (!empty($userGroupIds)) {
                    foreach ($userGroupIds as $groupId) {
                        $q->orWhereJsonContains('user_group_ids', (string)$groupId);
                    }
                }
             });
        } else {
            if (request('created_by')) {
                $query->where('created_by', request('created_by'));
            }
        }

        if (request()->filled('head_id')) {
            $query->where('head_id', request('head_id'));
        }

        if (request()->filled('status')) {
            $query->where('status', request('status'));
        }

        if (request()->filled('user_group_id')) {
            $groupId = (string) request('user_group_id');
            $query->where(function($q) use ($groupId) {
                $q->whereJsonContains('user_group_ids', $groupId)
                  ->orWhereJsonContains('user_group_ids', (int)$groupId);
            });
        }

        $heads = AccountHead::withInactive()
            ->orderByRaw('CASE WHEN id >= ? THEN 0 ELSE 1 END', [ModuleIdSequence::ACCOUNT_HEAD_MIN])
            ->orderBy('id')
            ->get();
        $activeHeads = AccountHead::query()
            ->orderByRaw('CASE WHEN id >= ? THEN 0 ELSE 1 END', [ModuleIdSequence::ACCOUNT_HEAD_MIN])
            ->orderBy('id')
            ->get();
        $userGroups = UserGroup::all()->keyBy('id');
        $users = User::all();
        $nextHeadId = ModuleIdSequence::peekNextMainHeadId();

        $accounts = $query->orderBy('head_id')->orderBy('account_code')->get();

        // Calculate dynamic Closing Balance matching General Ledger logic
        $glController = app(\App\Http\Controllers\GeneralLedgerController::class);
        foreach ($accounts as $acc) {
            $open = (float)($acc->opening_balance ?? 0);
            $txs = $glController->fetchTransactions('account', $acc->id, '2000-01-01', '2099-12-31');
            $totDr = 0;
            $totCr = 0;
            foreach ($txs as $t) {
                $totDr += (float)($t['debit'] ?? 0);
                $totCr += (float)($t['credit'] ?? 0);
            }
            $acc->current_balance = $open + $totDr - $totCr;
        }

        return view('admin_panel.chart_of_accounts', compact(
            'accounts',
            'heads',
            'activeHeads',
            'nextHeadId',
            'isAdmin',
            'userGroups',
            'users'
        ));
    }

    public function bulkAction(Request $request)
    {
        $request->validate([
            'account_ids' => 'required|array|min:1',
            'action' => 'required|string',
        ]);

        $ids = $request->input('account_ids', []);
        $action = $request->input('action');

        if ($action === 'activate') {
            Account::withInactive()
                ->withoutGlobalScope(\App\Scopes\GroupIsolationScope::class)
                ->whereIn('id', $ids)
                ->update(['status' => 1]);
            return redirect()->back()->with('success', count($ids) . ' account(s) activated successfully.');
        }

        if ($action === 'deactivate') {
            Account::withInactive()
                ->withoutGlobalScope(\App\Scopes\GroupIsolationScope::class)
                ->whereIn('id', $ids)
                ->update(['status' => 0]);
            return redirect()->back()->with('success', count($ids) . ' account(s) disabled successfully.');
        }

        if ($action === 'assign_groups') {
            $groups = $request->input('user_group_ids', []);
            $groupIds = !empty($groups) ? array_values(array_map('strval', $groups)) : null;

            $accounts = Account::withInactive()
                ->withoutGlobalScope(\App\Scopes\GroupIsolationScope::class)
                ->whereIn('id', $ids)
                ->get();

            foreach ($accounts as $acc) {
                $acc->user_group_ids = $groupIds;
                $acc->save();
            }

            return redirect()->back()->with('success', count($ids) . ' account(s) updated with user groups.');
        }

        return redirect()->back()->with('error', 'Invalid action.');
    }

    public function getNextAccountCode($headId)
    {
        return response()->json([
            'code' => Account::generateAccountCode((int) $headId),
        ]);
    }

    public function purcahse_account_allocation(Request $request)
    {
        $query = PurchaseAccountAllocaations::with(['head', 'account', 'purchase']);

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        $histories = $query->latest()->get();

        return view('admin_panel.purcahse_account_allocation', compact('histories'));
    }

    public function storeHead(Request $request)
    {
        $request->validate([
            'name' => ['required', 'string', 'max:100', new GlobalUniqueName('account_heads', $request->head_id)],
            'head_id' => 'nullable|exists:account_heads,id',
            'status' => 'nullable|in:on',
        ]);

        $status = $request->status === 'on' ? 1 : 0;

        if ($request->filled('head_id')) {
            AccountHead::where('id', $request->head_id)->update([
                'name' => $request->name,
                'status' => $status,
            ]);
            $message = 'Head updated successfully.';

            return redirect()->route('view_all')->with('success', $message);
        }

        $head = AccountHead::create([
            'name' => $request->name,
            'status' => $status,
        ]);
        $message = 'Head added successfully.';

        return redirect()->route('view_all')->with('success', $message);
    }

    public function deleteHead($id)
    {
        $head = AccountHead::find($id);
        if (!$head) {
            return redirect()->route('view_all')->with('error', 'Head not found.');
        }

        // Check if any Sub-Accounts are linked to this head
        $linkedAccountsCount = Account::withInactive()
            ->withoutGlobalScope(\App\Scopes\GroupIsolationScope::class)
            ->where('head_id', $id)
            ->count();

        if ($linkedAccountsCount > 0) {
            return redirect()->route('view_all')->with('error', "Cannot delete Head '{$head->name}'. There are {$linkedAccountsCount} account(s) attached to this head.");
        }

        // Check if referenced in purchase allocations
        $linkedAllocations = DB::table('purchase_account_allocaations')->where('head_id', $id)->count();
        if ($linkedAllocations > 0) {
            return redirect()->route('view_all')->with('error', "Cannot delete Head '{$head->name}'. It is used in Purchase Account Allocations.");
        }

        $head->delete();
        return redirect()->route('view_all')->with('success', "Account Head '{$head->name}' deleted successfully.");
    }


    public function storeAccount(Request $request)
    {
        if ($request->has('opening_balance')) {
            $rawOb = $request->input('opening_balance');
            $cleanOb = (is_null($rawOb) || $rawOb === '') ? 0 : (float) str_replace(',', '', (string) $rawOb);
            $request->merge(['opening_balance' => $cleanOb]);
        }

        $request->validate([
            'id'              => 'nullable|integer',
            'head_id'         => 'required|exists:account_heads,id',
            'title'           => ['required', 'string', 'max:150', new GlobalUniqueName('accounts', $request->id)],
            'opening_balance' => 'nullable|numeric',
            'status'          => 'nullable|in:on',
            'user_group_ids'  => 'nullable|array',
        ]);


        $status = $request->status === 'on' ? 1 : 0;
        $groupIds = !empty($request->user_group_ids) ? array_values($request->user_group_ids) : null;

        // EDIT: an explicit id targets one existing account. Update that exact
        // record so assigning extra groups never spawns a duplicate account.
        if ($request->filled('id')) {
            $account = Account::withInactive()
                ->withoutGlobalScope(\App\Scopes\GroupIsolationScope::class)
                ->find($request->id);

            if (!$account) {
                return redirect()->route('view_all')->with('error', 'Account not found.');
            }

            $oldOb = (float)$account->opening_balance;
            $newOb = (float)($request->opening_balance ?? 0);
            $diff = $newOb - $oldOb;

            $account->update([
                'head_id'         => $request->head_id,
                'title'           => $request->title,
                'opening_balance' => $newOb,
                'current_balance' => (float)$account->current_balance + $diff,
                'status'          => $status,
                'user_group_ids'  => $groupIds,
            ]);

            return redirect()->route('view_all')->with('success', 'Account updated successfully.');
        }

        // CREATE: always mint a fresh, collision-free code server-side.
        $accountCode = Account::generateAccountCode((int) $request->head_id);
        $ob = (float)($request->opening_balance ?? 0);

        Account::create([
            'head_id'         => $request->head_id,
            'account_code'    => $accountCode,
            'title'           => $request->title,
            'type'            => 'Debit',
            'opening_balance' => $ob,
            'current_balance' => $ob,
            'status'          => $status,
            'user_group_ids'  => $groupIds,
            'created_by'      => Auth::id(),
        ]);

        return redirect()->route('view_all')->with('success', 'Account saved successfully.');
    }

    public function bulkUpdateOpeningBalances(Request $request)
    {
        $request->validate([
            'balances' => 'required|array',
            'balances.*' => 'nullable|string',
        ]);

        DB::transaction(function () use ($request) {
            foreach ($request->input('balances', []) as $accountId => $rawBalance) {
                $account = Account::withInactive()
                    ->withoutGlobalScope(\App\Scopes\GroupIsolationScope::class)
                    ->find($accountId);

                if ($account) {
                    $cleanBalance = (is_null($rawBalance) || trim((string)$rawBalance) === '') ? 0.00 : (float) str_replace(',', '', (string) $rawBalance);
                    $oldOb = (float) $account->opening_balance;
                    $diff = $cleanBalance - $oldOb;

                    $account->opening_balance = $cleanBalance;
                    $account->current_balance = (float) $account->current_balance + $diff;
                    $account->save();
                }
            }
        });

        return redirect()->route('view_all')->with('success', 'All account opening balances updated successfully.');
    }

    public function auditIndex(Request $request)
    {
        @set_time_limit(300);
        @ini_set('max_execution_time', '300');

        $startDate = $request->start_date ?? '2020-01-01';
        $endDate = $request->end_date ?? date('Y-m-d');
        $onlyDiff = $request->boolean('only_diff');

        $query = Account::withInactive()->with('head');
        $isAdmin = Auth::user()->roles->pluck('name')->contains('Admin') || Auth::id() == 1;

        if (!$isAdmin) {
            $userId = Auth::id();
            $userGroupIds = Auth::user()->userGroups()->pluck('user_groups.id')->toArray();
            $query->where(function ($q) use ($userId, $userGroupIds) {
                $q->where('created_by', $userId);
                if (!empty($userGroupIds)) {
                    foreach ($userGroupIds as $groupId) {
                        $q->orWhereJsonContains('user_group_ids', (string) $groupId)
                          ->orWhereJsonContains('user_group_ids', (int) $groupId);
                    }
                }
            });
        } else {
            if ($request->filled('created_by')) {
                $query->where('created_by', $request->created_by);
            }
        }

        if ($request->filled('head_id')) {
            $query->where('head_id', $request->head_id);
        }

        if ($request->filled('group_id')) {
            $groupId = $request->group_id;
            $query->where(function ($q) use ($groupId) {
                $q->whereJsonContains('user_group_ids', (string) $groupId)
                  ->orWhereJsonContains('user_group_ids', (int) $groupId);
            });
        }

        if ($request->filled('account_name')) {
            $term = $request->account_name;
            $query->where(function ($q) use ($term) {
                $q->where('title', 'like', '%' . $term . '%')
                  ->orWhere('account_code', 'like', '%' . $term . '%');
            });
        }

        $accounts = $query->orderBy('head_id')->orderBy('account_code')->get();
        $heads = AccountHead::withInactive()->orderBy('id')->get();
        $userGroups = UserGroup::all();
        $users = User::all();
        $glController = app(\App\Http\Controllers\GeneralLedgerController::class);

        $auditRows = [];
        foreach ($accounts as $acc) {
            $opening = (float) $glController->calculateOpeningBalance('account', $acc->id, $startDate);
            $txns = $glController->fetchTransactions('account', $acc->id, $startDate, $endDate);

            $txnDebits = 0.0;
            $txnCredits = 0.0;

            $rvDr = 0.0; $rvCr = 0.0;
            $pvDr = 0.0; $pvCr = 0.0;
            $ivDr = 0.0; $ivCr = 0.0;
            $evDr = 0.0; $evCr = 0.0;
            $jvDr = 0.0; $jvCr = 0.0;
            $avDr = 0.0; $avCr = 0.0;
            $otherDr = 0.0; $otherCr = 0.0;

            foreach ($txns as $t) {
                $debit = (float) ($t['debit'] ?? 0);
                $credit = (float) ($t['credit'] ?? 0);
                $txnDebits += $debit;
                $txnCredits += $credit;

                $ref = strtoupper((string) ($t['ref'] ?? ''));

                if ($ref === 'RV') {
                    $rvDr += $debit;
                    $rvCr += $credit;
                } elseif ($ref === 'PV') {
                    $pvDr += $debit;
                    $pvCr += $credit;
                } elseif ($ref === 'IV') {
                    $ivDr += $debit;
                    $ivCr += $credit;
                } elseif ($ref === 'EV' || $ref === 'VO') {
                    $evDr += $debit;
                    $evCr += $credit;
                } elseif ($ref === 'JV') {
                    $jvDr += $debit;
                    $jvCr += $credit;
                } elseif ($ref === 'AV') {
                    $avDr += $debit;
                    $avCr += $credit;
                } else {
                    $otherDr += $debit;
                    $otherCr += $credit;
                }
            }

            $calculatedTrueBalance = $opening
                + ($rvDr + $pvDr + $ivDr + $evDr + $jvDr + $avDr + $otherDr)
                - ($rvCr + $pvCr + $ivCr + $evCr + $jvCr + $avCr + $otherCr);

            $glBalance = $opening + $txnDebits - $txnCredits;
            $savedBalance = (float) ($acc->current_balance ?? 0);
            $diff = $calculatedTrueBalance - $savedBalance;

            if ($onlyDiff && abs($diff) < 0.01) {
                continue;
            }

            $auditRows[] = [
                'id' => $acc->id,
                'account_code' => $acc->account_code,
                'head_name' => $acc->head->name ?? '-',
                'title' => $acc->title,
                'opening' => $opening,
                'rv_dr' => $rvDr, 'rv_cr' => $rvCr,
                'pv_dr' => $pvDr, 'pv_cr' => $pvCr,
                'iv_dr' => $ivDr, 'iv_cr' => $ivCr,
                'ev_dr' => $evDr, 'ev_cr' => $evCr,
                'jv_dr' => $jvDr, 'jv_cr' => $jvCr,
                'av_dr' => $avDr, 'av_cr' => $avCr,
                'other_dr' => $otherDr, 'other_cr' => $otherCr,
                'calc_balance' => $calculatedTrueBalance,
                'saved_balance' => $savedBalance,
                'gl_balance' => $glBalance,
                'diff' => $diff,
            ];
        }

        return view('admin_panel.accounts_audit', compact(
            'auditRows',
            'startDate',
            'endDate',
            'heads',
            'userGroups',
            'users',
            'isAdmin',
            'onlyDiff'
        ));
    }

    public function syncBalances(Request $request)
    {
        @set_time_limit(300);
        @ini_set('max_execution_time', '300');

        $gl = app(\App\Http\Controllers\GeneralLedgerController::class);
        $accounts = Account::withInactive()->get();
        $syncedCount = 0;

        foreach ($accounts as $acc) {
            $open = (float) ($acc->opening_balance ?? 0);
            $txs = $gl->fetchTransactions('account', $acc->id, '2000-01-01', '2099-12-31');
            $totDr = 0.0;
            $totCr = 0.0;
            foreach ($txs as $t) {
                $totDr += (float) ($t['debit'] ?? 0);
                $totCr += (float) ($t['credit'] ?? 0);
            }
            $trueBal = round($open + $totDr - $totCr, 2);

            $storedBal = round((float) ($acc->current_balance ?? 0), 2);
            $attrs = $acc->getAttributes();
            $hasTotDr = array_key_exists('total_debit', $attrs);
            $hasTotCr = array_key_exists('total_credit', $attrs);

            $needsUpdate = abs($trueBal - $storedBal) > 0.01
                || ($hasTotDr && abs(round($totDr, 2) - round((float) ($acc->total_debit ?? 0), 2)) > 0.01)
                || ($hasTotCr && abs(round($totCr, 2) - round((float) ($acc->total_credit ?? 0), 2)) > 0.01);

            if ($needsUpdate) {
                if ($hasTotDr) {
                    $acc->total_debit = round($totDr, 2);
                }
                if ($hasTotCr) {
                    $acc->total_credit = round($totCr, 2);
                }
                $acc->current_balance = $trueBal;
                $acc->save();
                $syncedCount++;
            }
        }

        return back()->with('success', "All account balances synced with General Ledger! ({$syncedCount} accounts updated)");
    }
}
