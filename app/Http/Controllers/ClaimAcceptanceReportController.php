<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Models\Category;
use App\Models\ClaimAcceptanceItem;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Subcategory;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Vendor;
use App\Models\Warehouse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ClaimAcceptanceReportController extends Controller
{
    private function shouldApplyFilter(array $selected, int $total): bool
    {
        return !empty($selected) && ($total === 0 || count($selected) < $total);
    }

    private function applyDateFilter($query, ?string $from_date, ?string $to_date, string $column = 'date'): void
    {
        if (!empty($from_date)) {
            $query->whereDate($column, '>=', $from_date);
        }
        if (!empty($to_date)) {
            $query->whereDate($column, '<=', $to_date);
        }
    }

    public function index()
    {
        $user = auth()->user();
        $isAdmin = !$user || $user->roles->pluck('name')->contains('Admin') || $user->id == 1;

        $userGroups = UserGroup::orderBy('group_name')
            ->when(!$isAdmin, function ($q) use ($user) {
                $groupIds = $user ? $user->userGroups()->pluck('user_groups.id')->toArray() : [];
                $q->whereIn('id', $groupIds);
            })
            ->get();
        $users = User::with('userGroups')->orderBy('name')->get();
        $claimFromWarehouses = Warehouse::withoutGlobalScopes()
            ->where('claim_type', 'customer')
            ->orderBy('warehouse_name')
            ->get();
        $acceptInWarehouses = Warehouse::withoutGlobalScopes()
            ->where('claim_type', 'company')
            ->orderBy('warehouse_name')
            ->get();
        $categories = Category::orderBy('name')->get();
        $subcategories = Subcategory::orderBy('name')->get();
        $brands = Brand::orderBy('name')->get();
        $products = Product::orderBy('name')->get();
        $customers = Customer::orderBy('customer_name')->get();
        $vendors = Vendor::orderBy('name')->get();
        $shopGroupIds = $userGroups->where('allow_shop', 1)->pluck('id')->implode(',');

        return view('admin_panel.reports.claim_acceptance.index', compact(
            'userGroups',
            'users',
            'claimFromWarehouses',
            'acceptInWarehouses',
            'categories',
            'subcategories',
            'brands',
            'products',
            'customers',
            'vendors',
            'shopGroupIds'
        ));
    }

    public function preview(Request $request)
    {
        $from_date = $request->from_date;
        $to_date = $request->to_date;
        $grouped = $this->fetchReportLines($request)->groupBy('claim_acceptance_id');

        return view('admin_panel.reports.claim_acceptance.preview', compact('grouped', 'from_date', 'to_date'));
    }

    public function exportPdf(Request $request)
    {
        ini_set('memory_limit', '512M');
        ini_set('max_execution_time', '300');

        $from_date = $request->from_date;
        $to_date = $request->to_date;
        $grouped = $this->fetchReportLines($request)->groupBy('claim_acceptance_id');
        $filename = "Claim_Acceptance_Report_{$from_date}_to_{$to_date}.pdf";

        $pdf = Pdf::loadView('admin_panel.reports.claim_acceptance.pdf', compact('grouped', 'from_date', 'to_date'))
            ->setPaper('a4', 'landscape')
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', false);

        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->get_font('Helvetica', 'normal');
        $canvas->page_text(
            $canvas->get_width() - 65,
            $canvas->get_height() - 16,
            'Page {PAGE_NUM} of {PAGE_COUNT}',
            $font,
            7.5,
            [0.2, 0.2, 0.2]
        );

        return $pdf->download($filename);
    }

    private function fetchReportLines(Request $request): Collection
    {
        $user_groups = $request->user_group ?? [];
        $officers = $request->sales_officer ?? [];
        $claimFromWarehouses = $request->claim_from_warehouse ?? [];
        $acceptInWarehouses = $request->accept_in_warehouse ?? [];
        $categories = $request->category ?? [];
        $subcategories = $request->subcategory ?? [];
        $brands = $request->brand ?? [];
        $items = $request->item ?? [];
        $partyTypes = $request->party_type ?? [];
        $parties = $request->party ?? [];
        $voucherNo = $request->voucher_no;
        $btrNo = $request->btr_no;
        $from_date = $request->from_date;
        $to_date = $request->to_date;

        $totalGroups = UserGroup::count();
        $totalUsers = User::count();
        $totalClaimFromWarehouses = Warehouse::withoutGlobalScopes()->where('claim_type', 'customer')->count();
        $totalAcceptInWarehouses = Warehouse::withoutGlobalScopes()->where('claim_type', 'company')->count();
        $totalCategories = Category::count();
        $totalSubcategories = Subcategory::count();
        $totalBrands = Brand::count();
        $totalProducts = Product::count();
        $totalPartyTypes = 3;
        $totalParties = Customer::count() + Vendor::count();

        $query = ClaimAcceptanceItem::with([
            'product',
            'voucher.vendor',
            'voucher.customer',
            'voucher.fromWarehouse',
            'voucher.toWarehouse',
        ])->whereHas('voucher', function ($q) use (
            $user_groups,
            $officers,
            $claimFromWarehouses,
            $acceptInWarehouses,
            $partyTypes,
            $parties,
            $voucherNo,
            $from_date,
            $to_date,
            $totalGroups,
            $totalUsers,
            $totalClaimFromWarehouses,
            $totalAcceptInWarehouses,
            $totalPartyTypes,
            $totalParties
        ) {
            $q->withoutGlobalScopes()->where('status', 'Posted');
            $this->applyDateFilter($q, $from_date, $to_date);

            if (!empty($voucherNo)) {
                $q->where(function ($sub) use ($voucherNo) {
                    $sub->where('voucher_no', 'like', "%{$voucherNo}%")
                        ->orWhere('voucher_no', 'like', '%' . ltrim($voucherNo, '0') . '%');
                });
            }

            if ($this->shouldApplyFilter($officers, $totalUsers)) {
                $q->whereIn('created_by', $officers);
            }

            if ($this->shouldApplyFilter($user_groups, $totalGroups)) {
                $q->where(function ($sub) use ($user_groups) {
                    foreach ($user_groups as $gid) {
                        $sub->orWhereJsonContains('user_group_ids', (string) $gid)
                            ->orWhereJsonContains('user_group_ids', (int) $gid);
                    }
                });
            }

            if ($this->shouldApplyFilter($claimFromWarehouses, $totalClaimFromWarehouses)) {
                $q->whereIn('from_warehouse_id', $claimFromWarehouses);
            }

            if ($this->shouldApplyFilter($acceptInWarehouses, $totalAcceptInWarehouses)) {
                $q->whereIn('to_warehouse_id', $acceptInWarehouses);
            }

            if ($this->shouldApplyFilter($partyTypes, $totalPartyTypes)) {
                $q->whereIn('party_type', $partyTypes);
            }

            if ($this->shouldApplyFilter($parties, $totalParties)) {
                $q->where(function ($sub) use ($parties) {
                    foreach ($parties as $party) {
                        if (!str_contains($party, ':')) {
                            continue;
                        }
                        [$type, $id] = explode(':', $party, 2);
                        $sub->orWhere(function ($sq) use ($type, $id) {
                            $sq->where('party_type', $type)->where('party_id', $id);
                        });
                    }
                });
            }
        });

        if (
            $this->shouldApplyFilter($categories, $totalCategories) ||
            $this->shouldApplyFilter($subcategories, $totalSubcategories) ||
            $this->shouldApplyFilter($brands, $totalBrands)
        ) {
            $query->whereHas('product', function ($p) use ($categories, $totalCategories, $subcategories, $totalSubcategories, $brands, $totalBrands) {
                if ($this->shouldApplyFilter($categories, $totalCategories)) {
                    $p->whereIn('category_id', $categories);
                }
                if ($this->shouldApplyFilter($subcategories, $totalSubcategories)) {
                    $p->whereIn('sub_category_id', $subcategories);
                }
                if ($this->shouldApplyFilter($brands, $totalBrands)) {
                    $p->whereIn('brand_id', $brands);
                }
            });
        }

        if ($this->shouldApplyFilter($items, $totalProducts)) {
            $query->whereIn('product_id', $items);
        }

        if (!empty($btrNo)) {
            $query->where(function ($sub) use ($btrNo) {
                $sub->where('btr_no', 'like', "%{$btrNo}%")
                    ->orWhere('btr_no', 'like', '%' . ltrim($btrNo, '0') . '%');
            });
        }

        return $query->get()->sortBy(function ($item) {
            $voucher = $item->voucher;

            return sprintf(
                '%s-%s',
                $voucher?->date ?? '',
                str_pad((string) ($voucher?->voucher_no ?? ''), 10, '0', STR_PAD_LEFT)
            );
        })->values();
    }
}
