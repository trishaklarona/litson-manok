@extends('layouts.app')

@section('title', 'Deliveries')

@section('styles')
  .day-check .btn { min-width: 48px; }
  .comm-figs .n { font-family: var(--display); font-weight: 800; font-size: 1.5rem; color: var(--leaf); line-height: 1.1; }
  .comm-figs .t { font-size: .8rem; color: var(--muted); }
@endsection

@section('content')
  @php
    $branchPlans = collect($plans)->where('is_commissary', false);
    $comm = collect($plans)->firstWhere('is_commissary', true);
    $toBranches = $branches->where('is_commissary', false);
    $commBranch = $branches->firstWhere('is_commissary', true);
  @endphp
  <div class="page-head"><div><h1 class="page-title">Deliveries</h1>
    <p class="page-sub">Supplier deliveries of fresh chicken and marinade to the commissary{{ $commBranch ? ' (' . $commBranch->branch_name . ')' : '' }}, and marinated chicken from the commissary to the branches.</p></div></div>

  {{-- Commissary: supplier purchase + marinating advice --}}
  @if ($comm)
    <div class="card custom-card">
      <div class="card-header custom-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span>Commissary: {{ $comm['branch'] }} <span class="badge bg-secondary layer ms-2">Predictive + prescriptive</span></span>
        <span class="d-flex gap-2">
          <a href="/owner/commissary" class="btn btn-sm btn-ghost">Commissary stock and purchases</a>
          <a href="/branch/{{ $comm['id'] }}#production" class="btn btn-sm btn-ghost">Marinate</a>
        </span>
      </div>
      <div class="card-body">
        <div class="row g-3 comm-figs">
          <div class="col-6 col-md-2"><div class="n">{{ $comm['fresh'] }}</div><div class="t">fresh chicken</div></div>
          <div class="col-6 col-md-2"><div class="n">{{ $comm['marinated'] }}</div><div class="t">marinated, ready</div></div>
          <div class="col-6 col-md-2"><div class="n">{{ $comm['at_branches'] }}</div><div class="t">at / on the way to the branches</div></div>
          <div class="col-6 col-md-2"><div class="n">{{ $comm['total_daily'] }}</div><div class="t">all branches use / day</div></div>
          <div class="col-6 col-md-2">
            <div class="n">{{ $comm['next'] ? $comm['next']->format('D M d') : '–' }}</div>
            <div class="t">next supplier delivery{{ $comm['time'] ? ', ' . $comm['time'] : '' }}<br>{{ $comm['schedule'] ? 'every ' . $comm['schedule'] : 'no supplier days set' }}</div>
          </div>
          <div class="col-6 col-md-2">
            <div class="n {{ $comm['recommended'] > 0 ? 'text-danger' : '' }}">{{ $comm['recommended'] }}</div>
            <div class="t">fresh chickens to buy{{ $comm['buy_cost'] > 0 ? ' (≈ ₱' . number_format($comm['buy_cost'], 0) . ')' : '' }}</div>
          </div>
        </div>
        <div class="d-flex flex-wrap gap-2 mt-3">
          <span class="badge bg-{{ $comm['level'] === 'danger' ? 'danger' : ($comm['level'] === 'warning' ? 'warning text-dark' : 'success') }}">{{ $comm['advice'] }}</span>
          @if ($comm['marinate_now'] > 0)
            <span class="badge bg-warning text-dark">Marinate about {{ $comm['marinate_now'] }} today for today's and tomorrow's grilling and deliveries</span>
          @endif
          @if ($comm['runs_out'])<span class="badge bg-secondary">All chicken runs out about {{ $comm['runs_out']->format('D M d') }} without a purchase</span>@endif
        </div>
      </div>
      <div class="card-footer small text-muted">
        To buy = what all branches will use (Calauan's own grilling + Dayap + San Pablo, forecast per branch with Holt-Winters) from the next supplier delivery
        until the one after it + safety stock − chicken that will still be left (fresh + marinated at the commissary + at the branches).
        Recording a Fresh Chicken purchase on the Commissary page marks that supplier delivery as done.
      </div>
    </div>
  @else
    <div class="alert alert-warning">No branch is set as the commissary.</div>
  @endif

  {{-- Branch deliveries: when and how many marinated chickens --}}
  <div class="card custom-card">
    <div class="card-header custom-header">Marinated chicken deliveries to the branches
      <span class="badge bg-secondary layer ms-2">Predictive + prescriptive</span></div>
    <div class="card-body p-0 table-responsive">
      <table class="table table-hover mb-0 records-table">
        <thead class="table-light"><tr>
          <th class="ps-3">Branch</th><th>Next delivery</th><th>Marinated chicken now</th><th>Forecast / day</th>
          <th>Runs out</th><th>Recommended qty</th><th>Status</th><th></th>
        </tr></thead>
        <tbody>
          @forelse ($branchPlans as $p)
            <tr>
              <td class="ps-3"><strong>{{ $p['branch'] }}</strong><br><small class="text-muted">{{ $p['schedule'] ? $p['schedule'] . ($p['time'] ? ' · ' . $p['time'] : '') : 'no schedule' }}</small></td>
              <td>{{ $p['next'] ? $p['next']->format('D M d') : '–' }}</td>
              <td>{{ $p['on_hand'] }}@if ($p['in_transit']) <small class="text-muted">+{{ $p['in_transit'] }} on the way</small>@endif</td>
              <td>{{ $p['daily'] }}</td>
              <td class="{{ $p['level'] === 'danger' ? 'text-danger fw-bold' : '' }}">{{ $p['runs_out'] ? $p['runs_out']->format('D M d') : '3+ weeks' }}</td>
              <td><strong style="font-size:1.1rem">{{ $p['recommended'] }}</strong> <small class="text-muted">pcs</small><br>
                <small class="text-muted">incl. {{ $p['safety'] }} safety stock</small></td>
              <td><span class="badge bg-{{ $p['level'] === 'danger' ? 'danger' : ($p['level'] === 'warning' ? 'warning text-dark' : 'success') }}">{{ $p['advice'] }}</span></td>
              <td><button type="button" class="btn btn-sm btn-green" data-fill='@json(['branch' => $p['id'], 'qty' => $p['recommended'], 'date' => ($p['level'] === 'danger' || !$p['next']) ? now()->toDateString() : $p['next']->toDateString()])'>Send this</button></td>
            </tr>
          @empty
            <tr><td colspan="8" class="text-center text-muted py-3">No branches besides the commissary yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <div class="card-footer small text-muted">
      Demand is forecast per branch with Holt-Winters exponential smoothing (from end-of-day sales, or production if there are fewer than 7 reports).
      Recommended qty = forecast demand from the next delivery until the one after it + safety stock (95% service level) − marinated chicken still left when the delivery arrives.
      Missing end-of-day days are estimated from the same weekday, not counted as zero.
    </div>
  </div>

  <div class="row">
    {{-- Dispatch --}}
    <div class="col-lg-5">
      <div class="card custom-card" id="dispatchCard">
        <div class="card-header custom-header">Send from the commissary</div>
        <div class="card-body">
          <form method="POST" action="/owner/deliveries/dispatch" id="dispatchForm">
            @csrf
            <div class="mb-3">
              <label for="d_branch" class="form-label small">To branch</label>
              <select name="branch_id" id="d_branch" class="form-select" required>
                @foreach ($toBranches as $b)
                  <option value="{{ $b->branch_id }}" {{ (string) old('branch_id') === (string) $b->branch_id ? 'selected' : '' }}>{{ $b->branch_name }}</option>
                @endforeach
              </select>
            </div>
            <div class="row g-2 mb-3">
              <div class="col-6">
                <label for="d_date" class="form-label small">Delivery date</label>
                <input type="date" name="delivery_date" id="d_date" class="form-control" min="{{ now()->toDateString() }}" value="{{ old('delivery_date', now()->toDateString()) }}" required>
              </div>
              <div class="col-6">
                <label for="d_qty" class="form-label small">Marinated chicken (pcs)</label>
                <input type="number" name="raw_qty" id="d_qty" class="form-control" min="0" value="{{ old('raw_qty') }}">
              </div>
            </div>
            <label class="form-label small">Other items (optional)</label>
            @for ($i = 0; $i < 3; $i++)
              <div class="row g-2 mb-2">
                <div class="col-7">
                  <input type="text" name="extra[{{ $i }}][item]" class="form-control form-control-sm" list="itemList" maxlength="100"
                         value="{{ old("extra.$i.item") }}" placeholder="{{ $i === 0 ? 'e.g. Pouch' : 'Item' }}" aria-label="Other item {{ $i + 1 }}">
                </div>
                <div class="col-5">
                  <input type="number" name="extra[{{ $i }}][qty]" class="form-control form-control-sm" min="1" value="{{ old("extra.$i.qty") }}" placeholder="Qty" aria-label="Quantity of other item {{ $i + 1 }}">
                </div>
              </div>
            @endfor
            <datalist id="itemList">@foreach ($items as $i)<option value="{{ $i }}">@endforeach</datalist>
            <div class="small text-muted mb-3">
              In the commissary:
              @forelse ($commissary_stock as $cs)
                {{ $cs->item_name }} <strong>{{ $cs->stock_qty }}</strong>@if (!$loop->last) · @endif
              @empty
                nothing recorded yet. <a href="/owner/commissary">Record a purchase</a> first.
              @endforelse
            </div>
            <div class="mb-3">
              <label for="d_notes" class="form-label small">Notes (optional)</label>
              <input type="text" name="notes" id="d_notes" class="form-control" maxlength="255" value="{{ old('notes') }}" placeholder="Driver, plate no., etc.">
            </div>
            <button class="btn btn-flame w-100 py-2">Send delivery</button>
            <small class="text-muted d-block mt-2">The items leave the commissary stock now. The branch stock goes up when the staff confirm what arrived.</small>
          </form>
        </div>
      </div>
    </div>

    {{-- Schedules --}}
    <div class="col-lg-7">
      @if ($commBranch)
        <div class="card custom-card">
          <div class="card-header custom-header">Supplier deliveries to the commissary <small class="text-muted fw-normal">When does the supplier bring fresh chicken and marinade?</small></div>
          <div class="card-body pb-0">
            @include('owner.partials.schedule-form', ['b' => $commBranch, 'days' => $days, 'what' => 'supplier delivery'])
          </div>
        </div>
      @endif
      <div class="card custom-card">
        <div class="card-header custom-header">Marinated chicken deliveries to the branches <small class="text-muted fw-normal">When do we deliver from the commissary?</small></div>
        <div class="card-body pb-0">
          @forelse ($toBranches as $b)
            @include('owner.partials.schedule-form', ['b' => $b, 'days' => $days, 'what' => 'delivery'])
          @empty
            <p class="text-muted">No branches besides the commissary yet.</p>
          @endforelse
        </div>
      </div>
    </div>
  </div>

  {{-- Log --}}
  <div class="card custom-card">
    <div class="card-header custom-header">Delivery log <small class="text-muted fw-normal">(latest 30)</small></div>
    <div class="card-body p-0 table-responsive">
      <table class="table table-hover mb-0 records-table">
        <thead class="table-light"><tr><th class="ps-3">Date</th><th>Branch</th><th>Items (received / sent)</th><th>Status</th><th>Received by</th><th></th></tr></thead>
        <tbody>
          @forelse ($deliveries as $d)
            <tr>
              <td class="ps-3">{{ $d->delivery_date->format('D M d') }}</td>
              <td>{{ $d->branch->branch_name }}</td>
              <td>
                @foreach ($d->items as $it)
                  @if ($d->status === 'received')
                    <span class="{{ $it->qty_received != $it->qty_sent ? 'text-danger fw-bold' : '' }}">{{ $it->item_name }} {{ $it->qty_received }}/{{ $it->qty_sent }}</span>@if (!$loop->last), @endif
                  @else
                    {{ $it->item_name }} {{ $it->qty_sent }}@if (!$loop->last), @endif
                  @endif
                @endforeach
              </td>
              <td>
                @if ($d->status === 'received') <span class="badge bg-success">Received</span>
                @elseif ($d->status === 'cancelled') <span class="badge bg-secondary">Cancelled</span>
                @else <span class="badge bg-warning text-dark">On the way</span> @endif
              </td>
              <td>{{ $d->receiver?->name ?? '–' }}{{ $d->received_at ? ', ' . $d->received_at->format('g:i A') : '' }}</td>
              <td class="pe-3">
                @if ($d->status === 'in_transit')
                  <form method="POST" action="/owner/deliveries/{{ $d->delivery_id }}/cancel" class="m-0"
                        onsubmit="return confirm('Cancel delivery #{{ $d->delivery_id }}? The items go back to the commissary stock.')">
                    @csrf
                    <button class="btn btn-sm btn-ghost">Cancel</button>
                  </form>
                @endif
              </td>
            </tr>
          @empty
            <tr><td colspan="6" class="text-center text-muted py-3">No deliveries yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
@endsection

@push('scripts')
<script>
  // "Use" fills the dispatch form with the recommendation
  document.querySelectorAll('[data-fill]').forEach(btn => btn.addEventListener('click', () => {
    const f = JSON.parse(btn.dataset.fill);
    document.getElementById('d_branch').value = f.branch;
    document.getElementById('d_qty').value = f.qty;
    document.getElementById('d_date').value = f.date;
    document.getElementById('dispatchCard').scrollIntoView({ behavior: 'smooth' });
    document.getElementById('d_qty').focus();
  }));
</script>
@endpush
