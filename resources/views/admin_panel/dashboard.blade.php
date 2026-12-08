@extends('admin_panel.layout.app')

@section('content')
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<style>
    :root {
        --dash-bg: #f1f5f9;
        --card-radius: 18px;
    }

    body {
        background-color: var(--dash-bg);
        font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
    }

    .dashboard-container {
        padding: 20px 24px 32px;
    }

    /* Modern Gradient Hero Banner */
    .dash-hero-card {
        background: linear-gradient(135deg, #0f172a 0%, #1e293b 55%, #1d4ed8 100%);
        border-radius: var(--card-radius);
        padding: 22px 26px;
        color: #ffffff;
        box-shadow: 0 12px 28px -8px rgba(15, 23, 42, 0.28);
        margin-bottom: 22px;
        position: relative;
        overflow: hidden;
    }
    .dash-hero-card::after {
        content: '';
        position: absolute;
        right: -60px;
        top: -60px;
        width: 220px;
        height: 220px;
        background: radial-gradient(circle, rgba(59, 130, 246, 0.35) 0%, transparent 70%);
        pointer-events: none;
    }

    .dash-title {
        font-size: 22px;
        font-weight: 800;
        color: #ffffff;
        margin: 0;
        display: flex;
        align-items: center;
        gap: 10px;
        letter-spacing: -0.3px;
    }
    .dash-subtitle {
        color: rgba(255, 255, 255, 0.72);
        font-size: 13px;
        margin-top: 3px;
        display: block;
    }

    .period-switcher {
        background: rgba(255, 255, 255, 0.12);
        backdrop-filter: blur(8px);
        padding: 4px;
        border-radius: 12px;
        border: 1px solid rgba(255, 255, 255, 0.16);
        display: inline-flex;
        gap: 4px;
    }
    .period-switcher a {
        color: rgba(255, 255, 255, 0.8);
        font-size: 12px;
        font-weight: 600;
        padding: 6px 14px;
        border-radius: 9px;
        text-decoration: none;
        transition: all 0.2s ease;
    }
    .period-switcher a:hover {
        color: #fff;
        background: rgba(255, 255, 255, 0.1);
    }
    .period-switcher a.active {
        background: #ffffff;
        color: #0f172a;
        font-weight: 800;
        box-shadow: 0 2px 6px rgba(0, 0, 0, 0.15);
    }

    /* Modern KPI Cards */
    .kpi-box {
        background: #ffffff;
        border-radius: var(--card-radius);
        padding: 20px;
        border: 1px solid #e2e8f0;
        box-shadow: 0 4px 12px -2px rgba(15, 23, 42, 0.04);
        transition: transform 0.22s ease, box-shadow 0.22s ease;
        height: 100%;
        position: relative;
        overflow: hidden;
    }
    .kpi-box::before {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 4px;
    }
    .kpi-emerald::before { background: linear-gradient(90deg, #10b981, #059669); }
    .kpi-rose::before    { background: linear-gradient(90deg, #f43f5e, #dc2626); }
    .kpi-blue::before    { background: linear-gradient(90deg, #3b82f6, #2563eb); }
    .kpi-amber::before   { background: linear-gradient(90deg, #f59e0b, #d97706); }

    .kpi-box:hover {
        transform: translateY(-4px);
        box-shadow: 0 14px 24px -6px rgba(15, 23, 42, 0.09);
    }

    .kpi-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 12px;
    }

    .kpi-label {
        font-size: 11px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.7px;
        color: #64748b;
    }

    .kpi-icon {
        width: 44px;
        height: 44px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
    }
    .icon-emerald { background: linear-gradient(135deg, #d1fae5, #a7f3d0); color: #047857; }
    .icon-rose    { background: linear-gradient(135deg, #ffe4e6, #fecdd3); color: #be123c; }
    .icon-blue    { background: linear-gradient(135deg, #dbeafe, #bfdbfe); color: #1d4ed8; }
    .icon-amber   { background: linear-gradient(135deg, #fef3c7, #fde68a); color: #b45309; }

    .kpi-value {
        font-size: 22px;
        font-weight: 800;
        color: #0f172a;
        letter-spacing: -0.5px;
        margin-bottom: 8px;
    }

    .kpi-foot {
        font-size: 11.5px;
        font-weight: 600;
        color: #64748b;
        display: flex;
        align-items: center;
        gap: 6px;
    }

    /* Section Cards */
    .section-card {
        background: #ffffff;
        border-radius: var(--card-radius);
        padding: 22px 24px;
        border: 1px solid #e2e8f0;
        box-shadow: 0 4px 12px -2px rgba(15, 23, 42, 0.04);
        margin-bottom: 22px;
    }

    .section-title {
        font-size: 15.5px;
        font-weight: 800;
        color: #0f172a;
        margin-bottom: 18px;
        display: flex;
        align-items: center;
        gap: 9px;
    }

    /* User & Expense Cards */
    .modern-mini-card {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 14px 16px;
        transition: all 0.2s ease;
        height: 100%;
    }
    .modern-mini-card:hover {
        background: #ffffff;
        border-color: #cbd5e1;
        box-shadow: 0 8px 18px -4px rgba(15, 23, 42, 0.07);
        transform: translateY(-2px);
    }

    .user-avatar {
        width: 38px;
        height: 38px;
        border-radius: 11px;
        background: linear-gradient(135deg, #2563eb 0%, #1e40af 100%);
        color: white;
        font-weight: 800;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 15px;
        flex-shrink: 0;
    }
    .expense-avatar {
        width: 38px;
        height: 38px;
        border-radius: 11px;
        background: linear-gradient(135deg, #f43f5e 0%, #be123c 100%);
        color: white;
        font-weight: 800;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 15px;
        flex-shrink: 0;
    }

    .user-revenue-badge {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        padding: 8px 12px;
        margin-top: 12px;
    }

    .exp-progress-wrap {
        height: 6px;
        background: #fee2e2;
        border-radius: 99px;
        overflow: hidden;
        margin-top: 8px;
    }
    .exp-progress-bar {
        height: 100%;
        background: linear-gradient(90deg, #f43f5e, #dc2626);
        border-radius: 99px;
    }
</style>

<div class="main-content">
    <div class="dashboard-container">

        <!-- Hero Banner -->
        <div class="dash-hero-card">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 position-relative" style="z-index: 1;">
                <div>
                    <h3 class="dash-title">
                        <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-primary bg-opacity-25 p-2">
                            <i class="fa-solid fa-chart-pie text-info"></i>
                        </span>
                        {{ $isAdmin ? 'Executive Sales & Expense Dashboard' : 'My Performance Dashboard' }}
                    </h3>
                    <span class="dash-subtitle">
                        <i class="fa-regular fa-clock me-1"></i> {{ now()->format('l, d M Y') }} &bull; Live synced with Sales Report &amp; Chart of Accounts
                    </span>
                </div>

                <div class="d-flex align-items-center gap-2">
                    <div class="period-switcher">
                        <a href="{{ route('home', ['period' => 'daily']) }}" class="{{ $period === 'daily' ? 'active' : '' }}">Daily</a>
                        <a href="{{ route('home', ['period' => 'weekly']) }}" class="{{ $period === 'weekly' ? 'active' : '' }}">Weekly</a>
                        <a href="{{ route('home', ['period' => 'monthly']) }}" class="{{ $period === 'monthly' ? 'active' : '' }}">Monthly</a>
                    </div>
                </div>
            </div>
        </div>

        <!-- Top KPI Cards -->
        <div class="row g-3 mb-4">
            <div class="col-xl-3 col-md-6">
                <div class="kpi-box kpi-emerald">
                    <div class="kpi-header">
                        <span class="kpi-label">Net Sales ({{ ucfirst($period) }})</span>
                        <div class="kpi-icon icon-emerald">
                            <i class="fa-solid fa-wallet"></i>
                        </div>
                    </div>
                    <div class="kpi-value">Rs. {{ number_format($filteredSalesAmount, 2) }}</div>
                    <div class="kpi-foot">
                        <span class="badge bg-success-subtle text-success fw-bold px-2 py-1 rounded-pill"><i class="fa-solid fa-arrow-trend-up me-1"></i>Merged Net</span>
                        <span>Matches Sales Report</span>
                    </div>
                </div>
            </div>

            <div class="col-xl-3 col-md-6">
                <div class="kpi-box kpi-rose">
                    <div class="kpi-header">
                        <span class="kpi-label">Total Expenses ({{ ucfirst($period) }})</span>
                        <div class="kpi-icon icon-rose">
                            <i class="fa-solid fa-money-bill-trend-up"></i>
                        </div>
                    </div>
                    <div class="kpi-value text-danger">Rs. {{ number_format($totalExpenses, 2) }}</div>
                    <div class="kpi-foot">
                        <span class="badge bg-danger-subtle text-danger fw-bold px-2 py-1 rounded-pill"><i class="fa-solid fa-layer-group me-1"></i>{{ count($groupExpenseCards) }} Groups</span>
                        <span>Chart of Accounts</span>
                    </div>
                </div>
            </div>

            <div class="col-xl-3 col-md-6">
                <div class="kpi-box kpi-blue">
                    <div class="kpi-header">
                        <span class="kpi-label">Total Orders ({{ ucfirst($period) }})</span>
                        <div class="kpi-icon icon-blue">
                            <i class="fa-solid fa-receipt"></i>
                        </div>
                    </div>
                    <div class="kpi-value">{{ number_format($filteredSalesCount) }} <span class="fs-6 text-muted fw-semibold">Invoices</span></div>
                    <div class="kpi-foot">
                        <span class="badge bg-primary-subtle text-primary fw-bold px-2 py-1 rounded-pill"><i class="fa-solid fa-circle-check me-1"></i>Posted</span>
                        <span>Actual sales only</span>
                    </div>
                </div>
            </div>

            <div class="col-xl-3 col-md-6">
                <div class="kpi-box kpi-amber">
                    <div class="kpi-header">
                        <span class="kpi-label">Account Access</span>
                        <div class="kpi-icon icon-amber">
                            <i class="fa-solid fa-user-shield"></i>
                        </div>
                    </div>
                    <div class="kpi-value text-truncate" style="font-size: 19px; line-height: 1.35;">
                        {{ $isAdmin ? 'All Staff Members' : Auth::user()->name }}
                    </div>
                    <div class="kpi-foot">
                        <span class="badge bg-warning-subtle text-warning-emphasis fw-bold px-2 py-1 rounded-pill">{{ $isAdmin ? 'Admin Rights' : 'User Rights' }}</span>
                        <span>{{ $isAdmin ? count($userCards).' Active Users' : 'Personal View' }}</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- Analytics Chart + Group-Wise Expenses Row -->
        <div class="row g-3 mb-4">
            <div class="col-lg-8">
                <div class="section-card h-100 mb-0">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h4 class="section-title mb-0">
                            <i class="fa-solid fa-chart-column text-primary"></i> Sales Performance Graph
                        </h4>
                        <span class="badge bg-primary-subtle text-primary fw-bold px-3 py-1 rounded-pill font-monospace">Revenue (Rs.) &bull; {{ ucfirst($period) }}</span>
                    </div>
                    <div style="height: 330px;">
                        <canvas id="salesAnalyticsChart"></canvas>
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="section-card h-100 mb-0 d-flex flex-column">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h4 class="section-title mb-0">
                            <i class="fa-solid fa-file-invoice-dollar text-danger"></i> Group Expenses
                        </h4>
                        <span class="badge bg-danger-subtle text-danger fw-bold px-2 py-1 rounded-pill">{{ ucfirst($period) }}</span>
                    </div>

                    <div class="d-flex flex-column gap-2 overflow-auto" style="max-height: 330px;">
                        @php $maxExp = max(1, collect($groupExpenseCards)->max('total_amount') ?? 1); @endphp
                        @forelse($groupExpenseCards as $ge)
                            @php $pct = min(100, max(4, round(($ge['total_amount'] / $maxExp) * 100))); @endphp
                            <div class="modern-mini-card" style="height: auto;">
                                <div class="d-flex align-items-center justify-content-between gap-2">
                                    <div class="d-flex align-items-center gap-2 text-truncate">
                                        <div class="expense-avatar" style="width: 32px; height: 32px; font-size: 13px;">
                                            {{ strtoupper(substr($ge['group_name'], 0, 1)) }}
                                        </div>
                                        <div class="text-truncate">
                                            <div class="fw-bold text-dark text-truncate" style="font-size: 13px;">{{ $ge['group_name'] }}</div>
                                            <small class="text-muted" style="font-size: 10.5px;">{{ count($ge['accounts']) }} Expense A/c</small>
                                        </div>
                                    </div>
                                    <div class="text-end flex-shrink-0">
                                        <strong class="text-danger" style="font-size: 14px;">Rs. {{ number_format($ge['total_amount'], 0) }}</strong>
                                    </div>
                                </div>
                                <div class="exp-progress-wrap">
                                    <div class="exp-progress-bar" style="width: {{ $ge['total_amount'] > 0 ? $pct : 0 }}%;"></div>
                                </div>
                                @php $nonZeroAccs = collect($ge['accounts'])->filter(fn($a) => abs($a['amount']) > 0.001); @endphp
                                @if($nonZeroAccs->isNotEmpty())
                                    <div class="mt-2 pt-2 border-top" style="font-size: 11px;">
                                        @foreach($nonZeroAccs as $accItem)
                                            <div class="d-flex justify-content-between text-muted">
                                                <span class="text-truncate me-2">{{ $accItem['title'] }}</span>
                                                <span class="fw-semibold text-dark">{{ number_format($accItem['amount'], 0) }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @empty
                            <div class="p-4 text-center text-muted">
                                <i class="fa-solid fa-inbox fs-3 mb-2 d-block"></i> No expense accounts assigned to groups.
                            </div>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>

        <!-- User Sales Breakdown Grid -->
        <div class="section-card mb-0">
            <h4 class="section-title">
                <i class="fa-solid fa-users text-primary"></i>
                {{ $isAdmin ? 'User Sales Breakdown' : 'My Performance Overview' }}
                <span class="badge bg-light text-dark border ms-auto small font-monospace">{{ ucfirst($period) }} View</span>
            </h4>

            <div class="row g-3">
                @forelse($userCards as $idx => $uc)
                    <div class="col-sm-6 col-md-4 col-xl-3">
                        <div class="modern-mini-card">
                            <div class="d-flex align-items-center gap-3">
                                <div class="user-avatar">
                                    {{ strtoupper(substr($uc['name'], 0, 1)) }}
                                </div>
                                <div class="text-truncate flex-grow-1">
                                    <h6 class="fw-bold mb-0 text-dark text-truncate" style="font-size: 13.5px;">{{ $uc['name'] }}</h6>
                                    <small class="text-muted d-block text-truncate" style="font-size: 11px;">{{ $uc['email'] }}</small>
                                </div>
                                @if($idx < 3 && $uc['total_amount'] > 0)
                                    <span class="badge bg-warning-subtle text-warning-emphasis rounded-pill px-2">#{{ $idx + 1 }}</span>
                                @endif
                            </div>
                            <div class="user-revenue-badge d-flex justify-content-between align-items-center">
                                <div>
                                    <span class="text-muted d-block" style="font-size: 10px; font-weight: 700; text-transform: uppercase;">Net Sales</span>
                                    <strong class="text-success" style="font-size: 15px;">Rs. {{ number_format($uc['total_amount'], 0) }}</strong>
                                </div>
                                <div class="text-end">
                                    <span class="text-muted d-block" style="font-size: 10px; font-weight: 700; text-transform: uppercase;">Orders</span>
                                    <span class="badge bg-primary text-white fw-bold px-2 py-1">{{ $uc['total_orders'] }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="col-12">
                        <div class="p-4 text-center text-muted">
                            <i class="fa-solid fa-inbox fs-3 mb-2 d-block"></i> No sales activity found for this period.
                        </div>
                    </div>
                @endforelse
            </div>
        </div>

    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const ctx = document.getElementById('salesAnalyticsChart').getContext('2d');
    const chartLabels = @json($chartData['labels']);
    const chartSales = @json($chartData['sales']);

    const gradient = ctx.createLinearGradient(0, 0, 0, 320);
    gradient.addColorStop(0, 'rgba(37, 99, 235, 0.9)');
    gradient.addColorStop(1, 'rgba(59, 130, 246, 0.15)');

    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: chartLabels,
            datasets: [{
                label: 'Sales (Rs.)',
                data: chartSales,
                backgroundColor: gradient,
                borderColor: '#2563eb',
                borderWidth: 1.5,
                borderRadius: 8,
                barPercentage: 0.55,
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: '#0f172a',
                    padding: 12,
                    titleFont: { size: 13, weight: 'bold' },
                    bodyFont: { size: 13 },
                    callbacks: {
                        label: function(context) {
                            return 'Net Sales: Rs. ' + context.parsed.y.toLocaleString('en-US', { minimumFractionDigits: 2 });
                        }
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    grid: { color: '#f1f5f9', drawBorder: false },
                    ticks: {
                        color: '#64748b',
                        font: { size: 11, weight: '600' },
                        callback: function(value) {
                            if (value >= 1000000) return 'Rs. ' + (value / 1000000).toFixed(1) + 'M';
                            if (value >= 1000) return 'Rs. ' + (value / 1000).toFixed(0) + 'k';
                            return 'Rs. ' + value;
                        }
                    }
                },
                x: {
                    grid: { display: false },
                    ticks: { color: '#475569', font: { size: 11, weight: '600' } }
                }
            }
        }
    });
});
</script>
@endsection
