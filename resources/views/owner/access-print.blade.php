<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Access log - Marinduqueño's Litson Manok</title>
  <link href="{{ asset('vendor/bootstrap.min.css') }}" rel="stylesheet">
  <style>
    @font-face { font-family: 'DM Sans'; src: url('{{ asset('fonts/DMSans-Variable.ttf') }}') format('truetype'); font-weight: 100 1000; }
    @font-face { font-family: 'Bitter'; src: url('{{ asset('fonts/Bitter-Variable.ttf') }}') format('truetype'); font-weight: 100 900; }
    body { font-family: 'DM Sans', system-ui, sans-serif; color: #1D2B21; background: #fff; font-size: 12px; padding: 24px; }
    h1 { font-family: 'Bitter', Georgia, serif; font-weight: 800; color: #0E4A25; font-size: 22px; margin: 0; }
    .head { display: flex; justify-content: space-between; align-items: flex-end; border-bottom: 4px solid #F7D51D; padding-bottom: 10px; margin-bottom: 12px; }
    .head img { height: 46px; background: #2BA84A; padding: 6px 10px; border-radius: 8px; }
    .meta { color: #5E6E62; }
    table { width: 100%; border-collapse: collapse; }
    th { text-align: left; color: #5E6E62; font-weight: 600; border-bottom: 1.5px solid #9FB09F; padding: 5px 6px; }
    td { border-bottom: 1px solid #DCE4D5; padding: 5px 6px; vertical-align: top; }
    tr { page-break-inside: avoid; }
    .ev { font-weight: 700; }
    .ev-failed, .ev-blocked, .ev-deleted { color: #C23A22; }
    .ev-login { color: #1F8A3A; }
    .toolbar { margin-bottom: 16px; display: flex; gap: 8px; }
    @media print { .toolbar { display: none; } body { padding: 0; } @page { margin: 12mm; } }
  </style>
</head>
<body>
  <div class="toolbar">
    <button class="btn btn-success btn-sm" onclick="window.print()">Print / save as PDF</button>
    <button class="btn btn-outline-secondary btn-sm" onclick="window.close()">Close</button>
  </div>

  <div class="head">
    <div>
      <h1>Access log</h1>
      <div class="meta">
        {{ $account ? $account->name . ' (' . $account->username . ')' : 'All accounts' }}
        · {{ $log_event ? $events[$log_event][0] : 'Everything' }}
        · {{ [1 => 'Today and yesterday', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 0 => 'All time'][$log_days] ?? '' }}
        · {{ $rows->count() }} entr{{ $rows->count() === 1 ? 'y' : 'ies' }}
      </div>
      <div class="meta">Printed {{ now()->format('D, M d, Y g:i A') }} by {{ auth()->user()->name }} · Philippine time</div>
    </div>
    <img src="{{ asset('images/logo.png') }}" alt="Marinduqueño's Litson Manok">
  </div>

  <table>
    <thead><tr><th>Date and time</th><th>Account</th><th>What happened</th><th>Details</th><th>Device</th><th>IP address</th></tr></thead>
    <tbody>
      @forelse ($rows as $row)
        <tr>
          <td>{{ $row->created_at->format('M d, Y') }}<br>{{ $row->created_at->format('g:i:s A') }}</td>
          <td>
            @if ($row->user) <strong>{{ $row->user->name }}</strong><br>{{ $row->username }}{{ $row->user->trashed() ? ' · deleted' : '' }}
            @else {{ $row->username }}<br><em>no such account</em> @endif
          </td>
          <td class="ev ev-{{ $row->event }}">{{ $events[$row->event][0] ?? $row->event }}</td>
          <td>{{ $row->detail ?? '–' }}</td>
          <td>{{ $row->device ?? '–' }}</td>
          <td>{{ $row->ip ?? '–' }}</td>
        </tr>
      @empty
        <tr><td colspan="6">Nothing recorded for this filter.</td></tr>
      @endforelse
    </tbody>
  </table>
  @if ($rows->count() >= 2000)
    <p class="meta mt-2">Only the latest 2,000 entries are printed. Use a shorter period or Export to Excel for more.</p>
  @endif

  <script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
</body>
</html>
