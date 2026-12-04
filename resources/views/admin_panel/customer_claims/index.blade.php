@extends('admin_panel.layout.app')

@section('content')
<style>
    /* Table Responsive & Scroll Enhancements */
    .table-responsive {
        width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        margin-bottom: 1rem;
    }
    
    #claimsTable thead th {
        white-space: nowrap;
        background-color: #f8f9fa !important;
        color: #333 !important;
        font-weight: 600;
        vertical-align: middle;
        padding: 8px 10px !important;
        font-size: 12px;
        text-transform: uppercase;
    }
    
    #claimsTable tbody td {
        white-space: nowrap;
        vertical-align: middle;
        padding: 4px 10px !important;
        font-size: 12px;
        color: #333;
    }

    /* Column Picker Styles */
    .column-picker-dropdown {
        position: relative;
        display: inline-block;
    }
    .column-picker-menu {
        position: absolute;
        top: 100%;
        right: 0;
        z-index: 1000;
        display: none;
        min-width: 200px;
        padding: 5px 0;
        margin: 2px 0 0;
        font-size: 14px;
        text-align: left;
        list-style: none;
        background-color: #fff;
        background-clip: padding-box;
        border: 1px solid rgba(0,0,0,.15);
        border-radius: 4px;
        box-shadow: 0 6px 12px rgba(0,0,0,.175);
        max-height: 400px;
        overflow-y: auto;
    }
    .column-picker-menu.show {
        display: block;
    }
    .column-picker-item {
        display: block;
        padding: 5px 15px;
        clear: both;
        font-weight: 400;
        line-height: 1.42857143;
        color: #333;
        white-space: nowrap;
        cursor: pointer;
    }
    .column-picker-item:hover {
        background-color: #f5f5f5;
    }
    .column-picker-item input {
        margin-right: 10px;
        cursor: pointer;
    }

    .card {
        border-radius: 8px;
        box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
        border: none;
    }
    
    .item-detail-row {
        font-size: 10.5px;
        border-bottom: 1px dashed #eee;
        padding: 1px 0;
        line-height: 1.2;
    }
</style>

<div class="main-content">
    <div class="main-content-inner">
        <div class="container-fluid pt-3">
            
            <!-- Filters Section -->
            <div class="row mb-3">
                <div class="col-12">
                    <div class="card border-0 shadow-sm">
                        <div class="card-body p-2">
                            <form action="{{ route('customer-claims.index') }}" method="GET" class="row g-2 align-items-center">
                                <div class="col-md-2">
                                    <h6 class="mb-0 fw-bold text-dark ms-2"><i class="fa fa-handshake-o me-2 text-primary"></i>Customer Claims</h6>
                                </div>
                                <div class="col-md-2">
                                    <select name="claim_type" class="form-select form-select-sm select2">
                                        <option value="">Claim Type: All</option>
                                        <option value="Hold" {{ request('claim_type') == 'Hold' ? 'selected' : '' }}>Hold</option>
                                        <option value="Item Return" {{ request('claim_type') == 'Item Return' ? 'selected' : '' }}>Item Return</option>
                                        <option value="Credit Note" {{ request('claim_type') == 'Credit Note' ? 'selected' : '' }}>Credit Note</option>
                                    </select>
                                </div>
                                <div class="col-md-3">
                                    <div class="input-group input-group-sm">
                                        <span class="input-group-text bg-white border-end-0 small fw-bold text-muted">Range</span>
                                        <input type="date" name="start_date" class="form-control border-start-0" value="{{ request('start_date') }}">
                                        <input type="date" name="end_date" class="form-control" value="{{ request('end_date') }}">
                                    </div>
                                </div>
                                <div class="col-md-2">
                                    <select name="user_group_id" class="form-select form-select-sm select2">
                                        <option value="">Group: All</option>
                                        @foreach($userGroups as $grp)
                                            <option value="{{ $grp->id }}" {{ request('user_group_id') == $grp->id ? 'selected' : '' }}>{{ $grp->group_name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-1">
                                    <select name="status" class="form-select form-select-sm select2">
                                        <option value="">Status</option>
                                        <option value="Unposted" {{ request('status') == 'Unposted' ? 'selected' : '' }}>Unposted</option>
                                        <option value="Posted" {{ request('status') == 'Posted' ? 'selected' : '' }}>Posted</option>
                                    </select>
                                </div>
                                <div class="col-md-2 text-end">
                                    <div class="d-flex gap-1 justify-content-end align-items-center">
                                        <button type="submit" class="btn btn-primary btn-sm rounded-pill px-3 shadow-sm">Filter</button>
                                        <a href="{{ route('customer-claims.index') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-2" title="Reset"><i class="fa fa-refresh"></i></a>
                                        <a class="btn btn-primary btn-sm rounded-pill px-3 shadow-sm ms-1" href="{{ route('customer-claims.create') }}">
                                            <i class="fa fa-plus me-1"></i> Add Claim
                                        </a>
                                        <a class="btn btn-success btn-sm rounded-pill px-2 shadow-sm ms-1 text-white" href="{{ route('customer-claims.import') }}" title="Import Claims from Excel">
                                            <i class="fa fa-file-excel-o me-1"></i> Import
                                        </a>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row">
                <div class="col-12">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white d-flex justify-content-between align-items-center py-2 border-bottom">
                            <span class="fw-bold text-muted small text-uppercase">Claim Registry</span>
                            <div class="column-picker-dropdown">
                                <button class="btn btn-outline-secondary btn-sm px-3 rounded-pill" type="button" id="columnPickerBtn">
                                    <i class="fa fa-columns me-1"></i> Columns
                                </button>
                                <div class="column-picker-menu shadow" id="columnPickerMenu">
                                    <div class="p-2 border-bottom fw-bold small text-muted">Show/Hide Columns</div>
                                    <label class="column-picker-item"><input type="checkbox" data-column="0" checked> ID</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="1" checked> Type</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="2" checked> Inv#</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="3" checked> Date</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="4" checked> Party</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="5" checked> Product</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="6" checked> MFG Date</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="7" checked> Card No</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="8" checked> Claim WH</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="9" checked> Deliver From</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="9" checked> Claim Type</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="10" checked> Sales Price</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="11" checked> Claim Amount</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="12" checked> Replacement Item</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="13" checked> Replacement Price</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="14" checked> Fault</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="15" checked> Replacement WH</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="16" checked> Remarks</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="17" checked> Created By</label>
                                    <label class="column-picker-item"><input type="checkbox" data-column="18" checked> Status</label>
                                </div>
                            </div>
                        </div>

                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table id="claimsTable" class="table table-sm table-striped table-bordered w-100 mb-0">
                                    <thead>
                                        <tr>
                                            <th>ID</th>
                                            <th>Type</th>
                                            <th>Inv#</th>
                                            <th>Date</th>
                                            <th>Party</th>
                                            <th>Product</th>
                                            <th>MFG Date</th>
                                            <th>Card No</th>
                                            <th>Claim WH</th>
                                            <th>Deliver From</th>
                                            <th>Claim Type</th>
                                            <th class="text-end">Sales Price</th>
                                            <th class="text-end">Claim Amount</th>
                                            <th>Replacement Item</th>
                                            <th class="text-end">Replacement Price</th>
                                            <th>Fault</th>
                                            <th>Replacement WH</th>
                                            <th>Remarks</th>
                                            <th>Created By</th>
                                            <th class="text-center">Status</th>
                                            <th class="text-center" style="min-width: 120px;">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($claims as $claim)
                                        <tr>
                                            <td>{{ $claim->id }}</td>
                                            <td class="text-center small">CLM</td>
                                            <td class="fw-bold text-success">{{ preg_replace('/[^0-9]/', '', $claim->claim_no) ?: '-' }}</td>
                                            <td class="small">{{ \Carbon\Carbon::parse($claim->claim_date)->format('d-M-Y') }}</td>
                                            <td>
                                                <span class="fw-semibold text-dark small">
                                                    {{ $claim->party_name }}
                                                </span>
                                            </td>
                                            <td class="small text-dark">{{ $claim->product->name ?? 'N/A' }}</td>
                                            <td class="small text-secondary">{{ $claim->mfg_date ?: '-' }}</td>
                                            <td class="small text-secondary">{{ $claim->card_no ?: '-' }}</td>
                                            @php
                                                $claimWhName = ($claim->claim_warehouse_id !== null && (string)$claim->claim_warehouse_id === '0')
                                                    ? 'Shop'
                                                    : ($claim->warehouse->warehouse_name ?? '-');
                                                if ($claim->claim_type === 'credit_note') {
                                                    $deliverFromName = ($claim->replacement_from_warehouse_id !== null && (string)$claim->replacement_from_warehouse_id === '0')
                                                        ? 'Shop'
                                                        : ($claim->replacementFromWarehouse->warehouse_name ?? '-');
                                                } else {
                                                    $deliverFromName = ($claim->original_warehouse_id !== null && (string)$claim->original_warehouse_id === '0')
                                                        ? 'Shop'
                                                        : ($claim->originalWarehouse->warehouse_name ?? '-');
                                                }
                                                $repWhName = ($claim->replacement_from_warehouse_id !== null && (string)$claim->replacement_from_warehouse_id === '0')
                                                    ? 'Shop'
                                                    : ($claim->replacementFromWarehouse->warehouse_name ?? '-');
                                            @endphp
                                            <td class="small text-primary fw-semibold">{{ $claimWhName }}</td>
                                            <td class="small text-danger fw-semibold">{{ $deliverFromName }}</td>
                                            <td class="small text-muted">{{ $claim->claim_type }}</td>
                                            <td class="text-end fw-bold">{{ number_format((float)($claim->sales_price > 0 ? $claim->sales_price : ($claim->replacement_sales_price ?? 0)), 2) }}</td>
                                            <td class="text-end fw-bold text-success">{{ number_format((float)($claim->claim_income ?? 0), 2) }}</td>
                                            <td class="small text-dark">
                                                @if($claim->replacementProduct)
                                                    <span class="fw-bold text-primary">{{ $claim->replacementProduct->name }}</span>
                                                @else
                                                    <span class="text-muted">-</span>
                                                @endif
                                            </td>
                                            <td class="text-end fw-bold text-danger">
                                                @if($claim->replacementProduct || ($claim->replacement_sales_price ?? 0) > 0)
                                                    ₨ {{ number_format((float)($claim->replacement_sales_price ?? 0), 2) }}
                                                @else
                                                    <span class="text-muted fw-normal">-</span>
                                                @endif
                                            </td>
                                            <td class="small text-muted">{{ Str::limit($claim->fault_found, 15) }}</td>
                                            <td class="small text-primary fw-semibold">{{ $repWhName }}</td>
                                            <td class="small text-muted">{{ Str::limit($claim->remarks, 15) }}</td>
                                            <td>
                                                @if($claim->creator)
                                                    <span class="text-dark small">{{ $claim->creator->name }}</span>
                                                @else
                                                    <span class="text-muted small">System</span>
                                                @endif
                                            </td>
                                            <td class="text-center">
                                                @if($claim->status === 'Posted')
                                                    <span class="badge bg-success rounded-pill px-3">Posted</span>
                                                @else
                                                    <span class="badge bg-warning text-dark rounded-pill px-3">Draft</span>
                                                @endif
                                            </td>
                                            <td class="text-center">
                                                <div class="d-flex gap-1 justify-content-center">
                                                    <a href="{{ route('customer-claims.print', $claim->id) }}" target="_blank" class="btn btn-outline-dark btn-xs px-2 py-0" title="Thermal Print" style="height: 20px;">
                                                        <i class="fa fa-print"></i>
                                                    </a>
                                                    <a href="{{ route('customer-claims.edit', $claim->id) }}" class="btn btn-outline-primary btn-xs px-2 py-0" title="View/Edit" style="height: 20px;">
                                                        <i class="fa {{ $claim->status == 'Posted' ? 'fa-eye' : 'fa-edit' }}"></i>
                                                    </a>
                                                    @if($claim->status !== 'Posted')
                                                        <form action="{{ route('customer-claims.post', $claim->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Post this claim?')">
                                                            @csrf
                                                            <button type="submit" class="btn btn-primary btn-xs px-2 py-0" title="Post now" style="font-size: 10px;">
                                                                <i class="fa fa-send"></i> Post
                                                            </button>
                                                        </form>
                                                        <form action="{{ route('customer-claims.destroy', $claim->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Are you sure you want to delete this unposted claim?')">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit" class="btn btn-outline-danger btn-xs px-1 py-0" title="Delete" style="height: 20px;">
                                                                <i class="fa fa-trash"></i>
                                                            </button>
                                                        </form>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
    $(document).ready(function() {
        $('.select2').select2({ width: '100%' });

        // Toggle Column Picker Menu
        $('#columnPickerBtn').on('click', function(e) {
            e.stopPropagation();
            $('#columnPickerMenu').toggleClass('show');
        });

        $(document).on('click', function(e) {
            if (!$(e.target).closest('.column-picker-dropdown').length) {
                $('#columnPickerMenu').removeClass('show');
            }
        });

        const storageKey = 'claims_table_cols_v3';
        
        var dt = $('#claimsTable').DataTable({
            destroy: true,
            scrollX: true,
            autoWidth: false,
            pageLength: 25,
            lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
            dom: '<"d-flex justify-content-between align-items-center mb-2"<"d-flex align-items-center gap-2"lB>f>rt<"d-flex justify-content-between align-items-center mt-2"ip>',
            buttons: [
                { extend: 'excel', className: 'btn btn-sm btn-outline-success', text: '<i class="fa fa-file-excel-o me-1"></i> Excel' },
                { extend: 'csv', className: 'btn btn-sm btn-outline-info', text: '<i class="fa fa-file-text-o me-1"></i> CSV' },
                { extend: 'copy', className: 'btn btn-sm btn-outline-secondary', text: '<i class="fa fa-copy me-1"></i> Copy' }
            ],
            order: [[0, 'desc']],
            language: {
                search: "_INPUT_",
                searchPlaceholder: "Search claims..."
            }
        });

        // Apply saved column visibility
        const savedState = localStorage.getItem(storageKey);
        if (savedState) {
            const columns = JSON.parse(savedState);
            $('#columnPickerMenu input').each(function() {
                const colIdx = parseInt($(this).data('column'));
                const checked = columns.hasOwnProperty(colIdx) ? columns[colIdx] : true;
                $(this).prop('checked', checked);
                dt.column(colIdx).visible(checked);
            });
            dt.columns.adjust().draw(false);
        }

        // Handle Checkbox Change
        $('#columnPickerMenu input').on('change', function() {
            const colIdx = parseInt($(this).data('column'));
            const isChecked = $(this).is(':checked');
            
            dt.column(colIdx).visible(isChecked);
            dt.columns.adjust().draw(false);
            
            const state = {};
            $('#columnPickerMenu input').each(function() {
                state[$(this).data('column')] = $(this).is(':checked');
            });
            localStorage.setItem(storageKey, JSON.stringify(state));
        });
    });
</script>
@endsection
