@extends('layouts.app')

@section('title', 'Verify Staff Entries')

@section('content')
  <div class="page-head">
    <div>
      <h1 class="page-title">Verify</h1>
      <p class="page-sub">Stock that staff added waits here until you approve it. Below: what staff used, missing reports, and delivery differences.</p>
    </div>
    <form method="GET" class="d-flex gap-2">
      <select name="branch" class="form-select" aria-label="Filter by branch" onchange="this.form.submit()">
        <option value="">All branches</option>
        @foreach ($branches as $b)
          <option value="{{ $b->branch_id }}" {{ $selected === $b->branch_id ? 'selected' : '' }}>{{ $b->branch_name }}</option>
        @endforeach
      </select>
    </form>
  </div>

  {{-- Pending inventory entries --}}
  <div class="card custom-card">
    <div class="card-header custom-header d-flex justify-content-between align-items-center">
      <span>Waiting for you <span class="badge bg-warning text-dark ms-1">{{ $pending->count() }}</span></span>
      @if ($pending->count() > 1)
        <form method="POST" action="/owner/verify/approve-all" class="m-0">
          @csrf
          @foreach ($pending as $p)<input type="hidden" name="ids[]" value="{{ $p->request_id }}">@endforeach
          <button class="btn btn-sm btn-green" onclick="return confirm('Approve all {{ $pending->count() }} entries and add them to stock?')">Approve all</button>
        </form>
      @endif
    </div>
    <div class="card-body p-0 table-responsive">
      <table class="table table-hover mb-0 records-table">
        <thead class="table-light"><tr>
          <th class="ps-3">Submitted</th><th>Branch</th><th>Item</th><th>Qty</th><th>Staff</th><th>Note</th><th style="min-width:300px">Action</th>
        </tr></thead>
        <tbody>
          @forelse ($pending as $p)
            <tr>
              <td class="ps-3">{{ $p->requested_at->format('M d, g:i A') }}</td>
              <td>{{ $p->branch->branch_name }}</td>
              <td><strong>{{ $p->item_name }}</strong></td>
              <td>+{{ $p->qty }}</td>
              <td>{{ $p->requester?->name }}</td>
              <td><small>{{ $p->note ?: '–' }}</small></td>
              <td>
                <div class="d-flex gap-1">
                  <form method="POST" action="/owner/verify/{{ $p->request_id }}/approve" class="m-0">
                    @csrf
                    <button class="btn btn-sm btn-green text-nowrap">Approve</button>
                  </form>
                  <form method="POST" action="/owner/verify/{{ $p->request_id }}/reject" class="m-0 d-flex gap-1">
                    @csrf
                    <input type="text" name="review_note" class="form-control form-control-sm" placeholder="Reason (optional)" maxlength="255" aria-label="Reason for rejecting">
                    <button class="btn btn-sm btn-red text-nowrap">Reject</button>
                  </form>
                </div>
              </td>
            </tr>
          @empty
            <tr><td colspan="7" class="text-center text-muted py-3">Nothing to verify. Staff entries will show up here. </td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>

  <div class="row">
    {{-- Today's end of day checklist --}}
    <div class="col-lg-6">
      <div class="card custom-card">
        <div class="card-header custom-header">Today's end-of-day status</div>
        <div class="card-body p-0 table-responsive">
          <table class="table mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">Branch</th><th>Sales count</th><th>Cash count</th><th>Difference</th></tr></thead>
            <tbody>
              @foreach ($today_status as $t)
                <tr>
                  <td class="ps-3"><a href="/branch/{{ $t['id'] }}">{{ $t['branch'] }}</a></td>
                  <td>
                    @if ($t['eod']) {{ $t['eod']->whole_sold }} whole, {{ $t['eod']->half_sold }} half
                    @else <span class="text-muted">not yet</span> @endif
                  </td>
                  <td>
                    @if ($t['cash']) ₱{{ number_format($t['cash']->cash_on_hand, 2) }}
                    @else <span class="text-muted">not yet</span> @endif
                  </td>
                  <td>
                    @if ($t['variance'] === null) –
                    @elseif (abs($t['variance']) < 0.01) <span class="badge bg-success">Balanced</span>
                    @elseif ($t['variance'] < 0) <span class="badge bg-danger">Short ₱{{ number_format(-$t['variance'], 2) }}</span>
                    @else <span class="badge bg-info text-dark">Over ₱{{ number_format($t['variance'], 2) }}</span>
                    @endif
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>
    </div>

    {{-- Deliveries received short --}}
    <div class="col-lg-6">
      <div class="card custom-card">
        <div class="card-header custom-header">Delivery differences <small class="text-muted fw-normal">(last 7 days)</small></div>
        <div class="card-body p-0 table-responsive">
          <table class="table mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">Date</th><th>Branch</th><th>Item</th><th>Sent → Received</th><th>By</th></tr></thead>
            <tbody>
              @forelse ($short_deliveries as $d)
                @foreach ($d->items->filter(fn ($i) => (int) $i->qty_received !== (int) $i->qty_sent) as $it)
                  <tr>
                    <td class="ps-3">{{ $d->delivery_date->format('M d') }}</td>
                    <td>{{ $d->branch->branch_name }}</td>
                    <td>{{ $it->item_name }}</td>
                    <td class="text-danger fw-bold">{{ $it->qty_sent }} → {{ $it->qty_received }}</td>
                    <td>{{ $d->receiver?->name }}</td>
                  </tr>
                @endforeach
              @empty
                <tr><td colspan="5" class="text-center text-muted py-3">All deliveries arrived complete.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <div class="row">
    {{-- Missing reports --}}
    <div class="col-lg-5">
      <div class="card custom-card">
        <div class="card-header custom-header">Missing reports <small class="text-muted fw-normal">(last 7 days, before today)</small></div>
        <div class="card-body p-0 table-responsive">
          <table class="table mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">Date</th><th>Branch</th><th>Missing</th><th></th></tr></thead>
            <tbody>
              @forelse ($missing as $m)
                <tr>
                  <td class="ps-3">{{ $m['label'] }}</td>
                  <td>{{ $m['branch'] }}</td>
                  <td><span class="badge bg-warning text-dark">{{ $m['what'] }}</span></td>
                  <td class="pe-3"><a href="/branch/{{ $m['branch_id'] }}?date={{ $m['date'] }}#eod" class="small">Enter it</a></td>
                </tr>
              @empty
                <tr><td colspan="4" class="text-center text-muted py-3">Every branch sent its end-of-day and cash count.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <div class="card-footer small text-muted">The forecast does not treat a missing day as zero sales; it estimates it from the same weekday.</div>
      </div>
    </div>

    {{-- Stock used by staff --}}
    <div class="col-lg-7">
      <div class="card custom-card">
        <div class="card-header custom-header">Stock used by staff <small class="text-muted fw-normal">(last 7 days, not counting production)</small></div>
        <div class="card-body p-0 table-responsive" style="max-height:340px; overflow-y:auto;">
          <table class="table mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">Date</th><th>Branch</th><th>Item</th><th>Qty</th><th>Reason</th><th>By</th></tr></thead>
            <tbody>
              @forelse ($usage as $u)
                <tr class="{{ in_array($u->reason, $loss_reasons, true) ? 'row-loss' : '' }}">
                  <td class="ps-3">{{ \Carbon\Carbon::parse($u->log_date)->format('M d') }}</td>
                  <td>{{ $u->branch->branch_name }}</td>
                  <td>{{ $u->item_name }}</td>
                  <td class="fw-bold">-{{ $u->qty_used }}</td>
                  <td>
                    @if (in_array($u->reason, $loss_reasons, true)) <span class="badge bg-danger">{{ $u->reason }}</span>
                    @else {{ $u->reason ?? '–' }} @endif
                  </td>
                  <td>{{ $u->user?->name ?? '–' }}</td>
                </tr>
              @empty
                <tr><td colspan="6" class="text-center text-muted py-3">No stock used by hand this week.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <div class="card-footer small text-muted">Spoiled and damaged items are highlighted. If something looks wrong, count the stock and correct it on the branch page.</div>
      </div>
    </div>
  </div>

  {{-- Reviewed history --}}
  <div class="card custom-card">
    <div class="card-header custom-header">Recently reviewed</div>
    <div class="card-body p-0 table-responsive">
      <table class="table table-hover mb-0 records-table">
        <thead class="table-light"><tr><th class="ps-3">Reviewed</th><th>Branch</th><th>Item</th><th>Qty</th><th>Staff</th><th>Result</th></tr></thead>
        <tbody>
          @forelse ($history as $h)
            <tr>
              <td class="ps-3">{{ $h->reviewed_at?->format('M d, g:i A') }}</td>
              <td>{{ $h->branch->branch_name }}</td>
              <td>{{ $h->item_name }}</td>
              <td>+{{ $h->qty }}</td>
              <td>{{ $h->requester?->name }}</td>
              <td>
                <span class="badge {{ $h->status === 'approved' ? 'bg-success' : 'bg-danger' }}">{{ ucfirst($h->status) }}</span>
                @if ($h->review_note)<small class="text-muted ms-1">{{ $h->review_note }}</small>@endif
              </td>
            </tr>
          @empty
            <tr><td colspan="6" class="text-center text-muted py-3">No reviewed entries yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
@endsection
