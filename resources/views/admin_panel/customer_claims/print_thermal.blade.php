@php
    $hasReplacement = ($claim->claim_type === 'credit_note') && ($claim->replacement_product_id || ($claim->replacement_sales_price ?? 0) > 0);
    $thermalHeightMm = $hasReplacement ? 175 : 145;
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Thermal Receipt - Claim {{ $claim->claim_no }}</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/css/font-awesome.min.css">
    <style>
        @page {
            size: 80mm {{ $thermalHeightMm }}mm;
            margin: 0mm !important;
        }
        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            margin: 0;
            padding: 0;
            background: #4a4d50;
            color: #000;
        }

        .no-print-toolbar {
            position: sticky;
            top: 0;
            z-index: 9999;
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 8px 16px;
            background: #212529;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
        }
        .toolbar-info {
            color: #fff;
            font-size: 13px;
            font-weight: 600;
        }
        .toolbar-actions {
            display: flex;
            gap: 8px;
        }
        .btn-toolbar {
            padding: 6px 14px;
            font-size: 12px;
            font-weight: 600;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .btn-print { background: #e91e63; color: #fff; }
        .btn-print:hover { background: #d81b60; }
        .btn-close-tb { background: #6c757d; color: #fff; }
        .btn-close-tb:hover { background: #5c636a; }

        .receipt-container {
            width: 76mm;
            max-width: 100%;
            margin: 15px auto;
            background: #fff;
            padding: 3mm 4mm;
            box-shadow: 0 4px 15px rgba(0,0,0,0.3);
            font-weight: 700;
            color: #000;
        }
        .receipt-container * {
            font-weight: 700 !important;
            color: #000 !important;
        }

        .header-top { text-align: center; }
        .brand-name {
            font-family: 'Times New Roman', Times, serif;
            font-size: 20px;
            font-weight: 900 !important;
            line-height: 1.1;
            margin: 0;
        }
        .brand-sub {
            font-size: 9.5px;
            margin-top: 2px;
            line-height: 1.25;
        }
        .order-badge {
            display: inline-block;
            border: 2px solid #000;
            border-radius: 4px;
            padding: 2px 10px;
            margin: 6px auto 4px auto;
            font-size: 11px;
            font-weight: 900 !important;
            text-transform: uppercase;
        }
        .divider-thick {
            border-top: 2px solid #000;
            margin: 5px 0;
        }
        .divider-dashed {
            border-top: 1px dashed #000;
            margin: 5px 0;
        }

        .meta-sec {
            font-size: 10px;
            line-height: 1.45;
            margin-bottom: 4px;
        }
        .meta-row {
            display: flex;
            justify-content: space-between;
            gap: 6px;
        }
        .meta-lbl { font-weight: 800 !important; white-space: nowrap; }
        .meta-val { text-align: right; word-break: break-word; }

        .sec-title {
            font-size: 10.5px;
            font-weight: 900 !important;
            text-transform: uppercase;
            background: #e9ecef;
            border: 1.5px solid #000;
            padding: 2px 4px;
            margin: 5px 0 3px 0;
            text-align: center;
        }

        .th-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 10px;
            margin-top: 2px;
        }
        .th-table td {
            border: 1.5px solid #000 !important;
            padding: 3px 4px;
            vertical-align: top;
        }
        .th-table td.lbl {
            width: 38%;
            background: #f8f9fa;
            font-weight: 800 !important;
        }
        .th-table td.val {
            width: 62%;
        }

        .remarks-box {
            border: 1px dashed #000;
            padding: 4px 5px;
            font-size: 9.5px;
            margin-top: 5px;
            line-height: 1.3;
        }

        .sig-section {
            margin-top: 32px;
            display: flex;
            justify-content: space-between;
            font-size: 9.5px;
            padding: 0 2px;
        }
        .sig-box {
            border-top: 1.5px solid #000;
            width: 46%;
            text-align: center;
            padding-top: 3px;
            line-height: 1.25;
        }
        .footer-note {
            text-align: center;
            font-size: 9px;
            margin-top: 8px;
        }

        @media print {
            @page {
                size: 80mm {{ $thermalHeightMm }}mm;
                margin: 0mm !important;
            }
            body {
                background: #fff !important;
                margin: 0 !important;
                padding: 1.5mm 2.5mm !important;
                width: 76mm !important;
            }
            .no-print-toolbar { display: none !important; }
            .receipt-container {
                width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                box-shadow: none !important;
                border: none !important;
                page-break-inside: avoid !important;
            }
            .th-table, .sig-section {
                page-break-inside: avoid !important;
            }
        }
    </style>
</head>
<body onload="triggerClaimThermalPrint()">

    <div class="no-print-toolbar">
        <div class="toolbar-info">
            <i class="fa fa-ticket"></i> Customer Claim {{ $claim->claim_no }} &bull; Thermal Print (80mm)
        </div>
        <div class="toolbar-actions">
            <button class="btn-toolbar btn-print" onclick="triggerClaimThermalPrint()">
                <i class="fa fa-print"></i> Print Thermal
            </button>
            <button class="btn-toolbar btn-close-tb" onclick="window.close()">
                <i class="fa fa-times"></i> Close
            </button>
        </div>
    </div>

    <div class="receipt-container">
        <div class="header-top">
            <h1 class="brand-name">Al-Madina Traders</h1>
            <div class="brand-sub">Shop# 2, United Hotel, Qazi Qayoom Road, Hyderabad.</div>
            <div class="brand-sub">Mob/Whatsapp: 0312-0252899, Tel: 022-2780942</div>
            <div class="order-badge">Customer Claim Receipt</div>
        </div>

        <div class="divider-thick"></div>

        <div class="meta-sec">
            <div class="meta-row">
                <span class="meta-lbl">Claim #: {{ $claim->claim_no }}</span>
                <span class="meta-val">Date: {{ $claim->claim_date ? \Carbon\Carbon::parse($claim->claim_date)->format('d-m-Y') : date('d-m-Y') }}</span>
            </div>
            <div class="meta-row">
                <span class="meta-lbl">Type: {{ $claim->claim_type_label }}</span>
                <span class="meta-val">Status: {{ strtoupper($claim->status ?? 'Unposted') }}</span>
            </div>
            <div class="meta-row">
                <span class="meta-lbl">Party:</span>
                <span class="meta-val">{{ $claim->party_name }}</span>
            </div>
            @if($claim->creator)
            <div class="meta-row">
                <span class="meta-lbl">User:</span>
                <span class="meta-val">{{ $claim->creator->name }}</span>
            </div>
            @endif
        </div>

        <div class="sec-title">Claimed / Received Item</div>
        <table class="th-table">
            <tr>
                <td class="lbl">Product</td>
                <td class="val">{{ $claim->product->name ?? 'N/A' }}</td>
            </tr>
            <tr>
                <td class="lbl">Card / Serial #</td>
                <td class="val">{{ $claim->warranty_card_no ?: '-' }}{{ $claim->serial_no ? ' / ' . $claim->serial_no : '' }}</td>
            </tr>
            @if($claim->purchase_date)
            <tr>
                <td class="lbl">Purchase Date</td>
                <td class="val">{{ \Carbon\Carbon::parse($claim->purchase_date)->format('d-m-Y') }}</td>
            </tr>
            @endif
            <tr>
                <td class="lbl">Warehouse</td>
                <td class="val">{{ $claim->warehouse->warehouse_name ?? 'Shop' }}</td>
            </tr>
            @if(($claim->sales_price ?? 0) > 0)
            <tr>
                <td class="lbl">Claim Value</td>
                <td class="val">Rs. {{ number_format((float)$claim->sales_price, 0) }}</td>
            </tr>
            @endif
        </table>

        @if($hasReplacement)
        <div class="sec-title">Replacement / Credit Note</div>
        <table class="th-table">
            <tr>
                <td class="lbl">New Product</td>
                <td class="val">{{ $claim->replacementProduct->name ?? '-' }}</td>
            </tr>
            <tr>
                <td class="lbl">From Warehouse</td>
                <td class="val">{{ $claim->replacementFromWarehouse->warehouse_name ?? 'Shop' }}</td>
            </tr>
            <tr>
                <td class="lbl">Rep. Price</td>
                <td class="val">Rs. {{ number_format((float)($claim->replacement_sales_price ?? 0), 0) }}</td>
            </tr>
            <tr>
                <td class="lbl">Difference</td>
                <td class="val">Rs. {{ number_format((float)($claim->difference_amount ?? 0), 0) }}</td>
            </tr>
        </table>
        @endif

        @if(!empty($claim->remarks))
        <div class="remarks-box">
            <strong>Remarks:</strong> {{ $claim->remarks }}
        </div>
        @endif

        <div class="sig-section">
            <div class="sig-box">Customer Sign</div>
            <div class="sig-box">Authorized Sign</div>
        </div>

        <div class="divider-dashed"></div>
        <div class="footer-note">
            Printed: {{ now()->format('d-m-Y h:i A') }}<br>
            Thank you for your business!
        </div>
    </div>

    <script>
        function triggerClaimThermalPrint() {
            setTimeout(function() {
                window.print();
            }, 250);
        }
    </script>
</body>
</html>
