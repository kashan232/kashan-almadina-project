@extends('admin_panel.layout.app')
@section('content')
<style>
    .customer-form-card {
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        overflow: hidden;
    }
    .customer-form-header {
        background: linear-gradient(135deg, #5da8aa 0%, #7bbcbe 100%);
        padding: 1.15rem 1.5rem;
    }
    .form-section-title {
        font-size: 0.8rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #475569;
        border-bottom: 1px solid #e2e8f0;
        padding-bottom: 0.45rem;
        margin-bottom: 1rem;
        margin-top: 0.5rem;
    }
    .customer-form-card .form-label {
        font-size: 0.85rem;
        font-weight: 600;
        color: #334155;
        margin-bottom: 0.35rem;
    }
    .customer-form-card .form-control,
    .customer-form-card .form-select {
        border-radius: 6px;
        border-color: #cbd5e1;
        font-size: 0.9rem;
    }
    .customer-form-card .form-control:focus {
        border-color: #7bbcbe;
        box-shadow: 0 0 0 0.2rem rgba(123, 188, 190, 0.25);
    }
</style>
<div class="main-content">
    <div class="main-content-inner">
        <div class="container py-3">
            <div class="card shadow-sm mt-3 customer-form-card">
                <div class="card-header text-white customer-form-header d-flex justify-content-between align-items-center">
                    <div>
                        <h4 class="mb-0 text-white fw-bold">Add Customer</h4>
                        <small class="text-white-50">Create a new customer profile and assign user groups</small>
                    </div>
                    <a href="{{ route('customers.index') }}" class="btn btn-sm btn-light text-dark fw-semibold">
                        &larr; Back to List
                    </a>
                </div>
                <div class="card-body p-4">
                    @if ($errors->any())
                        <div class="alert alert-danger border-0 shadow-sm mb-4">
                            <ul class="mb-0">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    <form action="{{ route('customers.store') }}" method="POST">
                        @csrf

                        <div class="form-section-title">Basic Information</div>
                        <div class="row g-3 mb-4">
                            <div class="col-md-3">
                                <label class="form-label">Customer ID</label>
                                <input type="text" class="form-control bg-light fw-semibold" id="customerIdPreview" readonly value="{{ $latestId }}">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Customer Type</label>
                                <select class="form-control" name="customer_type" id="customerTypeSelect">
                                    <option value="Main Customer" {{ old('customer_type') == 'Main Customer' ? 'selected' : '' }}>Main Customer</option>
                                    <option value="Walking Customer" {{ old('customer_type') == 'Walking Customer' ? 'selected' : '' }}>Walking Customer</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Customer <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="customer_name" value="{{ old('customer_name') }}" placeholder="Enter customer name" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label float-end">کسٹمر کا نام</label>
                                <input type="text" class="form-control text-end" dir="rtl" name="customer_name_ur" value="{{ old('customer_name_ur') }}" placeholder="کسٹمر کا نام درج کریں">
                            </div>
                        </div>

                        <div class="form-section-title">Tax &amp; Territory</div>
                        <div class="row g-3 mb-4">
                            <div class="col-md-3 main-only-field">
                                <label class="form-label">Zone</label>
                                <select class="form-control" name="zone">
                                    @foreach ($zones as $zone)
                                    <option value="{{ $zone->zone }}" {{ old('zone') == $zone->zone ? 'selected' : '' }}>{{ $zone->zone }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Sales Officer</label>
                                <select class="form-control" name="sales_officer">
                                    <option value="">Select Sales Officer</option>
                                    @foreach ($SalesOfficer as $so)
                                    <option value="{{ $so->name }}" {{ old('sales_officer') == $so->name ? 'selected' : '' }}>{{ $so->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-3 main-only-field">
                                <label class="form-label">NTN / CNIC No</label>
                                <input type="text" class="form-control" name="cnic" value="{{ old('cnic') }}" placeholder="e.g. 12345-1234567-1">
                            </div>
                            <div class="col-md-3 main-only-field">
                                <label class="form-label">Filer Type</label>
                                <select class="form-control" name="filer_type">
                                    <option value="filer" {{ old('filer_type') == 'filer' ? 'selected' : '' }}>Filer</option>
                                    <option value="non filer" {{ old('filer_type') == 'non filer' ? 'selected' : '' }}>Non Filer</option>
                                    <option value="exempt" {{ old('filer_type') == 'exempt' ? 'selected' : '' }}>Exempt</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-section-title">Contact Details</div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label">Contact Person</label>
                                <input type="text" class="form-control" name="contact_person" value="{{ old('contact_person') }}" placeholder="Primary contact name">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Mobile #</label>
                                <input type="text" class="form-control" name="mobile" value="{{ old('mobile') }}" placeholder="03XX-XXXXXXX">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Email Address</label>
                                <input type="email" class="form-control" name="email_address" value="{{ old('email_address') }}" placeholder="name@example.com">
                            </div>
                        </div>

                        <div class="row g-3 mb-4 main-only-field">
                            <div class="col-md-4">
                                <label class="form-label">Contact Person 2</label>
                                <input type="text" class="form-control" name="contact_person_2" value="{{ old('contact_person_2') }}" placeholder="Secondary contact name">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Mobile # 2</label>
                                <input type="text" class="form-control" name="mobile_2" value="{{ old('mobile_2') }}" placeholder="03XX-XXXXXXX">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Email Address 2</label>
                                <input type="email" class="form-control" name="email_address_2" value="{{ old('email_address_2') }}" placeholder="secondary@example.com">
                            </div>
                        </div>

                        <div class="form-section-title">Financial &amp; Access</div>
                        <!-- Remove Debit and Credit, Add Opening Balance -->
                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label">Opening Balance</label>
                                <input type="number" class="form-control" name="opening_balance" value="{{ old('opening_balance') }}" placeholder="0">
                            </div>

                            <div class="col-md-6">
                                <label class="form-label">Assigned User Groups: <span class="text-danger">*</span></label>
                                @if(isset($isAdmin) && $isAdmin)
                                    <select name="user_group_ids[]" class="form-control select2" multiple required>
                                        @if(isset($userGroups) && $userGroups->count() > 0)
                                            @foreach($userGroups as $group)
                                                <option value="{{ $group->id }}" {{ in_array($group->id, old('user_group_ids', [])) ? 'selected' : '' }}>{{ $group->group_name }}</option>
                                            @endforeach
                                        @endif
                                    </select>
                                    <small class="text-muted d-block mt-1">Select at least one user group to assign to this customer.</small>
                                @else
                                    <div class="form-control bg-light d-flex flex-wrap gap-1 align-items-center" style="height: auto; min-height: 38px;">
                                        @php $myGroups = Auth::user()->userGroups; @endphp
                                        @if($myGroups->count() > 0)
                                            @foreach($myGroups as $group)
                                                <span class="badge bg-info text-dark">{{ $group->group_name }}</span>
                                                <input type="hidden" name="user_group_ids[]" value="{{ $group->id }}">
                                            @endforeach
                                        @else
                                            <span class="text-danger small">No Groups Assigned to You</span>
                                        @endif
                                    </div>
                                    <small class="text-muted d-block mt-1">Your groups are automatically assigned to this customer.</small>
                                @endif
                            </div>
                        </div>

                        <div class="form-section-title">Address &amp; Transport</div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-12">
                                <label class="form-label float-end">Transporter (اردو)</label>
                                <input type="text" class="form-control text-end" dir="rtl" name="transport_ur" value="{{ old('transport_ur') }}" placeholder="ٹرانسپورٹر کا نام">
                            </div>
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label">Address</label>
                                <textarea rows="3" class="form-control" name="address" placeholder="Enter full address">{{ old('address') }}</textarea>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label float-end">پتہ (اردو)</label>
                                <textarea rows="3" class="form-control text-end" dir="rtl" name="address_ur" placeholder="مکمل پتہ درج کریں">{{ old('address_ur') }}</textarea>
                            </div>
                        </div>

                        <div class="d-flex justify-content-end gap-2 pt-3 border-top">
                            <a href="{{ route('customers.index') }}" class="btn btn-outline-secondary px-4">Cancel</a>
                            <button type="submit" class="btn btn-success px-5 fw-semibold">Save Customer</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
    (function () {
        var mainId = @json($latestId);
        var walkinId = @json($nextWalkinId ?? $latestId);
        var preview = document.getElementById('customerIdPreview');
        var typeSelect = document.getElementById('customerTypeSelect');
        var mainOnlyFields = document.querySelectorAll('.main-only-field');

        var filerSelect = document.querySelector('select[name="filer_type"]');

        function toggleFields() {
            var isWalking = typeSelect.value === 'Walking Customer';
            if (preview) {
                preview.value = isWalking ? walkinId : mainId;
            }
            if (isWalking && filerSelect) {
                filerSelect.value = 'exempt';
            }
            mainOnlyFields.forEach(function (el) {
                el.style.display = isWalking ? 'none' : '';
            });
        }

        if (typeSelect) {
            typeSelect.addEventListener('change', toggleFields);
            toggleFields(); // initial run
        }
    })();
</script>
@endsection