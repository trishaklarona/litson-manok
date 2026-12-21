@extends('layouts.app')

@section('title', 'Commissary')

@section('content')
  <div class="page-head">
    <div>
      <h1 class="page-title">Commissary</h1>
      <p class="page-sub">The stock of {{ $branch?->branch_name ?? 'the commissary branch' }}: fresh chicken and marinade bought from the supplier, marinated batches, and what it cost. Deliveries to the other branches come out of this stock.</p>
    </div>
  </div>

  <div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="kpi {{ $need['buy'] > 0 ? 'warn' : '' }}">
      <div class="label">Chicken at the commissary</div>
      <div class="value">{{ number_format($need['on_hand']) }}</div>
      <small class="text-muted">{{ $need['marinated'] }} marinated · {{ $need['fresh'] }} fresh · all branches need about {{ $need['needed'] }}</small>
    </div></div>
    <div class="col-6 col-lg-3"><div class="kpi {{ $need['buy'] > 0 ? 'danger' : '' }}">
      <div class="label">Fresh chicken to buy</div>
      <div class="value">{{ number_format($need['buy']) }}</div>
      <small class="text-muted">{{ $need['buy'] > 0 && $need['cost'] > 0 ? '≈ ₱' . number_format($need['cost'], 0) : ($need['next'] ? 'for the supplier delivery ' . $need['next']->format('D M d') : 'from the delivery plan') }}</small>
    </div></div>
    <div class="col-6 col-lg-3"><div class="kpi">
      <div class="label">Average cost per chicken</div>
      <div class="value">{{ $need['unit_cost'] > 0 ? '₱' . number_format($need['unit_cost'], 2) : '–' }}</div>
      <small class="text-muted">weighted average of purchases</small>
    </div></div>
    <div class="col-6 col-lg-3"><div class="kpi">
      <div class="label">Spent on purchases (30 days)</div>
      <div class="value">₱{{ number_format($spent30, 0) }}</div>
      <small class="text-muted">all items</small>
    </div></div>
  </div>

  <div class="row">
    <div class="col-lg-5">
      <div class="card custom-card">
        <div class="card-header custom-header">Record a purchase</div>
        <div class="card-body">
          <form method="POST" action="/owner/commissary/purchase">
            @csrf
            <div class="row g-2 mb-3">
              <div class="col-6">
                <label for="p_date" class="form-label small">Date bought</label>
                <input type="date" id="p_date" name="purchase_date" class="form-control" max="{{ now()->toDateString() }}" value="{{ old('purchase_date', now()->toDateString()) }}" required>
              </div>
              <div class="col-6">
                <label for="p_supplier" class="form-label small">Supplier (optional)</label>
                <input type="text" id="p_supplier" name="supplier" class="form-control" maxlength="100" value="{{ old('supplier') }}">
              </div>
            </div>
            <div class="mb-3">
              <label for="p_item" class="form-label small">Item</label>
              <input type="text" id="p_item" name="item_name" class="form-control" list="cItems" maxlength="100" value="{{ old('item_name', 'Fresh Chicken') }}" required>
              <datalist id="cItems">@foreach ($items as $i)<option value="{{ $i }}">@endforeach</datalist>
            </div>
            <div class="row g-2 mb-3">
              <div class="col-6">
                <label for="p_qty" class="form-label small">Quantity</label>
                <input type="number" id="p_qty" name="qty" class="form-control" min="1" value="{{ old('qty', $need['buy'] ?: null) }}" required>
              </div>
              <div class="col-6">
                <label for="p_cost" class="form-label small">Cost per piece (₱)</label>
                <input type="number" id="p_cost" name="unit_cost" class="form-control" min="0" step="0.01" value="{{ old('unit_cost') }}" required>
              </div>
            </div>
            <div class="mb-3">
              <label for="p_notes" class="form-label small">Notes (optional)</label>
              <input type="text" id="p_notes" name="notes" class="form-control" maxlength="255" value="{{ old('notes') }}" placeholder="e.g. OR #4521">
            </div>
            <div class="small text-muted mb-3">Total: <strong id="p_total">₱0.00</strong></div>
            <button class="btn btn-green w-100 py-2">Add to commissary stock</button>
          </form>
        </div>
      </div>
    </div>

    <div class="col-lg-7">
      <div class="card custom-card">
        <div class="card-header custom-header">Commissary stock</div>
        <div class="card-body p-0 table-responsive">
          <table class="table mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">Item</th><th>Stock</th><th>Avg cost</th><th>Counted</th><th>Reorder at</th><th>Reason</th><th></th></tr></thead>
            <tbody>
              @forelse ($stock as $row)
                @php $fid = 'cadj' . $row->inventory_id; $low = $row->stock_qty <= $row->reorder_level; @endphp
                <tr>
                  <td class="ps-3"><strong>{{ $row->item_name }}</strong></td>
                  <td><span class="badge {{ $low ? 'bg-danger' : 'bg-success' }}">{{ $row->stock_qty }}</span></td>
                  <td>₱{{ number_format($row->avg_unit_cost, 2) }}</td>
                  <td style="width:95px"><input form="{{ $fid }}" type="number" name="counted" min="0" class="form-control form-control-sm" placeholder="{{ $row->stock_qty }}" aria-label="Counted {{ $row->item_name }}"></td>
                  <td style="width:95px"><input form="{{ $fid }}" type="number" name="reorder_level" min="0" value="{{ $row->reorder_level }}" class="form-control form-control-sm" required aria-label="Reorder level {{ $row->item_name }}"></td>
                  <td><input form="{{ $fid }}" type="text" name="reason" maxlength="255" class="form-control form-control-sm" placeholder="if counted" aria-label="Reason"></td>
                  <td class="pe-3">
                    <form method="POST" action="/owner/commissary/{{ $row->inventory_id }}/adjust" id="{{ $fid }}" class="m-0">
                      @csrf
                      <button class="btn btn-sm btn-ghost">Save</button>
                    </form>
                  </td>
                </tr>
              @empty
                <tr><td colspan="7" class="text-center text-muted py-3">Nothing yet. Record your first purchase on the left.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <div class="card-footer small text-muted">Red = at or below the reorder level. The average cost is used to estimate the cost of goods and gross profit on the Summary page.</div>
      </div>

      <div class="card custom-card">
        <div class="card-header custom-header d-flex justify-content-between align-items-center">
          <span>Marinated batches</span>
          @if ($branch)<a href="/branch/{{ $branch->branch_id }}#production" class="btn btn-sm btn-ghost">Marinate</a>@endif
        </div>
        <div class="card-body p-0 table-responsive">
          <table class="table mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">When</th><th>Chickens</th><th>Marinade used</th><th>Cost / chicken</th><th>By</th></tr></thead>
            <tbody>
              @forelse ($marinations as $m)
                <tr>
                  <td class="ps-3">{{ $m->recorded_at->format('M d, g:i A') }}</td>
                  <td>{{ $m->chickens }}</td><td>{{ $m->marinade_used }}</td>
                  <td>₱{{ number_format($m->unit_cost, 2) }}</td><td>{{ $m->user?->name ?? '–' }}</td>
                </tr>
              @empty
                <tr><td colspan="5" class="text-center text-muted py-3">No marinated batches yet. Staff of {{ $branch?->branch_name ?? 'the commissary' }} record them on their Production tab.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>

      @if ($adjustments->count())
        <div class="card custom-card">
          <div class="card-header custom-header">Stock corrections</div>
          <div class="card-body p-0 table-responsive">
            <table class="table mb-0 records-table">
              <thead class="table-light"><tr><th class="ps-3">When</th><th>Item</th><th>Change</th><th>Reason</th><th>By</th></tr></thead>
              <tbody>
                @foreach ($adjustments as $a)
                  <tr>
                    <td class="ps-3">{{ $a->adjusted_at->format('M d, g:i A') }}</td>
                    <td>{{ $a->item_name }}</td>
                    <td>{{ $a->old_qty }} → {{ $a->new_qty }}</td>
                    <td><small>{{ $a->reason }}</small></td>
                    <td>{{ $a->user?->name }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        </div>
      @endif
    </div>
  </div>

  <div class="card custom-card">
    <div class="card-header custom-header">Purchases <small class="text-muted fw-normal">(latest 30)</small></div>
    <div class="card-body p-0 table-responsive">
      <table class="table table-hover mb-0 records-table">
        <thead class="table-light"><tr><th class="ps-3">Date</th><th>Supplier</th><th>Item</th><th>Qty</th><th>Cost each</th><th>Total</th><th>Notes</th><th>By</th></tr></thead>
        <tbody>
          @forelse ($purchases as $p)
            <tr>
              <td class="ps-3">{{ $p->purchase_date->format('M d, Y') }}</td>
              <td>{{ $p->supplier ?: '–' }}</td>
              <td>{{ $p->item_name }}</td>
              <td>{{ $p->qty }}</td>
              <td>₱{{ number_format($p->unit_cost, 2) }}</td>
              <td><strong>₱{{ number_format($p->total_cost, 2) }}</strong></td>
              <td><small>{{ $p->notes ?: '–' }}</small></td>
              <td>{{ $p->user?->name }}</td>
            </tr>
          @empty
            <tr><td colspan="8" class="text-center text-muted py-3">No purchases recorded yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
@endsection

@push('scripts')
<script>
  const q = document.getElementById('p_qty'), c = document.getElementById('p_cost'), t = document.getElementById('p_total');
  const total = () => { t.textContent = '₱' + ((parseFloat(q.value) || 0) * (parseFloat(c.value) || 0)).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
  q.addEventListener('input', total); c.addEventListener('input', total); total();
</script>
@endpush
