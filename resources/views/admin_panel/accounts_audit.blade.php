@extends('admin_panel.layout.app')

@section('content')
<div class="main-content">
    <div class="container-fluid">
        <div class="row mb-3">
            <div class="col-12 d-flex justify-content-between align-items-center">
                <div>
                    <h4 class="mb-0 text-dark fw-bold">Chart of Accounts Reconciliation (Audit)</h4>
                    <p class="text-muted small mb-0">Detailed breakdown matching General Ledger — Opening, Receipts, Payments, Income, Expenses, Journal &amp; Contra Vouchers, True Balance vs Saved Balance.</p>
                </div>
                <div>
                    <a href="{{ route('view_all') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                        <i class="fa fa-arrow-left me-1"></i> Back to Chart of Accounts
                    </a>
                </div>
            </div>
        </div>

        @if(session('success'))
            <div class="alert alert-success alert-dismissible fade show shadow-sm border-0 py-2 mb-3" role="alert">
                <i class="fa fa-check-circle me-1"></i> {{ session('success') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body p-3">
                <form method="GET" action="{{ route('accounts.audit') }}" class="row g-2 align-items-end">
                    <div class="col-md-2">
                        <label class="form-label small fw-bold text-muted mb-1">Start Date</label>
                        <input type="date" name="start_date" class="form-control form-control-sm" value="{{ $startDate }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold text-muted mb-1">End Date</label>
                        <input type="date" name="end_date" class="form-control form-control-sm" value="{{ $endDate }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold text-muted mb-1">Account Head</label>
                        <select name="head_id" class="form-select form-select-sm select2">
                            <option value="">All Heads</option>
                            @foreach($heads as $h)
                                <option value="{{ $h->id }}" {{ request('head_id') == $h->id ? 'selected' : '' }}>
                                    {{ $h->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold text-muted mb-1">Account Name / Code</label>
                        <input type="text" name="account_name" class="form-control form-control-sm" placeholder="Search account..." value="{{ request('account_name') }}">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-bold text-muted mb-1">Group</label>
                        <select name="group_id" class="form-select form-select-sm select2">
                            <option value="">All Groups</option>
                            @foreach($userGroups as $group)
                                <option value="{{ $group->id }}" {{ request('group_id') == $group->id ? 'selected' : '' }}>
                                    {{ $group->group_name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @if($isAdmin)
                    <div class="col-md-2">
                        <label class="form-label small fw-bold text-muted mb-1">Created By</label>
                        <select name="created_by" class="form-select form-select-sm select2">
                            <option value="">All Users</option>
                            @foreach($users as $user)
                                <option value="{{ $user->id }}" {{ request('created_by') == $user->id ? 'selected' : '' }}>
                                    {{ $user->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    <div class="col-md-12 d-flex justify-content-between align-items-center mt-2">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="only_diff" value="1" id="onlyDiffCheck" {{ $onlyDiff ? 'checked' : '' }}>
                            <label class="form-check-label small fw-bold text-danger" for="onlyDiffCheck">Mismatches Only</label>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary btn-sm rounded-pill px-4">
                                <i class="fa fa-filter me-1"></i> Run Audit
                            </button>
                            <a href="{{ route('accounts.audit') }}" class="btn btn-outline-secondary btn-sm rounded-pill px-3">
                                <i class="fa fa-refresh me-1"></i> Reset
                            </a>
                            <button type="submit" form="syncBalancesForm" class="btn btn-warning btn-sm rounded-pill px-3">
                                <i class="fa fa-database me-1"></i> Sync &amp; Fix Balances
                            </button>
                        </div>
                    </div>
                </form>
                <form id="syncBalancesForm" action="{{ route('accounts.sync-balances') }}" method="POST" class="d-none" onsubmit="return confirm('Recalculate and sync all Chart of Accounts balances with General Ledger?');">
                    @csrf
                </form>
            </div>
        </div>

        <!-- Formula & Reconciliation Explanation Card -->
        <div class="card border-0 shadow-sm mb-3 bg-light border-start border-4 border-primary">
            <div class="card-body p-3">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h6 class="fw-bold text-primary mb-0">
                        <i class="fa fa-calculator me-2"></i> Account Audit Formulas &amp; Balance Reconciliation
                    </h6>
                    <button class="btn btn-sm btn-outline-secondary py-0 px-2" type="button" data-bs-toggle="collapse" data-bs-target="#formulaCollapse" aria-expanded="true">
                        <i class="fa fa-chevron-down"></i> Details
                    </button>
                </div>
                <div class="collapse show" id="formulaCollapse">
                    <div class="row g-2 mt-1" style="font-size: 11.5px;">
                        <div class="col-md-6">
                            <div class="p-2 rounded bg-white border h-100">
                                <div class="fw-bold text-dark mb-1"><i class="fa fa-plus-circle text-success me-1"></i> 1. Calculated True Balance (Formula):</div>
                                <div class="font-monospace text-muted mb-1">
                                    <strong>True Balance</strong> = Opening + <span class="text-dark fw-bold">[DR Additions]</span> - <span class="text-danger fw-bold">[CR Deductions]</span>
                                </div>
                                <ul class="list-unstyled mb-0 ps-2" style="line-height: 1.6;">
                                    <li><strong class="text-dark">DR (+) :</strong> RV-DR + PV-DR + IV-DR + EV-DR + JV-DR + AV-DR + Other-DR</li>
                                    <li><strong class="text-danger">CR (-) :</strong> RV-CR + PV-CR + IV-CR + EV-CR + JV-CR + AV-CR + Other-CR</li>
                                </ul>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="p-2 rounded bg-white border h-100">
                                <div class="fw-bold text-dark mb-1"><i class="fa fa-balance-scale text-primary me-1"></i> 2. Saved Balance &amp; Difference Formula:</div>
                                <div class="font-monospace text-muted mb-1">
                                    <strong>GL Balance</strong> = Opening + Total GL Debits - Total GL Credits
                                </div>
                                <div class="font-monospace text-muted mb-1">
                                    <strong>Difference</strong> = Calculated True Balance - System Saved Balance (<code>accounts.current_balance</code>)
                                </div>
                                <div class="mt-2">
                                    <span class="badge bg-success px-2 py-1"><i class="fa fa-check me-1"></i> Diff = 0.00 : 100% Reconciled (OK)</span>
                                    <span class="badge bg-danger px-2 py-1 ms-1"><i class="fa fa-exclamation-triangle me-1"></i> Diff ≠ 0 : Mismatch Alert</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        @php
            $fmtAdd = function($v) {
                $val = (float)$v;
                if (abs($val) < 0.0001) return '-';
                return '<span class="fw-bold text-dark">' . number_format($val, 0) . '</span>';
            };
            $fmtSub = function($v) {
                $val = (float)$v;
                if (abs($val) < 0.0001) return '-';
                return '<span class="text-danger fw-bold">-' . number_format(abs($val), 0) . '</span>';
            };
        @endphp

        <div class="card border-0 shadow-sm">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-striped table-bordered align-middle w-100 mb-0" style="font-size: 11px;">
                        <thead class="table-dark text-center">
                            <tr>
                                <th rowspan="2">Code</th>
                                <th rowspan="2">Head</th>
                                <th rowspan="2">Account Title</th>
                                <th rowspan="2">Opening</th>
                                <th colspan="14" style="background:#37474f;color:#fff;">Period Transactions ({{ $startDate }} to {{ $endDate }})</th>
                                <th rowspan="2" style="background:#0d47a1;color:#fff;">Calculated True Balance</th>
                                <th rowspan="2" style="background:#4a148c;color:#fff;">System Saved Balance</th>
                                <th rowspan="2" style="background:#00695c;color:#fff;">GL Balance</th>
                                <th rowspan="2" style="background:#e65100;color:#fff;">Difference</th>
                                <th rowspan="2">Status</th>
                            </tr>
                            <tr>
                                <th>RV-DR</th>
                                <th>PV-DR</th>
                                <th>IV-DR</th>
                                <th>EV-DR</th>
                                <th>JV-DR</th>
                                <th>AV-DR</th>
                                <th>Oth-DR</th>
                                <th style="color:#ffcdd2;">RV-CR</th>
                                <th style="color:#ffcdd2;">PV-CR</th>
                                <th style="color:#ffcdd2;">IV-CR</th>
                                <th style="color:#ffcdd2;">EV-CR</th>
                                <th style="color:#ffcdd2;">JV-CR</th>
                                <th style="color:#ffcdd2;">AV-CR</th>
                                <th style="color:#ffcdd2;">Oth-CR</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($auditRows as $r)
                            @php $isOk = abs($r['diff']) < 0.01; @endphp
                            <tr class="{{ !$isOk ? 'table-danger' : '' }}">
                                <td class="text-center fw-bold text-primary">{{ $r['account_code'] ?? $r['id'] }}</td>
                                <td class="text-muted">{{ $r['head_name'] }}</td>
                                <td class="fw-bold text-dark">{{ $r['title'] }}</td>
                                <td class="text-end">{!! $fmtAdd($r['opening']) !!}</td>

                                <td class="text-end">{!! $fmtAdd($r['rv_dr']) !!}</td>
                                <td class="text-end">{!! $fmtAdd($r['pv_dr']) !!}</td>
                                <td class="text-end">{!! $fmtAdd($r['iv_dr']) !!}</td>
                                <td class="text-end">{!! $fmtAdd($r['ev_dr']) !!}</td>
                                <td class="text-end">{!! $fmtAdd($r['jv_dr']) !!}</td>
                                <td class="text-end">{!! $fmtAdd($r['av_dr']) !!}</td>
                                <td class="text-end">{!! $fmtAdd($r['other_dr']) !!}</td>

                                <td class="text-end">{!! $fmtSub($r['rv_cr']) !!}</td>
                                <td class="text-end">{!! $fmtSub($r['pv_cr']) !!}</td>
                                <td class="text-end">{!! $fmtSub($r['iv_cr']) !!}</td>
                                <td class="text-end">{!! $fmtSub($r['ev_cr']) !!}</td>
                                <td class="text-end">{!! $fmtSub($r['jv_cr']) !!}</td>
                                <td class="text-end">{!! $fmtSub($r['av_cr']) !!}</td>
                                <td class="text-end">{!! $fmtSub($r['other_cr']) !!}</td>

                                <td class="text-end fw-bold text-primary" style="background:#f4f8fb;">
                                    {{ number_format($r['calc_balance'], 2) }}
                                </td>
                                <td class="text-end fw-bold" style="background:#faf8fc;color:#4a148c;">
                                    {{ number_format($r['saved_balance'], 2) }}
                                </td>
                                <td class="text-end fw-bold" style="background:#e0f2f1;color:#004d40;">
                                    @php $glVal = (float)($r['gl_balance'] ?? 0); @endphp
                                    {{ $glVal >= 0 ? 'DR.' : 'CR.' }} {{ number_format(abs($glVal), 2) }}
                                </td>
                                <td class="text-end fw-bold" style="background:#fffaf0;color:{{ $isOk ? '#2e7d32' : '#c62828' }};">
                                    {{ number_format($r['diff'], 2) }}
                                </td>
                                <td class="text-center">
                                    @if($isOk)
                                        <span class="badge bg-success px-2 py-1" style="font-size:10px;">OK</span>
                                    @else
                                        <span class="badge bg-danger px-2 py-1" style="font-size:10px;">DIFF</span>
                                    @endif
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="23" class="text-center p-3 text-muted">No account record found.</td>
                            </tr>
                            @endforelse
                        </tbody>
                        @if(!empty($auditRows))
                        @php
                            $totals = [
                                'opening' => 0.0,
                                'rv_dr' => 0.0, 'pv_dr' => 0.0, 'iv_dr' => 0.0, 'ev_dr' => 0.0, 'jv_dr' => 0.0, 'av_dr' => 0.0, 'other_dr' => 0.0,
                                'rv_cr' => 0.0, 'pv_cr' => 0.0, 'iv_cr' => 0.0, 'ev_cr' => 0.0, 'jv_cr' => 0.0, 'av_cr' => 0.0, 'other_cr' => 0.0,
                                'calc_balance' => 0.0, 'saved_balance' => 0.0, 'gl_balance' => 0.0, 'diff' => 0.0,
                            ];
                            foreach($auditRows as $r) {
                                foreach(array_keys($totals) as $k) {
                                    $totals[$k] += (float)($r[$k] ?? 0);
                                }
                            }
                        @endphp
                        <tfoot class="table-dark text-end fw-bold">
                            <tr>
                                <td colspan="3" class="text-center text-uppercase">Total Amount</td>
                                <td>{!! $fmtAdd($totals['opening']) !!}</td>
                                <td>{!! $fmtAdd($totals['rv_dr']) !!}</td>
                                <td>{!! $fmtAdd($totals['pv_dr']) !!}</td>
                                <td>{!! $fmtAdd($totals['iv_dr']) !!}</td>
                                <td>{!! $fmtAdd($totals['ev_dr']) !!}</td>
                                <td>{!! $fmtAdd($totals['jv_dr']) !!}</td>
                                <td>{!! $fmtAdd($totals['av_dr']) !!}</td>
                                <td>{!! $fmtAdd($totals['other_dr']) !!}</td>
                                <td>{!! $fmtSub($totals['rv_cr']) !!}</td>
                                <td>{!! $fmtSub($totals['pv_cr']) !!}</td>
                                <td>{!! $fmtSub($totals['iv_cr']) !!}</td>
                                <td>{!! $fmtSub($totals['ev_cr']) !!}</td>
                                <td>{!! $fmtSub($totals['jv_cr']) !!}</td>
                                <td>{!! $fmtSub($totals['av_cr']) !!}</td>
                                <td>{!! $fmtSub($totals['other_cr']) !!}</td>
                                <td class="text-primary">{{ number_format($totals['calc_balance'], 2) }}</td>
                                <td style="color:#ce93d8;">{{ number_format($totals['saved_balance'], 2) }}</td>
                                <td style="color:#80cbc4;">
                                    {{ $totals['gl_balance'] >= 0 ? 'DR.' : 'CR.' }} {{ number_format(abs($totals['gl_balance']), 2) }}
                                </td>
                                <td style="color:{{ abs($totals['diff']) < 0.01 ? '#81c784' : '#ef5350' }};">{{ number_format($totals['diff'], 2) }}</td>
                                <td class="text-center">-</td>
                            </tr>
                        </tfoot>
                        @endif
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
