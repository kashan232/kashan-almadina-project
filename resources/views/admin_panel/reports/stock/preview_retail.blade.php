<!DOCTYPE html>
<html lang="en">
<head>
    @include('admin_panel.reports.partials.report_global_zoom')
    <meta charset="UTF-8">
    <title>Stock Report — With Retail</title>
    <style>
        @page {
            size: a5;
            margin: 4mm 3mm 4mm 3mm;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 10px;
            color: #000;
            margin: 0;
            padding: 8mm;
            background: #fff;
        }
        .no-print {
            padding: 10px;
            background: #f8f9fa;
            border-bottom: 1px solid #ddd;
            text-align: center;
            margin-bottom: 16px;
        }
        .company-name {
            text-align: center;
            color: #8e24aa;
            font-size: 18px;
            font-weight: bold;
            margin-bottom: 4px;
        }
        .report-header {
            text-align: center;
            position: relative;
            margin-bottom: 12px;
        }
        .report-title {
            color: #0d47a1;
            font-size: 18px;
            font-weight: bold;
            margin: 0 0 4px 0;
        }
        .report-type {
            color: #333;
            font-size: 13px;
            font-weight: bold;
            text-decoration: underline;
            margin-bottom: 6px;
        }
        .date-range {
            font-size: 11px;
            font-weight: bold;
        }
        .date-range span { text-decoration: underline; }
        .generated-date {
            position: absolute;
            right: 0;
            top: 0;
            font-size: 10px;
            color: #555;
        }
        .dt-line {
            font-size: 10px;
            font-weight: bold;
            margin-bottom: 8px;
            color: #555;
        }
        .section-title {
            font-size: 12px;
            font-weight: bold;
            margin: 14px 0 6px;
            color: #0d47a1;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid #000;
            margin-bottom: 10px;
        }
        th {
            background: #d9d9d9;
            border: 1px solid #000;
            padding: 4px 5px;
            font-size: 10px;
            font-weight: bold;
            text-align: center;
        }
        th.physical-col { background: #1565c0; color: #fff; }
        th.hold-col { background: #e65100; color: #fff; }
        td {
            border: 1px solid #666;
            padding: 3px 5px;
            font-size: 10px;
        }
        td.physical-col {
            background: #e3f2fd;
            color: #0d47a1;
            font-weight: 600;
        }
        td.hold-col {
            background: #fff3e0;
            color: #bf360c;
            font-weight: 600;
        }
        .sno { text-align: center; width: 5%; }
        .item { text-align: left; }
        .num { text-align: right; }
        .total-row td {
            font-weight: bold;
            background: #eceff1;
        }
        .brand-title-row td {
            background: #eceff1;
            font-weight: bold;
            color: #0d47a1;
            padding: 3px 6px;
            font-size: 10px;
            text-align: left;
            border-top: 1px solid #000;
            border-bottom: 1px solid #777;
        }
        .brand-total-row td {
            font-weight: bold;
            background: #f5f5f5;
            border-top: 1px solid #777;
            border-bottom: 1px solid #000;
        }
        .total-label { text-align: right; color: #1565c0; }
        .total-val { text-align: right; background: #e3f2fd !important; }
        .total-val-hold { text-align: right; background: #fff3e0 !important; color: #bf360c; }
        .total-val-amt { text-align: right; background: #f3e5f5 !important; color: #6a1b9a; }
        .grand-row td {
            font-weight: bold;
            background: #cfd8dc;
            border-top: 2px solid #000;
        }
        .empty-msg {
            text-align: center;
            padding: 30px;
            font-size: 12px;
        }
    </style>
</head>
<body>
    <div class="no-print" style="padding:8px;background:#f8f9fa;border-bottom:1px solid #ddd;margin-bottom:8px;text-align:center;">
        <button onclick="window.print()" style="padding:6px 18px;font-weight:bold;cursor:pointer;background:#0d6efd;color:#fff;border:none;border-radius:4px;">Print Report</button>
        <button onclick="if(window.history.length > 1){ window.history.back(); } else { window.close(); }" style="padding:6px 18px;margin-left:8px;cursor:pointer;background:#6c757d;color:#fff;border:none;border-radius:4px;">Close</button>
        <button onclick="exportReportToExcel()" style="padding:6px 18px;margin-left:8px;font-weight:bold;cursor:pointer;background:#2e7d32;color:#fff;border:none;border-radius:4px;"><i class="fa fa-file-excel-o"></i> Export to Excel</button>
        <button onclick="exportReportToPDF()" style="padding:6px 18px;margin-left:8px;font-weight:bold;cursor:pointer;background:#d32f2f;color:#fff;border:none;border-radius:4px;"><i class="fa fa-file-pdf-o"></i> Export to PDF</button>

        <form id="pdfExportForm" method="POST" action="{{ route('reports.stock.pdf') }}" target="_blank" style="display:none;">
            @csrf
            @foreach(request()->all() as $name => $value)
                @if(is_array($value))
                    @foreach($value as $v)
                        <input type="hidden" name="{{ $name }}[]" value="{{ $v }}">
                    @endforeach
                @elseif($name !== '_token')
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endif
            @endforeach
        </form>
    </div>

    @php
        $fmt = fn($v) => abs((float)$v) < 0.0001 ? '' : number_format((float)$v, 0);
        $fmtPrice = fn($v) => abs((float)$v) < 0.0001 ? '' : number_format((float)$v, 0);
    @endphp

    <div class="company-name">AL-MADINA TRADERS</div>
    <div class="report-header">
        <div class="generated-date">{{ $generated_at->format('l, F j, Y') }}</div>
        <h1 class="report-title">Stock Report</h1>
        <div class="report-type">With Retail (Physical &amp; Hold Stock)</div>
        <div class="date-range">
            From: <span>{{ $from_date ? \Carbon\Carbon::parse($from_date)->format('d-m-y') : '' }}</span>
            &nbsp;&nbsp;To: <span>{{ $to_date ? \Carbon\Carbon::parse($to_date)->format('d-m-y') : '' }}</span>
        </div>
    </div>
    <div class="dt-line">Date and Time: {{ $generated_at->format('d-m-y g:i:s A') }}</div>

    @forelse($groups as $group)
        <div class="section-title">{{ $group['warehouse_label'] }}</div>

        <table class="stock-retail-table">
            <thead>
                <tr>
                    <th class="sno">S#</th>
                    <th>Items</th>
                    <th class="physical-col" style="width:9%;">Physical Qty</th>
                    <th class="hold-col" style="width:9%;">Hold Qty</th>
                    <th style="width:9%;">Actual Qty</th>
                    <th style="width:12%;">Retail Price</th>
                    <th style="width:14%;">Retail Amount</th>
                </tr>
            </thead>
            <tbody>
                @php $sno = 1; @endphp
                @if(!empty($group['brand_groups']))
                    @foreach($group['brand_groups'] as $brand)
                    <tr class="brand-title-row">
                        <td colspan="7">{{ strtoupper($brand['brand_name']) }}</td>
                    </tr>
                    @foreach($brand['rows'] as $row)
                    <tr>
                        <td class="sno">{{ $sno++ }}</td>
                        <td class="item">{{ $row['product_name'] }}</td>
                        <td class="physical-col num">{{ $fmt($row['physical_qty']) }}</td>
                        <td class="hold-col num">{{ $fmt($row['hold_qty']) }}</td>
                        <td class="num">{{ $fmt($row['actual_qty'] ?? ($row['physical_qty'] - $row['hold_qty'])) }}</td>
                        <td class="num">{{ $fmtPrice($row['retail_price']) }}</td>
                        <td class="num">{{ $fmt($row['retail_amount']) }}</td>
                    </tr>
                    @endforeach
                    <tr class="brand-total-row">
                        <td colspan="2" class="total-label" style="text-align:right;">{{ strtoupper($brand['brand_name']) }} Total:</td>
                        <td class="total-val num">{{ $fmt($brand['totals']['physical_qty']) }}</td>
                        <td class="total-val-hold num">{{ $fmt($brand['totals']['hold_qty']) }}</td>
                        <td class="total-val num">{{ $fmt($brand['totals']['actual_qty'] ?? ($brand['totals']['physical_qty'] - $brand['totals']['hold_qty'])) }}</td>
                        <td></td>
                        <td class="total-val-amt num">{{ $fmt($brand['totals']['retail_amount']) }}</td>
                    </tr>
                    @endforeach
                @else
                    @foreach($group['rows'] as $i => $row)
                    <tr>
                        <td class="sno">{{ $i + 1 }}</td>
                        <td class="item">{{ $row['product_name'] }}</td>
                        <td class="physical-col num">{{ $fmt($row['physical_qty']) }}</td>
                        <td class="hold-col num">{{ $fmt($row['hold_qty']) }}</td>
                        <td class="num">{{ $fmt($row['actual_qty'] ?? ($row['physical_qty'] - $row['hold_qty'])) }}</td>
                        <td class="num">{{ $fmtPrice($row['retail_price']) }}</td>
                        <td class="num">{{ $fmt($row['retail_amount']) }}</td>
                    </tr>
                    @endforeach
                @endif
                <tr class="total-row">
                    <td colspan="2" class="total-label" style="text-align:right;">{{ $group['warehouse_label'] }} Total:</td>
                    <td class="total-val num">{{ $fmt($group['totals']['physical_qty']) }}</td>
                    <td class="total-val-hold num">{{ $fmt($group['totals']['hold_qty']) }}</td>
                    <td class="total-val num">{{ $fmt($group['totals']['actual_qty'] ?? ($group['totals']['physical_qty'] - $group['totals']['hold_qty'])) }}</td>
                    <td></td>
                    <td class="total-val-amt num">{{ $fmt($group['totals']['retail_amount']) }}</td>
                </tr>
            </tbody>
        </table>
    @empty
        <p class="empty-msg">No physical or hold stock found for selected filters.</p>
    @endforelse

    @if(!empty($groups))
    <table class="grand-total-table">
        <tbody>
            <tr class="grand-row">
                <td class="sno"></td>
                <td class="total-label" style="width:42%;">Grand Total:</td>
                <td class="total-val num" style="width:9%;">{{ $fmt($grand['physical_qty']) }}</td>
                <td class="total-val-hold num" style="width:9%;">{{ $fmt($grand['hold_qty']) }}</td>
                <td class="total-val num" style="width:9%;">{{ $fmt($grand['actual_qty'] ?? ($grand['physical_qty'] - $grand['hold_qty'])) }}</td>
                <td style="width:12%;"></td>
                <td class="total-val-amt num" style="width:14%;">{{ $fmt($grand['retail_amount']) }}</td>
            </tr>
        </tbody>
    </table>
    @endif

    <script src="https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js"></script>
    <script>
        function exportReportToExcel() {
            var tables = document.querySelectorAll("table.stock-retail-table, table.grand-total-table");
            if (tables.length === 0) return;
            var tempTable = document.createElement("table");
            tables.forEach(function(tbl) {
                var clone = tbl.cloneNode(true);
                Array.from(clone.querySelectorAll("tr")).forEach(function(row) {
                    tempTable.appendChild(row.cloneNode(true));
                });
            });
            var wb = XLSX.utils.table_to_book(tempTable, {sheet: "With Retail Stock"});
            var fileName = "Stock_Report_With_Retail_{{ $from_date }}_to_{{ $to_date }}.xlsx";
            XLSX.writeFile(wb, fileName);
        }
        function exportReportToPDF() {
            var form = document.getElementById("pdfExportForm");
            if (form) {
                form.submit();
            } else {
                window.location.href = "{{ route('reports.stock.pdf') }}" + window.location.search;
            }
        }
    </script>
</body>
</html>
