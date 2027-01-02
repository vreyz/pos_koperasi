<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 10mm; }
        body { font-family: 'Inter', 'Helvetica', 'Arial', sans-serif; margin:0; background:#fff; color:#0f172a; }
        .sheet { max-width: 900px; margin: 0 auto; background:white; padding:0; }
        .header { display:flex; justify-content: space-between; align-items: flex-start; gap:16px; border-bottom:1px solid #e2e8f0; padding-bottom:12px; }
        .muted { color:#475569; font-size:12px; }
        .badge { display:inline-block; padding:4px 10px; border-radius:999px; background:#e0f2fe; color:#0284c7; font-weight:700; font-size:12px; text-align:right; }
        .doc { text-align:right; min-width:180px; }
        .doc-number { font-size:17px; font-weight:800; margin:4px 0; }
        .section { border:1px solid #e2e8f0; border-radius:12px; padding:12px; margin-top:12px; }
        .section-title { font-size:11px; text-transform: uppercase; color:#64748b; letter-spacing:0.5px; font-weight:700; margin-bottom:6px; }
        .grid-2 { display:grid; grid-template-columns: repeat(auto-fit, minmax(240px,1fr)); gap:12px; }
        .stat { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:10px; }
        .stat-label { font-size:11px; color:#64748b; text-transform:uppercase; letter-spacing:0.4px; }
        .stat-value { font-size:16px; font-weight:800; margin-top:4px; color:#0f172a; }
        .stat-positive { color:#16a34a; }
        .stat-warning { color:#c2410c; }
        table { width:100%; border-collapse: collapse; margin-top:6px; }
        th, td { padding:6px 0; font-size:13px; text-align:left; }
        th { color:#64748b; text-transform: uppercase; letter-spacing:0.4px; font-size:11px; border-bottom:1px solid #e2e8f0; }
        tr + tr td { border-top:1px solid #e2e8f0; }
        .footer { margin-top:14px; display:flex; justify-content: space-between; align-items:center; gap:10px; }
        .barcode img { height: 34px; max-width: 220px; }
    </style>
</head>
<body>
    <div class="sheet">
        @include('pdf._kop', ['logoHeight' => 46, 'nameSize' => 16])
        <div class="header">
            <div class="doc">
                <div class="badge">Nota Barang</div>
                <div class="doc-number">{{ $receivable->invoice }}</div>
                <div class="muted">Jatuh tempo: {{ $receivable->due_date ?? '-' }}</div>
            </div>
        </div>

        <div class="section grid-2">
            <div>
                <div class="section-title">Pelanggan</div>
                <div style="font-weight:700; font-size:14px;">{{ $receivable->customer->name ?? 'Umum' }}</div>
                @if($receivable->customer?->phone)<div class="muted">{{ $receivable->customer->phone }}</div>@endif
            </div>
            <div class="grid-2" style="gap:10px;">
                <div class="stat">
                    <div class="stat-label">Total</div>
                    <div class="stat-value">{{ number_format($receivable->total,0,',','.') }}</div>
                </div>
                <div class="stat">
                    <div class="stat-label">Terbayar</div>
                    <div class="stat-value stat-positive">{{ number_format($receivable->paid,0,',','.') }}</div>
                </div>
                <div class="stat" style="grid-column: span 2;">
                    <div class="stat-label">Sisa</div>
                    <div class="stat-value stat-warning">
                        {{ number_format(max(0, $receivable->total - $receivable->paid),0,',','.') }}
                    </div>
                </div>
            </div>
        </div>

        <div class="section">
            <div class="section-title">Riwayat Pembayaran</div>
            <table>
                <thead>
                    <tr>
                        <th style="width:35%;">Tanggal</th>
                        <th style="width:35%;">Metode</th>
                        <th style="text-align:right;">Jumlah</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($receivable->payments as $pay)
                    <tr>
                        <td>{{ \Carbon\Carbon::parse($pay->paid_at)->format('d M Y') }}</td>
                        <td>{{ strtoupper($pay->method ?? '-') }}</td>
                        <td style="text-align:right;">{{ number_format($pay->amount,0,',','.') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="3" style="color:#94a3b8; text-align:center;">Belum ada pembayaran</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        <div class="footer">
            <div class="muted" style="font-size:11px;">Dicetak pada {{ now()->format('d M Y') }}</div>
            <div class="barcode" style="text-align:right;">
                <img src="{{ $barcode }}" alt="barcode">
                <div style="font-size:10px; text-align:right;">{{ $receivable->invoice }}</div>
            </div>
        </div>
    </div>
</body>
</html>
