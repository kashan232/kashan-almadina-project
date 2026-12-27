@extends('admin_panel.layout.app')

@section('content')
<div class="main-content">
    <div class="container-fluid p-3">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 border-bottom-0 d-flex justify-content-between align-items-center">
                <h4 class="mb-0 fw-bold" style="color: #0d47a1;">Claim Receipt / Credit Report Filters</h4>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="globalSelectAll">
                    <label class="form-check-label fw-bold text-danger" for="globalSelectAll" style="cursor:pointer;">
                        SELECT ALL FILTERS
                    </label>
                </div>
            </div>
            <div class="card-body pt-0">
                <form action="{{ route('reports.claim-item-receipt.preview') }}" method="POST" id="reportForm">
                    @csrf

                    <div class="filter-grid-container">
                        <div class="row g-1 mb-3">
                            <div class="col-md-1" style="min-width: 100px;">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="group-list"> Group
                                    </div>
                                    <div class="filter-list" id="group-list">
                                        @foreach($userGroups as $group)
                                            <div class="filter-item">
                                                <input type="checkbox" name="user_group[]" value="{{ $group->id }}">
                                                <span>{{ $group->group_name }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-1" style="min-width: 110px;">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="officer-list"> User
                                    </div>
                                    <div class="filter-list" id="officer-list">
                                        @foreach($users as $u)
                                            <div class="filter-item" data-groups="{{ $u->userGroups->pluck('id')->implode(',') }}">
                                                <input type="checkbox" name="sales_officer[]" value="{{ $u->id }}">
                                                <span>{{ $u->name }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-1" style="min-width: 110px;">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="deductfrom-list"> Deduct From
                                    </div>
                                    <div class="filter-list" id="deductfrom-list">
                                        @foreach($deductFromWarehouses as $w)
                                            <div class="filter-item" data-groups="{{ is_array($w->user_group_ids) ? implode(',', $w->user_group_ids) : '' }}">
                                                <input type="checkbox" name="from_warehouse[]" value="{{ $w->id }}">
                                                <span>{{ $w->warehouse_name }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-1" style="min-width: 110px;">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="addto-list"> Add To
                                    </div>
                                    <div class="filter-list" id="addto-list">
                                        <div class="filter-item">
                                            <input type="checkbox" name="to_warehouse[]" value="0">
                                            <span>Shop Stock</span>
                                        </div>
                                        @foreach($addToWarehouses as $w)
                                            <div class="filter-item" data-groups="{{ is_array($w->user_group_ids) ? implode(',', $w->user_group_ids) : '' }}">
                                                <input type="checkbox" name="to_warehouse[]" value="{{ $w->id }}">
                                                <span>{{ $w->warehouse_name }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <!-- Category -->
                            <div class="col-md-1">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="category-list"> Cat
                                    </div>
                                    <div class="filter-list" id="category-list">
                                        @foreach($categories as $cat)
                                            <div class="filter-item">
                                                <input type="checkbox" name="category[]" value="{{ $cat->id }}">
                                                <span>{{ $cat->name }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <!-- Sub-Category -->
                            <div class="col-md-1" style="min-width: 100px;">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="subcat-list"> Sub-Cat
                                    </div>
                                    <div class="filter-list" id="subcat-list">
                                        @foreach($subcategories as $sub)
                                            <div class="filter-item" data-category="{{ $sub->category_id }}">
                                                <input type="checkbox" name="subcategory[]" value="{{ $sub->id }}">
                                                <span>{{ $sub->name }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <!-- Brand -->
                            <div class="col-md-1" style="min-width: 100px;">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="brand-list"> Brand
                                    </div>
                                    <div class="filter-list" id="brand-list">
                                        @foreach($brands as $brand)
                                            <div class="filter-item">
                                                <input type="checkbox" name="brand[]" value="{{ $brand->id }}">
                                                <span>{{ $brand->name }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-2">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="item-list"> Item
                                    </div>
                                    <div class="p-1 bg-light border-bottom">
                                        <input type="text" class="form-control form-control-sm" id="itemSearch" placeholder="Search item..." style="height: 24px; font-size: 11px;">
                                    </div>
                                    <div class="filter-list" id="item-list">
                                        @foreach($products as $prod)
                                            <div class="filter-item" data-search="{{ strtolower($prod->name) }}">
                                                <input type="checkbox" name="item[]" value="{{ $prod->id }}">
                                                <span>{{ $prod->name }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-1" style="min-width: 90px;">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="partytype-list"> Type
                                    </div>
                                    <div class="filter-list" id="partytype-list">
                                        <div class="filter-item"><input type="checkbox" name="party_type[]" value="customer"><span>Customer</span></div>
                                        <div class="filter-item"><input type="checkbox" name="party_type[]" value="walkin"><span>Walk-in</span></div>
                                        <div class="filter-item"><input type="checkbox" name="party_type[]" value="vendor"><span>Vendor</span></div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-2" style="min-width: 130px;">
                                <div class="filter-column">
                                    <div class="filter-header">
                                        <input type="checkbox" class="select-all" data-target="party-list"> Party
                                    </div>
                                    <div class="p-1 bg-light border-bottom">
                                        <input type="text" class="form-control form-control-sm" id="partySearch" placeholder="Search party..." style="height: 24px; font-size: 11px;">
                                    </div>
                                    <div class="filter-list" id="party-list">
                                        @foreach($customers as $cust)
                                            <div class="filter-item"
                                                 data-search="{{ strtolower($cust->customer_name) }}"
                                                 data-party-type="customer"
                                                 data-groups="{{ is_array($cust->user_group_ids) ? implode(',', $cust->user_group_ids) : '' }}">
                                                <input type="checkbox" name="party[]" value="customer:{{ $cust->id }}">
                                                <span>{{ $cust->customer_name }}</span>
                                            </div>
                                        @endforeach
                                        @foreach($vendors as $vendor)
                                            <div class="filter-item"
                                                 data-search="{{ strtolower($vendor->name) }}"
                                                 data-party-type="vendor"
                                                 data-groups="{{ is_array($vendor->user_group_ids) ? implode(',', $vendor->user_group_ids) : '' }}">
                                                <input type="checkbox" name="party[]" value="vendor:{{ $vendor->id }}">
                                                <span>{{ $vendor->name }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card border border-primary mb-3 shadow-sm">
                        <div class="card-header py-1 bg-primary text-white fw-bold small">
                            <i class="fas fa-cog me-1"></i> REPORT SETTINGS
                        </div>
                        <div class="card-body p-2">
                            <div class="row g-2 align-items-end">
                                <div class="col-md-2">
                                    <label class="fw-bold mb-1" style="font-size: 11px;">Transaction Type</label>
                                    <select name="transaction_type" class="form-select form-select-sm" required style="height: 30px; font-size: 12px;">
                                        <option value="all" selected>All</option>
                                        <option value="item_receipt">Item Receipt</option>
                                        <option value="credit_note">Credit Note</option>
                                        <option value="btr_wise">BTR Wise Report</option>
                                    </select>
                                </div>
                                <div class="col-md-1" style="min-width: 110px;">
                                    <label class="fw-bold mb-1" style="font-size: 11px;">Voucher No.</label>
                                    <input type="text" name="voucher_no" class="form-control form-control-sm" placeholder="0001..." style="height: 30px; font-size: 12px;">
                                </div>
                                <div class="col-md-1" style="min-width: 110px;">
                                    <label class="fw-bold mb-1" style="font-size: 11px;">DO No.</label>
                                    <input type="text" name="do_no" class="form-control form-control-sm" placeholder="DO #..." style="height: 30px; font-size: 12px;">
                                </div>
                                <div class="col-md-2" style="min-width: 130px;">
                                    <label class="fw-bold mb-1" style="font-size: 11px;">DO Date</label>
                                    <input type="date" name="do_date" class="form-control form-control-sm" style="height: 30px; font-size: 12px;">
                                </div>
                                <div class="col-md-1" style="min-width: 110px;">
                                    <label class="fw-bold mb-1" style="font-size: 11px;">BTR #</label>
                                    <input type="text" name="btr_no" class="form-control form-control-sm" placeholder="BTR..." style="height: 30px; font-size: 12px;">
                                </div>
                                <div class="col-md-2" style="min-width: 130px;">
                                    <label class="fw-bold mb-1" style="font-size: 11px;">From Date</label>
                                    <input type="date" name="from_date" class="form-control form-control-sm" value="{{ date('Y-m-d') }}" style="height: 30px; font-size: 12px;">
                                </div>
                                <div class="col-md-2" style="min-width: 130px;">
                                    <label class="fw-bold mb-1" style="font-size: 11px;">To Date</label>
                                    <input type="date" name="to_date" class="form-control form-control-sm" value="{{ date('Y-m-d') }}" style="height: 30px; font-size: 12px;">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="mt-4 text-center pb-4">
                        <div class="d-flex justify-content-center gap-3">
                            <button type="submit" class="btn btn-primary px-5 py-2 fw-bold shadow-sm">
                                <i class="fas fa-eye me-1"></i> Preview Report
                            </button>
                            <button type="button" class="btn btn-outline-danger px-4" onclick="location.reload()">
                                <i class="fas fa-sync-alt me-1"></i> Reset Filters
                            </button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<style>
    body { background-color: #f4f7f6; }
    .filter-column {
        border: 1px solid #ced4da;
        background: #fff;
        border-radius: 4px;
        overflow: hidden;
        display: flex;
        flex-direction: column;
        height: 280px !important;
    }
    .filter-header {
        background: #f1f3f5;
        padding: 6px 10px;
        border-bottom: 1px solid #dee2e6;
        font-weight: bold;
        font-size: 12px;
        color: #2c3e50;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        flex-shrink: 0;
    }
    .filter-list { flex-grow: 1; overflow-y: auto; padding: 0; }
    .filter-item {
        padding: 3px 10px;
        cursor: pointer;
        font-size: 12px;
        border-bottom: 1px solid #f1f3f5;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        display: flex;
        align-items: center;
        user-select: none;
    }
    .filter-item:hover { background-color: #f8f9fa; }
    .filter-item.selected { background-color: #3498db !important; color: #fff !important; }
    .filter-item input[type="checkbox"] { display: none; }
    #itemSearch, #partySearch { height: 24px; font-size: 11px; }
</style>
@endsection

@section('scripts')
<script>
    $(document).ready(function() {
        function uncheckItem($item) {
            $item.find('input[type="checkbox"]').prop('checked', false);
            $item.removeClass('selected');
        }

        function getCheckedValues(listId, inputName) {
            const values = [];
            $('#' + listId + ' .filter-item:visible input[name="' + inputName + '"]:checked').each(function() {
                values.push(String($(this).val()));
            });
            return values;
        }

        $(document).on('click', '.filter-item', function(e) {
            if ($(e.target).is('input')) return;
            const $cb = $(this).find('input[type="checkbox"]');
            $cb.prop('checked', !$cb.prop('checked'));
            $(this).toggleClass('selected', $cb.prop('checked'));
        });

        $(document).on('change', '.filter-item input[type="checkbox"]', function() {
            const $item = $(this).closest('.filter-item');
            $item.toggleClass('selected', $(this).prop('checked'));
        });

        $('.select-all').on('change', function() {
            const target = $(this).data('target');
            const checked = $(this).is(':checked');
            $('#' + target + ' .filter-item:visible').each(function() {
                $(this).find('input[type="checkbox"]').prop('checked', checked);
                $(this).toggleClass('selected', checked);
            });
        });

        $('#globalSelectAll').on('change', function() {
            const checked = $(this).is(':checked');
            $('.select-all').prop('checked', checked).trigger('change');
        });

        $('#itemSearch').on('keyup input search', function() {
            const term = $(this).val().toLowerCase().trim();
            $('#item-list .filter-item').each(function() {
                const match = !term || ($(this).data('search') || '').includes(term);
                $(this).toggle(match);
            });
        });

        $('#partySearch').on('keyup input search', function() {
            const term = $(this).val().toLowerCase().trim();
            $('#party-list .filter-item').each(function() {
                const match = !term || ($(this).data('search') || '').includes(term);
                $(this).toggle(match);
            });
        });

        function filterByGroup() {
            const selectedGroups = getCheckedValues('group-list', 'user_group[]');
            if (selectedGroups.length === 0) {
                $('#officer-list .filter-item, #deductfrom-list .filter-item, #addto-list .filter-item, #party-list .filter-item').show();
                return;
            }
            ['officer-list', 'deductfrom-list', 'addto-list', 'party-list'].forEach(function(listId) {
                $('#' + listId + ' .filter-item').each(function() {
                    const groups = String($(this).data('groups') || '').split(',').filter(Boolean);
                    const visible = groups.length === 0 || groups.some(g => selectedGroups.includes(g));
                    $(this).toggle(visible);
                    if (!visible) uncheckItem($(this));
                });
            });
        }

        $(document).on('click', '#group-list .filter-item', function() {
            setTimeout(filterByGroup, 50);
        });
    });
</script>
@endsection
