@extends('layouts.app')

@section('title', __('Branch :id', ['id' => $branch_id]))

@section('styles')
  .tab-pane { padding-top: 1.25rem; }
  .money { font-variant-numeric: tabular-nums; }
@endsection

@section('content')
  @php $isToday = $report_date->isToday(); @endphp
  <div class="page-head">
    <div>
      <h1 class="page-title">{{ $branch->branch_name }}</h1>
      <p class="page-sub">{{ __('Branch :id', ['id' => $branch_id]) }}, {{ now()->translatedFormat('l, F j') }}</p>
    </div>
    <a href="/" class="btn btn-ghost">{{ __('Back to dashboard') }}</a>
  </div>

  {{-- At a glance: chicken and today's target (predictive) --}}
  <div class="info-strip row g-3 mx-0 mb-3">
    <div class="col-6 col-md-3">
      <div class="lbl">{{ $plan['is_commissary'] ? __('Next supplier delivery') : __('Next marinated chicken delivery') }}</div>
      <div class="val">
        @if ($plan['next'])
          {{ $plan['next']->isToday() ? __('Today') : $plan['next']->translatedFormat('D, M d') }}{{ $plan['time'] ? ', ' . $plan['time'] : '' }}
        @else
          {{ __('No schedule set') }}
        @endif
      </div>
      <small class="text-muted">{{ $plan['schedule'] ? __('Every :days', ['days' => $plan['schedule']]) : __('Owner sets this in Deliveries') }}</small>
    </div>
    <div class="col-6 col-md-3">
      @if ($plan['is_commissary'])
      <div class="lbl">{{ __('Chicken at the commissary') }}</div>
      <div class="val {{ $plan['level'] === 'danger' ? 'text-danger' : '' }}">{{ __(':n marinated', ['n' => $plan['marinated']]) }}</div>
      <small class="text-muted">
        {{ __(':n fresh, not yet marinated', ['n' => $plan['fresh']]) }} ·
        {{ $plan['runs_out'] ? __('all runs out :date', ['date' => $plan['runs_out']->translatedFormat('D M d')]) : __('enough for 3+ weeks') }}
      </small>
      @else
      <div class="lbl">{{ __('Marinated chicken on hand') }}</div>
      <div class="val {{ $plan['level'] === 'danger' ? 'text-danger' : '' }}">{{ __(':n pcs', ['n' => $plan['on_hand']]) }}</div>
      <small class="text-muted">
        @if ($plan['in_transit']) {{ __('+:n on the way', ['n' => $plan['in_transit']]) }} · @endif
        {{ $plan['runs_out'] ? __('runs out :date', ['date' => $plan['runs_out']->translatedFormat('D M d')]) : __('enough for 3+ weeks') }}
      </small>
      @endif
    </div>
    <div class="col-6 col-md-3">
      <div class="lbl">{{ __('Suggested production today') }}</div>
      <div class="val">{{ $plan['today_fc'] ?? '–' }}</div>
      <small class="text-muted">{{ __('forecast from :basis', ['basis' => __($plan['basis'])]) }}</small>
    </div>
    <div class="col-6 col-md-3">
      <div class="lbl">{{ __("Today's end of day") }}</div>
      <div class="val">
        @if ($today_done) {{ __('Done') }}
        @elseif ($today_eod_only) {{ __('Cash count missing') }}
        @else {{ __('Not yet submitted') }}
        @endif
      </div>
      <small class="text-muted">{{ __('grilled today') }}: {{ $production_records->filter(fn ($p) => (string) $p->production_date === now()->toDateString())->sum('actual_quantity') }}</small>
    </div>
  </div>

  @if ($incoming->count())
    <div class="alert alert-info d-flex justify-content-between align-items-center">
      <span>{{ __(':n delivery(ies) from the commissary waiting for you to confirm.', ['n' => $incoming->count()]) }}</span>
      <a href="#deliveries" class="btn btn-sm btn-flame" data-tab-link="deliveries">{{ __('Receive now') }}</a>
    </div>
  @endif

  <ul class="nav nav-tabs" role="tablist">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#production" type="button" role="tab">{{ __('Production') }}</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#inventory" type="button" role="tab">{{ __('Inventory') }}</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#deliveries" type="button" role="tab">{{ __('Deliveries') }}
      @if ($incoming->count())<span class="badge bg-danger ms-1">{{ $incoming->count() }}</span>@endif</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#eod" type="button" role="tab">{{ __('End of day') }}</button></li>
  </ul>

  <div class="tab-content">

    {{-- ================= PRODUCTION ================= --}}
    <div class="tab-pane fade show active" id="production" role="tabpanel">
      <div class="row">
        <div class="col-lg-5">
          <div class="card custom-card">
            <div class="card-header custom-header">{{ __('Record production') }}</div>
            <div class="card-body">
              <form method="POST" action="/add-production">
                @csrf
                <input type="hidden" name="branch_id" value="{{ $branch_id }}">
                <div class="mb-3">
                  <label for="chicken_qty" class="form-label small">{{ __('Chickens grilled (actual)') }}</label>
                  <input type="number" class="form-control" id="chicken_qty" name="chicken_qty" min="1" value="{{ old('chicken_qty') }}" required>
                  <div class="form-text">{{ __('The same number is taken out of the Marinated Chicken stock. You can record more than one batch a day.') }}</div>
                </div>
                <div class="mb-3">
                  <label for="planned_quantity" class="form-label small">{{ __('Planned (optional)') }}</label>
                  <input type="number" class="form-control" id="planned_quantity" name="planned_quantity" min="0"
                         value="{{ old('planned_quantity') }}" placeholder="{{ $plan['today_fc'] ? __('Suggested: :n', ['n' => $plan['today_fc']]) : '' }}">
                </div>
                <button type="submit" class="btn btn-green w-100 py-2">{{ __('Save production') }}</button>
                @unless ($is_owner)
                  <small class="text-muted d-block mt-2">{{ __('Made a mistake? Ask the owner to remove the entry; the marinated chicken goes back to stock.') }}</small>
                @endunless
              </form>
            </div>
          </div>

          @if ($plan['is_commissary'])
            <div class="card custom-card" id="marinateCard">
              <div class="card-header custom-header">{{ __('Marinate chicken') }} <small class="text-muted fw-normal">{{ __('Commissary') }}</small></div>
              <div class="card-body">
                <form method="POST" action="/marinate">
                  @csrf
                  <input type="hidden" name="branch_id" value="{{ $branch_id }}">
                  <div class="row g-2 mb-2">
                    <div class="col-6">
                      <label for="m_chickens" class="form-label small">{{ __('Fresh chickens') }}</label>
                      <input type="number" class="form-control" id="m_chickens" name="chickens" min="1" value="{{ old('chickens') }}" required>
                    </div>
                    <div class="col-6">
                      <label for="m_marinade" class="form-label small">{{ __('Marinade used') }}</label>
                      <input type="number" class="form-control" id="m_marinade" name="marinade_used" min="0" value="{{ old('marinade_used') }}" required>
                    </div>
                  </div>
                  <div class="form-text mb-3">{{ __('In stock: :n fresh chicken.', ['n' => $plan['fresh']]) }}
                    @if (($plan['marinate_now'] ?? 0) > 0) {{ __('Suggested today: about :n.', ['n' => $plan['marinate_now']]) }} @endif
                    {{ __('Usual marinade: about 1 per :n chickens.', ['n' => $marinade_per]) }}</div>
                  <button type="submit" class="btn btn-flame w-100 py-2">{{ __('Save marinated batch') }}</button>
                  <small class="text-muted d-block mt-2">{{ __('Takes Fresh Chicken and Marinade out of stock and adds the same number of Marinated Chicken, ready to grill here or send to the branches.') }}</small>
                </form>
                @if ($marinations->isNotEmpty())
                  <hr>
                  <div class="small fw-semibold mb-1">{{ __('Recent batches') }}</div>
                  <ul class="list-unstyled small mb-0">
                    @foreach ($marinations as $m)
                      <li>{{ $m->recorded_at->translatedFormat('M d, g:i A') }}: {{ __(':n chickens, :m marinade', ['n' => $m->chickens, 'm' => $m->marinade_used]) }} <span class="text-muted">· {{ $m->user?->name ?? '–' }}</span></li>
                    @endforeach
                  </ul>
                @endif
              </div>
            </div>
          @endif
        </div>
        <div class="col-lg-7">
          <div class="card custom-card">
            <div class="card-header custom-header">{{ __('Production per day, last 60 days') }}</div>
            <div class="card-body"><div class="chart-box" style="height:260px"><canvas id="prodChart"></canvas></div></div>
          </div>
        </div>
      </div>

      <div class="card custom-card">
        <div class="card-header custom-header">{{ __('Production records') }} <small class="text-muted fw-normal">{{ __('(latest 14 entries)') }}</small></div>
        <div class="card-body p-0 table-responsive">
          <table class="table table-hover mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">{{ __('Date') }}</th><th>{{ __('Planned') }}</th><th>{{ __('Actual') }}</th><th>{{ __('Marinated chicken used') }}</th><th>{{ __('Recorded by') }}</th>@if ($is_owner)<th></th>@endif</tr></thead>
            <tbody>
              @forelse ($production_records->sortByDesc('production_id')->take(14) as $record)
                <tr>
                  <td class="ps-3">{{ $record->production_date }}@if ($record->recorded_at)<br><small class="text-muted">{{ $record->recorded_at->format('g:i A') }}</small>@endif</td>
                  <td>{{ $record->planned_quantity }}</td>
                  <td><span class="badge badge-green">{{ $record->chicken_qty }}</span></td>
                  <td>{{ $record->raw_used ?: '–' }}</td>
                  <td>{{ $record->recorder?->name ?? '–' }}</td>
                  @if ($is_owner)
                    <td class="text-end pe-3">
                      <form method="POST" action="/production/{{ $record->production_id }}/delete" class="m-0"
                            onsubmit="return confirm('Remove this production entry of {{ $record->actual_quantity }}?{{ $record->raw_used ? ' ' . $record->raw_used . ' marinated chicken(s) will go back to stock.' : '' }}')">
                        @csrf
                        <button class="btn btn-sm btn-ghost">Remove</button>
                      </form>
                    </td>
                  @endif
                </tr>
              @empty
                <tr><td colspan="{{ $is_owner ? 6 : 5 }}" class="ps-3 text-muted">{{ __('No production records yet.') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>

    {{-- ================= INVENTORY ================= --}}
    <div class="tab-pane fade" id="inventory" role="tabpanel">
      <div class="row">
        <div class="col-lg-5">
          <div class="card custom-card">
            <div class="card-header custom-header">{{ __('Add stock') }}</div>
            <div class="card-body">
              @unless ($is_owner)
                <div class="alert alert-light border small py-2">{{ __('Your entry goes to the owner first. The stock changes only after the owner verifies it.') }}
                  {{ __('Deliveries from the commissary are added on the Deliveries tab instead.') }} <a href="#deliveries" data-tab-link="deliveries">{{ __('Open Deliveries') }}</a></div>
              @endunless
              <form method="POST" action="/add-inventory">
                @csrf
                <input type="hidden" name="branch_id" value="{{ $branch_id }}">
                <div class="mb-3">
                  <label for="item_name" class="form-label small">{{ __('Item') }}</label>
                  @if ($is_owner)
                    <select id="item_select" class="form-select" required>
                      <option value="" disabled selected>{{ __('-- Select item --') }}</option>
                      @foreach ($inventoryItems as $name)
                        <option value="{{ $name }}">{{ $name }}</option>
                      @endforeach
                      <option value="__new__">{{ __('+ Add new item...') }}</option>
                    </select>
                    <input type="text" id="item_new" class="form-control mt-2 d-none" placeholder="{{ __('Type the new item name') }}" maxlength="100">
                    <input type="hidden" name="item_name" id="item_name">
                  @else
                    <select name="item_name" id="item_name" class="form-select" required>
                      <option value="" disabled {{ old('item_name') ? '' : 'selected' }}>{{ __('-- Select item --') }}</option>
                      @foreach ($inventoryItems as $name)
                        <option value="{{ $name }}" {{ old('item_name') === $name ? 'selected' : '' }}>{{ $name }}</option>
                      @endforeach
                    </select>
                  @endif
                </div>
                <div class="mb-3">
                  <label for="stock_qty" class="form-label small">{{ __('Quantity added') }}</label>
                  <input type="number" name="stock_qty" id="stock_qty" class="form-control" min="1" value="{{ old('stock_qty') }}" required>
                </div>
                <div class="mb-3">
                  <label for="note" class="form-label small">{{ __('Note (optional)') }}</label>
                  <input type="text" name="note" id="note" class="form-control" maxlength="255" placeholder="{{ __('e.g. bought from supplier, receipt #123') }}" value="{{ old('note') }}">
                </div>
                <button type="submit" class="btn btn-green w-100 py-2">{{ $is_owner ? __('Add to stock') : __('Send for verification') }}</button>
              </form>
            </div>
          </div>

          <div class="card custom-card">
            <div class="card-header custom-header">{{ __('Use stock') }}</div>
            <div class="card-body">
              <form action="/use-inventory" method="POST" class="row g-2">
                @csrf
                <input type="hidden" name="branch_id" value="{{ $branch_id }}">
                <div class="col-8">
                  <label for="use_item_name" class="form-label small">{{ __('Item') }}</label>
                  <select id="use_item_name" name="item_name" class="form-select" required>
                    <option value="" disabled selected>{{ __('-- Select item --') }}</option>
                    @foreach ($inventory_records->pluck('item_name')->unique() as $name)
                      <option value="{{ $name }}">{{ $name }}</option>
                    @endforeach
                  </select>
                </div>
                <div class="col-4">
                  <label for="use_qty" class="form-label small">{{ __('Qty') }}</label>
                  <input type="number" id="use_qty" name="qty_used" class="form-control" min="1" required>
                </div>
                <div class="col-8">
                  <label for="use_reason" class="form-label small">{{ __('Reason') }}</label>
                  <select id="use_reason" name="reason" class="form-select" required>
                    @foreach ($use_reasons as $reason)
                      <option value="{{ $reason }}">{{ __($reason) }}</option>
                    @endforeach
                  </select>
                </div>
                <div class="col-4 d-flex align-items-end"><button type="submit" class="btn btn-red w-100">{{ __('Use') }}</button></div>
              </form>
              <small class="text-muted d-block mt-2">{{ __('Your name and the reason are saved, and the owner sees them on the Verify page. Grilled marinated chicken is taken out automatically when you record production.') }}</small>
            </div>
          </div>
        </div>

        <div class="col-lg-7">
          <div class="card custom-card">
            <div class="card-header custom-header">{{ __('Stock entries and verification') }}</div>
            <div class="card-body p-0 table-responsive">
              <table class="table table-hover mb-0 records-table">
                <thead class="table-light"><tr><th class="ps-3">{{ __('Submitted') }}</th><th>{{ __('Item') }}</th><th>{{ __('Qty') }}</th><th>{{ __('By') }}</th><th>{{ __('Status') }}</th></tr></thead>
                <tbody>
                  @forelse ($requests as $req)
                    <tr>
                      <td class="ps-3">{{ $req->requested_at->translatedFormat('M d, g:i A') }}</td>
                      <td>{{ $req->item_name }}@if ($req->note)<br><small class="text-muted">{{ $req->note }}</small>@endif</td>
                      <td>+{{ $req->qty }}</td>
                      <td>{{ $req->requester?->name }}</td>
                      <td>
                        @if ($req->status === 'pending')
                          <span class="badge bg-warning text-dark">{{ __('Waiting for owner') }}</span>
                        @elseif ($req->status === 'approved')
                          <span class="badge bg-success">{{ __('Verified') }}</span>
                        @else
                          <span class="badge bg-danger">{{ __('Rejected') }}</span>
                          @if ($req->review_note)<br><small class="text-muted">{{ $req->review_note }}</small>@endif
                        @endif
                      </td>
                    </tr>
                  @empty
                    <tr><td colspan="5" class="ps-3 text-muted">{{ __('No entries yet.') }}</td></tr>
                  @endforelse
                </tbody>
              </table>
            </div>
          </div>

          <div class="card custom-card">
            <div class="card-header custom-header">{{ __('Current stock') }}</div>
            <div class="card-body"><div class="chart-box" style="height:240px"><canvas id="invChart"></canvas></div></div>
          </div>
        </div>
      </div>

      @if ($is_owner)
        <div class="card custom-card">
          <div class="card-header custom-header">Correct stock and reorder levels <small class="text-muted fw-normal">(owner only)</small></div>
          <div class="card-body p-0 table-responsive">
            <table class="table mb-0 records-table">
              <thead class="table-light"><tr><th class="ps-3">Item</th><th>In the system</th><th>Counted</th><th>Reorder at</th><th>Reason for the correction</th><th></th></tr></thead>
              <tbody>
                @forelse ($inventory_records as $row)
                  @php $fid = 'adj' . $row->inventory_id; @endphp
                  <tr>
                    <td class="ps-3"><strong>{{ $row->item_name }}</strong></td>
                    <td>{{ $row->stock_qty }}</td>
                    <td style="width:110px"><input form="{{ $fid }}" type="number" name="counted" min="0" class="form-control form-control-sm" placeholder="{{ $row->stock_qty }}" aria-label="Counted {{ $row->item_name }}"></td>
                    <td style="width:110px"><input form="{{ $fid }}" type="number" name="reorder_level" min="0" value="{{ $row->reorder_level }}" class="form-control form-control-sm" required aria-label="Reorder level for {{ $row->item_name }}"></td>
                    <td><input form="{{ $fid }}" type="text" name="reason" maxlength="255" class="form-control form-control-sm" placeholder="e.g. physical count Dec 20" aria-label="Reason"></td>
                    <td class="pe-3">
                      <form method="POST" action="/inventory/adjust" id="{{ $fid }}" class="m-0">
                        @csrf
                        <input type="hidden" name="branch_id" value="{{ $branch_id }}">
                        <input type="hidden" name="item_name" value="{{ $row->item_name }}">
                        <button class="btn btn-sm btn-green">Save</button>
                      </form>
                    </td>
                  </tr>
                @empty
                  <tr><td colspan="6" class="ps-3 text-muted">No items yet.</td></tr>
                @endforelse
              </tbody>
            </table>
          </div>
          <div class="card-footer small text-muted">Leave "Counted" empty to change only the reorder level. Every correction is saved with your name and the reason.</div>
        </div>
      @endif

      <div class="card custom-card">
        <div class="card-header custom-header">{{ __('Inventory records') }} <small class="text-muted fw-normal">{{ __('(green = current stock, red = used, grey = owner correction)') }}</small></div>
        <div class="card-body p-0 table-responsive" style="max-height:360px; overflow-y:auto;">
          <table class="table table-hover mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">{{ __('Date') }}</th><th>{{ __('Item') }}</th><th>{{ __('Qty') }}</th><th>{{ __('Reason') }}</th><th>{{ __('By') }}</th></tr></thead>
            <tbody>
              @forelse ($inventory_activity->take(50) as $row)
                <tr>
                  <td class="ps-3">{{ $row['date'] }}</td>
                  <td>{{ $row['item'] }}</td>
                  <td>
                    @if ($row['kind'] === 'used')
                      <span class="badge badge-red">-{{ $row['qty'] }}</span>
                    @elseif ($row['kind'] === 'count')
                      <span class="badge bg-secondary">{{ $row['qty'] }}</span>
                    @else
                      <span class="badge badge-green">{{ $row['qty'] }}</span>
                    @endif
                  </td>
                  <td><small>{{ $row['kind'] === 'stock' ? __('current stock') : ($row['reason'] ? __($row['reason']) : '–') }}</small></td>
                  <td><small>{{ $row['by'] ?? '–' }}</small></td>
                </tr>
              @empty
                <tr><td colspan="5" class="ps-3 text-muted">{{ __('No inventory yet.') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>

    {{-- ================= DELIVERIES ================= --}}
    <div class="tab-pane fade" id="deliveries" role="tabpanel">
      <div class="alert alert-light border">
        <strong>{{ $plan['is_commissary'] ? __('Supplier delivery days (fresh chicken and marinade):') : __('Marinated chicken delivery schedule:') }}</strong>
        @if ($plan['schedule'])
          {{ $plan['time'] ? __('every :days at :time.', ['days' => $plan['schedule'], 'time' => $plan['time']]) : __('every :days.', ['days' => $plan['schedule']]) }}
        @else
          {{ __('not set yet. The owner sets it on the Deliveries page.') }}
        @endif
      </div>

      <div class="card custom-card">
        <div class="card-header custom-header">{{ __('On the way from the commissary') }}</div>
        <div class="card-body">
          @forelse ($incoming as $d)
            <form method="POST" action="/deliveries/{{ $d->delivery_id }}/receive" class="border rounded p-3 mb-3">
              @csrf
              <div class="d-flex justify-content-between flex-wrap mb-2">
                <strong>{{ __('Delivery #:id', ['id' => $d->delivery_id]) }} · {{ $d->delivery_date->translatedFormat('D, M d') }}</strong>
                @if ($d->notes)<small class="text-muted">{{ $d->notes }}</small>@endif
              </div>
              <table class="table table-sm records-table mb-2">
                <thead><tr><th>{{ __('Item') }}</th><th>{{ __('Sent') }}</th><th style="width:160px">{{ __('Actually received') }}</th></tr></thead>
                <tbody>
                  @foreach ($d->items as $it)
                    <tr>
                      <td>{{ $it->item_name }}</td>
                      <td>{{ $it->qty_sent }}</td>
                      <td><input type="number" name="received[{{ $it->delivery_item_id }}]" value="{{ $it->qty_sent }}" min="0" max="{{ $it->qty_sent }}" class="form-control form-control-sm" required aria-label="Received {{ $it->item_name }}"></td>
                    </tr>
                  @endforeach
                </tbody>
              </table>
              <small class="text-muted d-block mb-2">{{ __('Count what arrived. If fewer arrived, change the number; the owner will see the difference.') }}</small>
              <button class="btn btn-flame">{{ __('Confirm received and add to stock') }}</button>
            </form>
          @empty
            <p class="text-muted mb-0">{{ __('Nothing on the way right now.') }}</p>
          @endforelse
        </div>
      </div>

      <div class="card custom-card">
        <div class="card-header custom-header">{{ __('Recently received') }}</div>
        <div class="card-body p-0 table-responsive">
          <table class="table table-hover mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">{{ __('Date') }}</th><th>{{ __('Items (received / sent)') }}</th><th>{{ __('Received by') }}</th></tr></thead>
            <tbody>
              @forelse ($received as $d)
                <tr>
                  <td class="ps-3">{{ $d->received_at?->translatedFormat('M d, g:i A') }}</td>
                  <td>
                    @foreach ($d->items as $it)
                      <span class="{{ $it->qty_received != $it->qty_sent ? 'text-danger fw-bold' : '' }}">{{ $it->item_name }} {{ $it->qty_received }}/{{ $it->qty_sent }}</span>@if (!$loop->last), @endif
                    @endforeach
                  </td>
                  <td>{{ $d->receiver?->name }}</td>
                </tr>
              @empty
                <tr><td colspan="3" class="ps-3 text-muted">{{ __('No deliveries received yet.') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>

    {{-- ================= END OF DAY ================= --}}
    <div class="tab-pane fade" id="eod" role="tabpanel">
      <form method="GET" class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <label for="date_pick" class="small fw-semibold text-muted">{{ __('Report for') }}</label>
        <input type="date" id="date_pick" name="date" class="form-control form-control-sm" style="width:auto"
               min="{{ $date_choices['min'] }}" max="{{ $date_choices['max'] }}" value="{{ $report_date->toDateString() }}"
               onchange="this.form.action = location.pathname + '#eod'; this.form.submit()">
        @unless ($isToday)
          <span class="badge bg-warning text-dark">{{ __('Entering a past day: :date', ['date' => $report_date->translatedFormat('D, M d')]) }}</span>
          <a href="/branch/{{ $branch_id }}#eod" class="small">{{ __('back to today') }}</a>
        @endunless
        <small class="text-muted">{{ $is_owner ? __('You can enter or correct the last 60 days.') : __('You can enter today or yesterday. Ask the owner for older days.') }}</small>
      </form>

      <div class="row">
        <div class="col-lg-6">
          <div class="card custom-card">
            <div class="card-header custom-header">{{ __('End-of-day sales count') }} <small class="text-muted fw-normal">{{ $report_date->translatedFormat('D, M d') }}</small></div>
            <div class="card-body">
              <form method="POST" action="/eod" id="eodForm">
                @csrf
                <input type="hidden" name="branch_id" value="{{ $branch_id }}">
                <input type="hidden" name="report_date" value="{{ $report_date->toDateString() }}">
                @php
                  $eodPrices = $eod_today ? ['whole' => (float) $eod_today->whole_price, 'half' => (float) $eod_today->half_price] : $prices;
                @endphp
                <div class="row g-2 mb-3">
                  <div class="col-4">
                    <label for="whole_sold" class="form-label small">{{ __('Whole sold') }} <span class="text-muted">(₱{{ number_format($eodPrices['whole'], 2) }})</span></label>
                    <input type="number" class="form-control" id="whole_sold" name="whole_sold" min="0" required value="{{ old('whole_sold', $eod_today?->whole_sold) }}">
                  </div>
                  <div class="col-4">
                    <label for="half_sold" class="form-label small">{{ __('Half sold') }} <span class="text-muted">(₱{{ number_format($eodPrices['half'], 2) }})</span></label>
                    <input type="number" class="form-control" id="half_sold" name="half_sold" min="0" required value="{{ old('half_sold', $eod_today?->half_sold) }}">
                  </div>
                  <div class="col-4">
                    <label for="wasted" class="form-label small">{{ __('Thrown away') }} <span class="text-muted">{{ __('(unsold)') }}</span></label>
                    <input type="number" class="form-control" id="wasted" name="wasted" min="0" step="0.5" value="{{ old('wasted', $eod_today?->wasted ?? 0) }}">
                  </div>
                </div>
                <table class="table table-sm mb-3">
                  <tr><td>{{ __('Expected sales') }}</td><td class="text-end fw-bold money" id="eodExpected">₱0.00</td></tr>
                  <tr><td>{{ __('Chickens sold (half = 0.5)') }}</td><td class="text-end money" id="eodChickens">0</td></tr>
                  <tr><td>{{ $isToday ? __('Grilled today') : __('Grilled that day') }}</td><td class="text-end money">{{ $produced_today }}</td></tr>
                  <tr><td>{{ __('Left over from the day before') }}</td><td class="text-end money">{{ rtrim(rtrim(number_format($carried_in, 1), '0'), '.') }}</td></tr>
                  <tr><td>{{ __('Left over for tomorrow') }}</td><td class="text-end money" id="eodLeft">–</td></tr>
                </table>
                <button class="btn btn-green w-100 py-2">{{ $eod_today ? __('Update end-of-day count') : __('Save end-of-day count') }}</button>
                @if ($eod_today)
                  <small class="text-muted d-block mt-2">{{ __('Submitted :when. You can still correct it.', ['when' => $eod_today->submitted_at->translatedFormat('M d, g:i A')]) }}</small>
                @endif
              </form>
            </div>
          </div>
        </div>

        <div class="col-lg-6">
          <div class="card custom-card">
            <div class="card-header custom-header">{{ __('Cash count') }} <small class="text-muted fw-normal">{{ $report_date->translatedFormat('D, M d') }}</small></div>
            <div class="card-body">
              <form method="POST" action="/cash">
                @csrf
                <input type="hidden" name="branch_id" value="{{ $branch_id }}">
                <input type="hidden" name="report_date" value="{{ $report_date->toDateString() }}">
                <div class="row g-2">
                  <div class="col-6 mb-2">
                    <label for="cash_on_hand" class="form-label small">{{ __('Cash in the drawer now (₱)') }}</label>
                    <input type="number" step="0.01" class="form-control" id="cash_on_hand" name="cash_on_hand" min="0" required value="{{ old('cash_on_hand', $cash_today?->cash_on_hand) }}">
                  </div>
                  <div class="col-6 mb-2">
                    <label for="opening_cash" class="form-label small">{{ __('Change fund this morning (₱)') }}</label>
                    <input type="number" step="0.01" class="form-control" id="opening_cash" name="opening_cash" min="0" value="{{ old('opening_cash', $cash_today?->opening_cash ?? 0) }}">
                  </div>
                  <div class="col-6 mb-2">
                    <label for="ewallet_sales" class="form-label small">{{ __('Paid by GCash / Maya (₱)') }}</label>
                    <input type="number" step="0.01" class="form-control" id="ewallet_sales" name="ewallet_sales" min="0" value="{{ old('ewallet_sales', $cash_today?->ewallet_sales ?? 0) }}">
                  </div>
                  <div class="col-6 mb-2">
                    <label for="discounts" class="form-label small">{{ __('Senior / PWD discounts given (₱)') }}</label>
                    <input type="number" step="0.01" class="form-control" id="discounts" name="discounts" min="0" value="{{ old('discounts', $cash_today?->discounts ?? 0) }}">
                  </div>
                  <div class="col-6 mb-2">
                    <label for="expenses" class="form-label small">{{ __('Cash paid out (₱)') }} <span class="text-muted fw-normal">{{ __('LPG, ice…') }}</span></label>
                    <input type="number" step="0.01" class="form-control" id="expenses" name="expenses" min="0" value="{{ old('expenses', $cash_today?->expenses ?? 0) }}">
                  </div>
                  <div class="col-6 mb-2">
                    <label for="notes" class="form-label small">{{ __('Notes (optional)') }}</label>
                    <input type="text" class="form-control" id="notes" name="notes" maxlength="255" value="{{ old('notes', $cash_today?->notes) }}">
                  </div>
                </div>
                <div class="alert py-2 my-2 d-none" id="cashCheck"></div>
                <button class="btn btn-green w-100 py-2">{{ $cash_today ? __('Update cash count') : __('Save cash count') }}</button>
                <small class="text-muted d-block mt-2">{{ __('Collected = cash in drawer − change fund + paid out + GCash/Maya. It should equal expected sales − discounts.') }}</small>
              </form>
            </div>
          </div>
        </div>
      </div>

      <div class="card custom-card">
        <div class="card-header custom-header">{{ __('Last 7 end-of-day reports') }}</div>
        <div class="card-body p-0 table-responsive">
          <table class="table table-hover mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">{{ __('Date') }}</th><th>{{ __('Whole') }}</th><th>{{ __('Half') }}</th><th>{{ __('Thrown away') }}</th><th>{{ __('Left over') }}</th><th>{{ __('Expected') }}</th><th>{{ __('Discounts') }}</th><th>{{ __('Collected') }}</th><th>{{ __('Difference') }}</th></tr></thead>
            <tbody>
              @forelse ($eod_history as $h)
                <tr>
                  <td class="ps-3">{{ $h['date'] }}</td>
                  <td>{{ $h['whole'] }}</td>
                  <td>{{ $h['half'] }}</td>
                  <td>{{ $h['wasted'] ? rtrim(rtrim(number_format($h['wasted'], 1), '0'), '.') : '–' }}</td>
                  <td>{{ rtrim(rtrim(number_format($h['leftover'], 1), '0'), '.') ?: '0' }}</td>
                  <td class="money">₱{{ number_format($h['expected'], 2) }}</td>
                  <td class="money">{{ $h['discounts'] ? '₱' . number_format($h['discounts'], 2) : '–' }}</td>
                  <td class="money">{{ $h['collected'] !== null ? '₱' . number_format($h['collected'], 2) : '–' }}</td>
                  <td>
                    @if ($h['variance'] === null) <span class="text-muted">{{ __('no cash count') }}</span>
                    @elseif (abs($h['variance']) < 0.01) <span class="badge bg-success">{{ __('Balanced') }}</span>
                    @elseif ($h['variance'] < 0) <span class="badge bg-danger">{{ __('Short :amount', ['amount' => '₱' . number_format(-$h['variance'], 2)]) }}</span>
                    @else <span class="badge bg-info text-dark">{{ __('Over :amount', ['amount' => '₱' . number_format($h['variance'], 2)]) }}</span>
                    @endif
                  </td>
                </tr>
              @empty
                <tr><td colspan="9" class="ps-3 text-muted">{{ __('No end-of-day reports yet.') }}</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>

  </div>
@endsection

@push('scripts')
<script src="{{ asset('vendor/chart.umd.min.js') }}"></script>
<script src="{{ asset('js/charts-theme.js') }}"></script>
@php
  // One bar per day (several batches on the same day are added up)
  $byDay = $production_records->groupBy('production_date')->map(fn ($g) => $g->sum('actual_quantity'));
  $branchData = [
    'prices' => $eodPrices,
    'available' => $produced_today + $carried_in,
    'prodLabels' => $byDay->keys()->map(fn ($d) => \Carbon\Carbon::parse($d)->format('M j'))->values(),
    'prodQty' => $byDay->values(),
    'invLabels' => $inventory_records->pluck('item_name'),
    'invQty' => $inventory_records->pluck('stock_qty'),
    'invReorder' => $inventory_records->pluck('reorder_level'),
    'txt' => [
      'tooMany' => __('too many: :n more than available'),
      'matches' => __('Cash matches the sales count.'),
      'short' => __('Short by :amount compared with the sales count.'),
      'over' => __('Over by :amount compared with the sales count.'),
      'grilled' => __('Chickens grilled'),
      'stock' => __('Stock'),
      'reorder' => __('Reorder level'),
    ],
  ];
@endphp
<script type="application/json" id="branch-data">@json($branchData)</script>
<script>
  const D = JSON.parse(document.getElementById('branch-data').textContent);
  const peso = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  // Keep the same tab open after saving (or after a validation error)
  const tabKey = 'branchTab{{ $branch_id }}';
  const openTab = id => {
    const btn = document.querySelector(`[data-bs-target="#${id}"]`);
    if (btn) bootstrap.Tab.getOrCreateInstance(btn).show();
  };
  openTab(location.hash.slice(1) || sessionStorage.getItem(tabKey) || 'production');
  window.addEventListener('hashchange', () => { if (location.hash) openTab(location.hash.slice(1)); });
  document.querySelectorAll('[data-bs-toggle="tab"]').forEach(b =>
    b.addEventListener('shown.bs.tab', e => sessionStorage.setItem(tabKey, e.target.dataset.bsTarget.slice(1))));
  document.querySelectorAll('[data-tab-link]').forEach(a =>
    a.addEventListener('click', e => { e.preventDefault(); openTab(a.dataset.tabLink); }));

  // Owner: show a text box when "+ Add new item..." is chosen
  const itemSelect = document.getElementById('item_select');
  if (itemSelect) {
    const itemNew = document.getElementById('item_new');
    const itemHidden = document.getElementById('item_name');
    itemSelect.addEventListener('change', () => {
      const isNew = itemSelect.value === '__new__';
      itemNew.classList.toggle('d-none', !isNew);
      itemNew.required = isNew;
      if (isNew) itemNew.focus();
    });
    itemSelect.form.addEventListener('submit', () => {
      itemHidden.value = itemSelect.value === '__new__' ? itemNew.value.trim() : itemSelect.value;
    });
  }

  // End of day: live totals, and compare the cash count with them
  const num = id => parseFloat(document.getElementById(id).value) || 0;
  function updateEod() {
    const expected = num('whole_sold') * D.prices.whole + num('half_sold') * D.prices.half;
    const chickens = num('whole_sold') + num('half_sold') / 2;
    document.getElementById('eodExpected').textContent = peso(expected);
    document.getElementById('eodChickens').textContent = chickens;
    const left = Math.round((D.available - chickens - num('wasted')) * 10) / 10;
    const leftCell = document.getElementById('eodLeft');
    leftCell.textContent = left >= 0 ? left : D.txt.tooMany.replace(':n', -left);
    leftCell.classList.toggle('text-danger', left < 0);

    const box = document.getElementById('cashCheck');
    if (document.getElementById('cash_on_hand').value === '' || expected === 0) { box.classList.add('d-none'); return; }
    const collected = num('cash_on_hand') - num('opening_cash') + num('expenses') + num('ewallet_sales');
    const diff = Math.round((collected - (expected - num('discounts'))) * 100) / 100;
    box.classList.remove('d-none', 'alert-success', 'alert-danger', 'alert-info');
    if (Math.abs(diff) < 0.01) { box.classList.add('alert-success'); box.textContent = D.txt.matches; }
    else if (diff < 0) { box.classList.add('alert-danger'); box.textContent = D.txt.short.replace(':amount', peso(-diff)); }
    else { box.classList.add('alert-info'); box.textContent = D.txt.over.replace(':amount', peso(diff)); }
  }
  ['whole_sold', 'half_sold', 'wasted', 'cash_on_hand', 'opening_cash', 'expenses', 'ewallet_sales', 'discounts']
    .forEach(id => document.getElementById(id).addEventListener('input', updateEod));
  updateEod();

  new Chart(document.getElementById('prodChart'), {
    type: 'bar',
    data: { labels: D.prodLabels, datasets: [{ label: D.txt.grilled, data: D.prodQty, backgroundColor: BRAND.green, borderRadius: 3 }] },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
      scales: { y: { beginAtZero: true }, x: { ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 12 } } } }
  });

  new Chart(document.getElementById('invChart'), {
    type: 'bar',
    data: { labels: D.invLabels, datasets: [
      { label: D.txt.stock, data: D.invQty, backgroundColor: D.invQty.map((q, i) => q <= D.invReorder[i] ? BRAND.danger : BRAND.green) },
      { label: D.txt.reorder, data: D.invReorder, backgroundColor: BRAND.grey }
    ] },
    options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, scales: { x: { beginAtZero: true } } }
  });
</script>
@endpush
