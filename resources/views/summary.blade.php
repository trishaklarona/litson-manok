@extends('layouts.app')

@section('title', 'Manukan BI Dashboard')

@section('styles')
  .matrix td, .matrix th { text-align: center; }
  .matrix td:first-child, .matrix th:first-child { text-align: left; }
  .cell { display: inline-block; min-width: 56px; padding: 3px 8px; border-radius: 6px; font-weight: 700; }
  .cell-OK { background: var(--ok-soft); color: var(--green-strong); }
  .cell-Low { background: var(--warn-soft); color: #8A5A0B; }
  .cell-Critical { background: var(--danger-soft); color: var(--danger); }
  .score-bar { height: 8px; border-radius: 4px; background: var(--paper); overflow: hidden; }
  .score-bar > div { height: 100%; }
  .model-box dt { font-size: .82rem; color: var(--muted); font-weight: 600; }
  .model-box dd { font-weight: 700; color: var(--leaf); margin-bottom: .7rem; }
@endsection

@section('content')
  {{-- Title + branch filter --}}
  <div class="page-head">
    <div>
      <h1 class="page-title">Summary</h1>
      <p class="page-sub">What happened, why, what comes next, and what to do about it.</p>
    </div>
    <form method="GET" class="d-flex flex-wrap gap-2 no-print">
      <select name="branch" aria-label="Filter by branch" class="form-select" style="width:auto" onchange="this.form.submit()">
        <option value="all" {{ $selected === 'all' ? 'selected' : '' }}>All branches</option>
        @foreach ($branch_list as $b)
          <option value="{{ $b['id'] }}" {{ (string) $selected === (string) $b['id'] ? 'selected' : '' }}>{{ $b['name'] }}</option>
        @endforeach
      </select>
      <select name="days" aria-label="Period" class="form-select" style="width:auto" onchange="this.form.submit()">
        @foreach ($periods as $d => $label)
          <option value="{{ $d }}" {{ $days === $d ? 'selected' : '' }}>{{ $label }}</option>
        @endforeach
      </select>
      <div class="dropdown">
        <button class="btn btn-ghost px-3 dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">Export</button>
        <ul class="dropdown-menu dropdown-menu-end">
          @php $qs = 'branch=' . urlencode($selected) . '&days=' . $days; @endphp
          <li><a class="dropdown-item" href="/summary/export?type=eod&{{ $qs }}">End-of-day sales and cash (CSV)</a></li>
          <li><a class="dropdown-item" href="/summary/export?type=branches&{{ $qs }}">Branch performance and profit (CSV)</a></li>
          <li><a class="dropdown-item" href="/summary/export?type=inventory&{{ $qs }}">Inventory health (CSV)</a></li>
          <li><hr class="dropdown-divider"></li>
          <li><button class="dropdown-item" type="button" onclick="window.print()">Print / save as PDF</button></li>
        </ul>
      </div>
    </form>
    <p class="d-none d-print-block mb-0"><strong>{{ $period_label }}</strong> · {{ $selected === 'all' ? 'All branches' : (collect($branch_list)->firstWhere('id', (int) $selected)['name'] ?? '') }} · printed {{ now()->format('M d, Y g:i A') }}</p>
  </div>

  {{-- KPI cards --}}
  @php $bt = $model['backtest'] ?? null; @endphp
  <div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="kpi">
      <div class="label">Total production</div>
      <div class="value">{{ number_format($kpi['total']) }}</div>
      <small class="text-muted">avg {{ $kpi['avg'] }} / day · {{ strtolower($period_label) }}
        @if (!is_null($kpi['change']))<br><span class="{{ $kpi['change'] < 0 ? 'text-danger' : 'text-success' }} fw-semibold">{{ $kpi['change'] >= 0 ? '▲' : '▼' }} {{ abs($kpi['change']) }}%</span> last 7 days vs the 7 before @endif</small>
    </div></div>
    <div class="col-6 col-lg-3"><div class="kpi">
      <div class="label">Forecast (next 7 days)</div>
      <div class="value">{{ number_format($kpi['forecast7']) }}</div>
      <small class="text-muted">{{ $model['method'] ?? 'no data' }}</small>
    </div></div>
    <div class="col-6 col-lg-3"><div class="kpi {{ $bt && $bt['mape'] !== null && $bt['mape'] > 20 ? 'warn' : '' }}">
      <div class="label">Forecast accuracy</div>
      <div class="value">{{ $bt && $bt['mape'] !== null ? number_format(100 - $bt['mape'], 1) . '%' : 'n/a' }}</div>
      <small class="text-muted">
        @if ($bt && $bt['mape'] !== null) error {{ $bt['mape'] }}% vs {{ $bt['baseline_mape'] }}% for a plain average
        @else needs 21+ days of data @endif
      </small>
    </div></div>
    <div class="col-6 col-lg-3"><div class="kpi">
      <div class="label">Net sales</div>
      <div class="value">₱{{ number_format($kpi['revenue'], 0) }}</div>
      <small class="text-muted">whole &amp; half sold, less discounts</small>
    </div></div>
    <div class="col-6 col-lg-3"><div class="kpi {{ $kpi['profit'] !== null && $kpi['profit'] < 0 ? 'danger' : '' }}">
      <div class="label">Est. gross profit</div>
      <div class="value">{{ $kpi['profit'] !== null ? ($kpi['profit'] < 0 ? '−' : '') . '₱' . number_format(abs($kpi['profit']), 0) : 'n/a' }}</div>
      <small class="text-muted">{{ $has_costs ? 'net sales − cost of goods − paid out' : 'record commissary purchases to see this' }}</small>
    </div></div>
    <div class="col-6 col-lg-3"><div class="kpi {{ $kpi['cash_variance'] < -50 ? 'danger' : '' }}">
      <div class="label">Cash difference</div>
      <div class="value">{{ $kpi['cash_variance'] < 0 ? '−' : '' }}₱{{ number_format(abs($kpi['cash_variance']), 0) }}</div>
      <small class="text-muted">collected − (expected − discounts)</small>
    </div></div>
    <div class="col-6 col-lg-3"><div class="kpi {{ $low_count > 0 ? 'danger' : '' }}">
      <div class="label">Items needing restock</div>
      <div class="value">{{ $low_count }}</div>
      <small class="text-muted">{{ $kpi['anomalies'] }} production anomaly(ies)</small>
    </div></div>
    <div class="col-6 col-lg-3"><a href="/owner/verify" class="text-decoration-none"><div class="kpi {{ $kpi['pending'] || $kpi['missing'] ? 'warn' : '' }}">
      <div class="label">Waiting for you</div>
      <div class="value">{{ $kpi['pending'] }}</div>
      <small class="text-muted">entries to verify · {{ $kpi['missing'] }} missing report(s) →</small>
    </div></a></div>
  </div>

  {{-- Prescriptive recommendations --}}
  <div class="card custom-card">
    <div class="card-header custom-header">Recommended actions <span class="badge layer ms-2">Prescriptive</span></div>
    <ul class="rec-list">
      @foreach ($recs as $r)
        <li class="rec-{{ $r['level'] }}"><span class="rec-dot" aria-hidden="true"></span><span>{{ $r['text'] }}</span></li>
      @endforeach
    </ul>
  </div>

  {{-- Production forecast --}}
  <div class="row">
    <div class="col-lg-8">
      <div class="card custom-card">
        <div class="card-header custom-header">Production trend and forecast
          <span class="badge bg-secondary layer ms-2">Descriptive + predictive</span></div>
        <div class="card-body">
          @if (count($chart['labels']))
            <div class="chart-box" style="height:320px"><canvas id="prodChart"></canvas></div>
            <small class="text-muted">Red bars = anomalies (more than 2 standard deviations from the average). Shaded area = likely range of the forecast (about 95%).</small>
          @else
            <p class="text-muted mb-0">No production data yet.</p>
          @endif
        </div>
      </div>
    </div>
    <div class="col-lg-4">
      <div class="card custom-card model-box">
        <div class="card-header custom-header">Forecasting model</div>
        <div class="card-body">
          @if ($model)
            <dl class="mb-0">
              <dt>Algorithm</dt><dd>{{ $model['method'] }}</dd>
              @if ($model['params'])
                <dt>Fitted parameters</dt>
                @php $sym = ['alpha' => 'α (level)', 'beta' => 'β (trend)', 'gamma' => 'γ (weekday)']; @endphp
                <dd>@foreach ($model['params'] as $k => $v){{ $sym[$k] }} = {{ $v }}@if (!$loop->last)<br>@endif @endforeach</dd>
              @endif
              <dt>Typical error (RMSE)</dt><dd>± {{ $model['rmse'] }} chickens / day</dd>
              <dt>Backtest (last 7 days hidden)</dt>
              <dd>
                @if ($bt && $bt['mape'] !== null)
                  MAPE {{ $bt['mape'] }}% · MAE {{ $bt['mae'] }}<br>
                  <span class="fw-normal text-muted">Old method (7-day average): MAPE {{ $bt['baseline_mape'] }}% · MAE {{ $bt['baseline_mae'] }}</span>
                @else
                  <span class="fw-normal text-muted">Needs at least 21 days of data.</span>
                @endif
              </dd>
              <dt>History used</dt><dd>{{ $model['days'] }} days
                @if ($model['estimated'])<br><span class="fw-normal text-muted">{{ $model['estimated'] }} day(s) with no record were estimated from the same weekday</span>@endif</dd>
            </dl>
            <small class="text-muted">Learns the level, trend and day-of-week pattern of production. Parameters are re-fitted every time this page loads.</small>
          @else
            <p class="text-muted mb-0">No production data yet.</p>
          @endif
        </div>
      </div>
    </div>
  </div>

  {{-- Chicken delivery plan --}}
  <div class="card custom-card">
    <div class="card-header custom-header d-flex justify-content-between align-items-center">
      <span>Chicken delivery plan <span class="badge bg-secondary layer ms-2">Predictive + prescriptive</span></span>
      <a href="/owner/deliveries" class="btn btn-sm btn-ghost no-print">Manage deliveries</a>
    </div>
    <div class="px-3 py-2 small {{ $commissary['buy'] > 0 ? 'bg-warning-subtle' : 'text-muted' }}" style="border-bottom:1px solid var(--line)">
      Commissary ({{ $commissary['branch'] }}): {{ $commissary['marinated'] }} marinated + {{ $commissary['fresh'] }} fresh chickens; all branches need about {{ $commissary['needed'] }} until the supplier delivery after next.
      @if ($commissary['buy'] > 0)<strong>Buy about {{ $commissary['buy'] }}.</strong>@endif
    </div>
    <div class="card-body p-0 table-responsive">
      <table class="table table-hover mb-0 records-table">
        <thead class="table-light"><tr>
          <th class="ps-3">Branch</th><th>Delivery days</th><th>Next delivery</th><th>On hand</th><th>Forecast / day</th><th>Runs out</th><th>Send</th><th>Status</th>
        </tr></thead>
        <tbody>
          @forelse ($plans as $p)
            <tr>
              <td class="ps-3"><a href="/branch/{{ $p['id'] }}">{{ $p['branch'] }}</a>@if ($p['is_commissary'])<br><small class="text-muted">commissary · supplier days, "Send" = buy</small>@endif</td>
              <td>{{ $p['schedule'] ?? '–' }}{{ $p['time'] ? ' · ' . $p['time'] : '' }}</td>
              <td>{{ $p['next'] ? $p['next']->format('D M d') : '–' }}</td>
              <td>{{ $p['on_hand'] }}@if ($p['in_transit']) <small class="text-muted">(+{{ $p['in_transit'] }})</small>@endif</td>
              <td>{{ $p['daily'] }}</td>
              <td class="{{ $p['level'] === 'danger' ? 'text-danger fw-bold' : '' }}">{{ $p['runs_out'] ? $p['runs_out']->format('D M d') : '3+ weeks' }}</td>
              <td><strong>{{ $p['recommended'] }}</strong> pcs</td>
              <td><span class="badge bg-{{ $p['level'] === 'danger' ? 'danger' : ($p['level'] === 'warning' ? 'warning text-dark' : 'success') }}">{{ $p['advice'] }}</span></td>
            </tr>
          @empty
            <tr><td colspan="8" class="text-center text-muted py-3">No branches.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>

  {{-- Inventory health with its own filters --}}
  <div class="card custom-card">
    <div class="card-header custom-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span>Inventory health <span class="badge bg-secondary layer ms-2">Diagnostic + predictive</span></span>
      <div class="d-flex flex-wrap gap-2 no-print">
        <select id="ihBranch" class="form-select form-select-sm" style="width:auto" aria-label="Filter inventory by branch">
          <option value="">All branches</option>
          @foreach ($branch_list as $b)
            <option value="{{ $b['id'] }}" {{ (string) $selected === (string) $b['id'] ? 'selected' : '' }}>{{ $b['name'] }}</option>
          @endforeach
        </select>
        <select id="ihStatus" class="form-select form-select-sm" style="width:auto" aria-label="Filter inventory by status">
          <option value="">All statuses</option>
          <option value="Critical">Critical</option>
          <option value="Low">Low</option>
          <option value="OK">OK</option>
          <option value="!OK">Needs attention</option>
        </select>
        <input id="ihSearch" type="search" class="form-control form-control-sm" style="width:150px" placeholder="Search item" aria-label="Search item">
      </div>
    </div>
    <div class="card-body p-0 table-responsive">
      <table class="table table-hover mb-0 records-table" id="ihTable">
        <thead class="table-light"><tr>
          <th class="ps-3">Branch</th><th>Item</th><th>Stock</th><th>Reorder at</th><th>Used / day</th>
          <th>Days of cover</th><th>Runs out</th><th>Suggested order</th><th>Status</th>
        </tr></thead>
        <tbody>
          @forelse ($inventory_rows as $x)
            @php $badge = $x['status'] === 'Critical' ? 'bg-danger' : ($x['status'] === 'Low' ? 'bg-warning text-dark' : 'bg-success'); @endphp
            <tr data-branch="{{ $x['branch_id'] }}" data-status="{{ $x['status'] }}" data-item="{{ strtolower($x['item']) }}">
              <td class="ps-3">{{ $x['branch'] }}</td>
              <td>{{ $x['item'] }}</td>
              <td>{{ $x['stock'] }}</td>
              <td>{{ $x['reorder'] }}</td>
              <td>{{ $x['daily'] ?? '–' }}</td>
              <td>{{ $x['cover'] ?? '–' }}</td>
              <td>{{ $x['runs_out'] ?? '–' }}</td>
              <td>{{ $x['suggest'] ?: '–' }}</td>
              <td><span class="badge {{ $badge }}">{{ $x['status'] }}</span></td>
            </tr>
          @empty
            <tr><td colspan="9" class="text-center text-muted py-3">No inventory records.</td></tr>
          @endforelse
          <tr id="ihEmpty" class="d-none"><td colspan="9" class="text-center text-muted py-3">No items match the filter.</td></tr>
        </tbody>
      </table>
    </div>
    <div class="card-footer small text-muted"><span id="ihCount"></span> Critical = at/below reorder level or 3 days or less of cover. Low = 7 days or less. Usage is the 14-day average.</div>
  </div>

  {{-- Inventory health: branch comparison --}}
  <div class="card custom-card">
    <div class="card-header custom-header">Inventory health by branch <span class="badge bg-secondary layer ms-2">Diagnostic</span></div>
    <div class="card-body">
      <div class="row g-4">
        <div class="col-lg-7 table-responsive">
          <table class="table records-table mb-0">
            <thead class="table-light"><tr>
              <th>Branch</th><th>Health score</th><th class="text-center">OK</th><th class="text-center">Low</th><th class="text-center">Critical</th>
              <th>Avg cover</th><th>Most urgent</th><th class="text-center">Pending</th>
            </tr></thead>
            <tbody>
              @foreach (collect($inv_compare['branches'])->sortBy(fn ($b) => $b['score'] ?? 101) as $b)
                @php $c = $b['score'] === null ? '#C9D3C3' : ($b['score'] >= 80 ? '#2BA84A' : ($b['score'] >= 50 ? '#E0A526' : '#C23A22')); @endphp
                <tr>
                  <td><a href="/branch/{{ $b['id'] }}">{{ $b['branch'] }}</a></td>
                  <td style="min-width:120px">
                    <strong style="color:{{ $c }}">{{ $b['score'] !== null ? $b['score'] . '%' : '–' }}</strong>
                    <div class="score-bar"><div style="width:{{ $b['score'] ?? 0 }}%; background:{{ $c }}"></div></div>
                  </td>
                  <td class="text-center">{{ $b['ok'] }}</td>
                  <td class="text-center">{{ $b['low'] ?: '–' }}</td>
                  <td class="text-center {{ $b['critical'] ? 'text-danger fw-bold' : '' }}">{{ $b['critical'] ?: '–' }}</td>
                  <td>{{ $b['avg_cover'] !== null ? $b['avg_cover'] . ' d' : '–' }}</td>
                  <td>{{ $b['worst'] ?? '–' }}</td>
                  <td class="text-center">{{ $b['pending'] ?: '–' }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
          <small class="text-muted">Health score = share of items with OK status. Sorted from the branch that needs the most attention.</small>
        </div>
        <div class="col-lg-5">
          <div class="chart-box" style="height:220px"><canvas id="healthChart"></canvas></div>
        </div>
      </div>

      <h3 class="mt-4 mb-2 h6" style="font-weight:800">Stock per item across branches</h3>
      <div class="table-responsive">
        <table class="table table-sm records-table matrix mb-0">
          <thead class="table-light"><tr>
            <th>Item</th>
            @foreach ($inv_compare['names'] as $id => $name)<th>{{ $name }}</th>@endforeach
          </tr></thead>
          <tbody>
            @forelse ($inv_compare['matrix'] as $item => $cells)
              <tr>
                <td>{{ $item }}</td>
                @foreach ($cells as $cell)
                  <td>
                    @if ($cell)
                      <span class="cell cell-{{ $cell['status'] }}" title="{{ $cell['cover'] !== null ? $cell['cover'] . ' days of cover' : '' }}">{{ $cell['stock'] }}</span>
                    @else
                      <span class="text-muted">not stocked</span>
                    @endif
                  </td>
                @endforeach
              </tr>
            @empty
              <tr><td colspan="{{ count($inv_compare['names']) + 1 }}" class="text-muted">No inventory yet.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="row">
    {{-- Stock vs reorder chart --}}
    <div class="col-lg-4">
      <div class="card custom-card">
        <div class="card-header custom-header">Stock vs reorder level <span class="badge bg-secondary layer ms-2">Diagnostic</span></div>
        <div class="card-body">
          @if (count($inv_chart['labels']))
            <div class="chart-box" style="height:{{ max(260, count($inv_chart['labels']) * 26) }}px"><canvas id="invChart"></canvas></div>
          @else
            <p class="text-muted mb-0">No inventory data yet.</p>
          @endif
        </div>
      </div>
    </div>

    {{-- Branch performance comparison --}}
    <div class="col-lg-8">
      <div class="card custom-card">
        <div class="card-header custom-header">Branch performance <span class="badge bg-secondary layer ms-2">Diagnostic</span></div>
        <div class="card-body p-0 table-responsive">
          <table class="table table-hover mb-0 records-table">
            <thead class="table-light"><tr>
              <th class="ps-3">#</th><th>Branch</th><th>Grilled</th><th>Sold</th><th>Thrown away</th><th>Sell-through</th><th>Net sales</th><th>Est. profit</th><th>Cash diff</th>
            </tr></thead>
            <tbody>
              @forelse ($comp as $c)
                <tr>
                  <td class="ps-3">{{ $loop->iteration }}</td>
                  <td><a href="/branch/{{ $c['id'] }}">{{ $c['branch'] }}</a></td>
                  <td>{{ number_format($c['produced']) }}</td>
                  <td>{{ number_format($c['sold'], 1) }}</td>
                  <td>{{ $c['wasted'] ? number_format($c['wasted'], 1) : '–' }}</td>
                  <td>{{ !is_null($c['sell_through']) ? $c['sell_through'] . '%' : '–' }}</td>
                  <td>₱{{ number_format($c['revenue'], 0) }}</td>
                  <td class="{{ ($c['profit'] ?? 0) < 0 ? 'text-danger fw-bold' : '' }}">{{ $c['profit'] !== null ? ($c['profit'] < 0 ? '−' : '') . '₱' . number_format(abs($c['profit']), 0) : '–' }}</td>
                  <td class="{{ ($c['variance'] ?? 0) < -50 ? 'text-danger fw-bold' : '' }}">
                    {{ $c['variance'] !== null ? ($c['variance'] < 0 ? '−' : '+') . '₱' . number_format(abs($c['variance']), 0) : '–' }}
                  </td>
                </tr>
              @empty
                <tr><td colspan="9" class="text-center text-muted py-3">No data.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <div class="card-footer small text-muted">{{ $period_label }}, ranked by net sales. A half counts as 0.5 chicken. Sell-through uses only days that have an end-of-day count.
          Est. profit = net sales − cost of what the branch used (at the commissary's average purchase cost) − cash paid out.</div>
      </div>
    </div>
  </div>

  {{-- End of day: sales and cash --}}
  <div class="card custom-card">
    <div class="card-header custom-header">End-of-day sales and cash <small class="text-muted fw-normal">({{ strtolower($period_label) }})</small>
      <span class="badge bg-secondary layer ms-2">Descriptive + diagnostic</span></div>
    <div class="card-body p-0 table-responsive" style="max-height:420px; overflow-y:auto;">
      <table class="table table-hover mb-0 records-table">
        <thead class="table-light" style="position:sticky; top:0"><tr>
          <th class="ps-3">Date</th><th>Branch</th><th>Whole</th><th>Half</th><th>Grilled</th><th>Carried in</th><th>Thrown away</th><th>Left over</th>
          <th>Expected</th><th>Discounts</th><th>Collected</th><th>Difference</th>
        </tr></thead>
        <tbody>
          @forelse ($eod_rows as $e)
            @php $collected = $e['cash'] !== null ? $e['cash'] - $e['opening'] + $e['expenses'] + $e['ewallet'] : null; @endphp
            <tr>
              <td class="ps-3">{{ $e['date'] }}</td>
              <td>{{ $e['branch'] }}</td>
              <td>{{ $e['whole'] ?? '–' }}</td>
              <td>{{ $e['half'] ?? '–' }}</td>
              <td>{{ $e['produced'] }}</td>
              <td>{{ $e['carried_in'] ? rtrim(rtrim(number_format($e['carried_in'], 1), '0'), '.') : '–' }}</td>
              <td class="{{ $e['wasted'] && $e['produced'] && $e['wasted'] / $e['produced'] > 0.10 ? 'text-warning fw-bold' : '' }}">{{ $e['wasted'] ? rtrim(rtrim(number_format($e['wasted'], 1), '0'), '.') : '–' }}</td>
              <td>{{ $e['leftover'] !== null ? (rtrim(rtrim(number_format($e['leftover'], 1), '0'), '.') ?: '0') : '–' }}</td>
              <td>{{ $e['expected'] !== null ? '₱' . number_format($e['expected'], 2) : '–' }}</td>
              <td>{{ $e['discounts'] ? '₱' . number_format($e['discounts'], 2) : '–' }}</td>
              <td>{{ $collected !== null ? '₱' . number_format($collected, 2) : '–' }}
                @if ($e['ewallet'])<br><small class="text-muted">incl. ₱{{ number_format($e['ewallet'], 0) }} GCash/Maya</small>@endif</td>
              <td>
                @if ($e['variance'] === null) <span class="text-muted">incomplete</span>
                @elseif (abs($e['variance']) < 0.01) <span class="badge bg-success">Balanced</span>
                @elseif ($e['variance'] < 0) <span class="badge bg-danger">Short ₱{{ number_format(-$e['variance'], 2) }}</span>
                @else <span class="badge bg-info text-dark">Over ₱{{ number_format($e['variance'], 2) }}</span>
                @endif
              </td>
            </tr>
          @empty
            <tr><td colspan="12" class="text-center text-muted py-3">No end-of-day reports in this period.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <div class="card-footer small text-muted">Collected = cash in drawer − change fund + cash paid out + GCash/Maya. Difference = collected − (expected − discounts).</div>
  </div>
@endsection

@push('scripts')
<script src="{{ asset('vendor/chart.umd.min.js') }}"></script>
<script src="{{ asset('js/charts-theme.js') }}"></script>
<script type="application/json" id="prod-data">@json($chart)</script>
<script type="application/json" id="inv-data">@json($inv_chart)</script>
<script type="application/json" id="health-data">@json($inv_compare['branches'])</script>
<script>
  const prodData = JSON.parse(document.getElementById('prod-data').textContent);
  const invData = JSON.parse(document.getElementById('inv-data').textContent);
  const healthData = JSON.parse(document.getElementById('health-data').textContent);

  if (prodData.labels.length) {
    const labels = prodData.labels.concat(prodData.fc_labels);
    const n = prodData.labels.length;
    const pad = new Array(n - 1).fill(null);
    const last = prodData.qty[n - 1] ?? prodData.ma7[n - 1];
    new Chart(document.getElementById('prodChart'), {
      data: {
        labels: labels,
        datasets: [
          { type: 'bar', label: 'Production', data: prodData.qty, order: 3,
            backgroundColor: prodData.anom.map(a => a ? BRAND.danger : BRAND.green) },
          { type: 'line', label: '7-day average', data: prodData.ma7, borderColor: BRAND.leaf, pointRadius: 0, tension: 0.3, order: 2 },
          { type: 'line', label: 'Range (high)', data: pad.concat([last], prodData.fc_upper), borderColor: 'transparent',
            backgroundColor: 'rgba(238,106,31,0.14)', pointRadius: 0, fill: '+1', order: 1 },
          { type: 'line', label: 'Range (low)', data: pad.concat([last], prodData.fc_lower), borderColor: 'transparent',
            pointRadius: 0, fill: false, order: 1 },
          { type: 'line', label: 'Forecast (Holt-Winters)', data: pad.concat([last], prodData.fc),
            borderColor: BRAND.flame, borderDash: [6, 4], pointRadius: 3, order: 0 }
        ]
      },
      options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
        plugins: { legend: { labels: { filter: i => !i.text.startsWith('Range') } } },
        scales: { y: { beginAtZero: true, title: { display: true, text: 'Chickens' } },
                  x: { ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 14 } } } }
    });
  }

  if (healthData.length) {
    new Chart(document.getElementById('healthChart'), {
      type: 'bar',
      data: {
        labels: healthData.map(b => b.branch),
        datasets: [
          { label: 'OK', data: healthData.map(b => b.ok), backgroundColor: BRAND.green },
          { label: 'Low', data: healthData.map(b => b.low), backgroundColor: BRAND.warn },
          { label: 'Critical', data: healthData.map(b => b.critical), backgroundColor: BRAND.danger }
        ]
      },
      options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false,
        plugins: { title: { display: true, text: 'Items by status per branch' } },
        scales: { x: { stacked: true, beginAtZero: true, ticks: { precision: 0 } }, y: { stacked: true } } }
    });
  }

  if (invData.labels.length) {
    new Chart(document.getElementById('invChart'), {
      type: 'bar',
      data: {
        labels: invData.labels,
        datasets: [
          { label: 'Stock', data: invData.stock, backgroundColor: invData.colors },
          { label: 'Reorder level', data: invData.reorder, backgroundColor: BRAND.grey }
        ]
      },
      options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, scales: { x: { beginAtZero: true } } }
    });
  }

  // Inventory Health filters (branch, status, search) without reloading the page
  const ihRows = [...document.querySelectorAll('#ihTable tbody tr[data-branch]')];
  const ihBranch = document.getElementById('ihBranch'), ihStatus = document.getElementById('ihStatus'), ihSearch = document.getElementById('ihSearch');
  function filterHealth() {
    const b = ihBranch.value, s = ihStatus.value, q = ihSearch.value.trim().toLowerCase();
    let shown = 0;
    ihRows.forEach(r => {
      const ok = (!b || r.dataset.branch === b)
        && (!s || (s === '!OK' ? r.dataset.status !== 'OK' : r.dataset.status === s))
        && (!q || r.dataset.item.includes(q));
      r.classList.toggle('d-none', !ok);
      shown += ok;
    });
    document.getElementById('ihEmpty').classList.toggle('d-none', shown > 0 || !ihRows.length);
    document.getElementById('ihCount').textContent = `Showing ${shown} of ${ihRows.length} items.`;
  }
  [ihBranch, ihStatus].forEach(el => el.addEventListener('change', filterHealth));
  ihSearch.addEventListener('input', filterHealth);
  filterHealth();
</script>
@endpush
