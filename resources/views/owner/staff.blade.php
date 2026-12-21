@extends('layouts.app')

@section('title', 'Staff accounts')

@section('content')
  <div class="page-head">
    <div>
      <h1 class="page-title">Staff</h1>
      <p class="page-sub">Only you can create accounts. New staff log in with the username and password you give them, then change the password themselves.</p>
    </div>
  </div>

  <ul class="nav nav-tabs mb-3" role="tablist">
    <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#accounts" type="button" role="tab">Accounts and branches</button></li>
    <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#access" type="button" role="tab">Access log
      @if ($unknown_failed7 + $failed7->sum())<span class="badge bg-warning ms-1">{{ $unknown_failed7 + $failed7->sum() }}</span>@endif</button></li>
  </ul>

  <div class="tab-content">
    {{-- ======================= ACCOUNTS AND BRANCHES ======================= --}}
    <div class="tab-pane fade show active" id="accounts" role="tabpanel">
      <div class="row">
        {{-- New account --}}
        <div class="col-lg-4">
          <div class="card custom-card" id="new">
            <div class="card-header custom-header">New staff account</div>
            <div class="card-body">
              <form method="POST" action="/owner/staff" autocomplete="off">
                @csrf
                <div class="mb-3">
                  <label for="name" class="form-label small">Full name</label>
                  <input type="text" class="form-control" id="name" name="name" value="{{ old('name') }}" maxlength="100" required>
                </div>
                <div class="mb-3">
                  <label for="username" class="form-label small">Username <span class="text-muted fw-normal">(letters, numbers, - or _)</span></label>
                  <input type="text" class="form-control" id="username" name="username" value="{{ old('username') }}" minlength="4" maxlength="50" pattern="[A-Za-z0-9_\-]+" required>
                </div>
                <div class="mb-3">
                  <label for="branch_id" class="form-label small">Branch</label>
                  <select class="form-select" id="branch_id" name="branch_id" required>
                    <option value="" disabled {{ old('branch_id') ? '' : 'selected' }}>Choose a branch</option>
                    @foreach ($branches as $b)
                      <option value="{{ $b->branch_id }}" {{ (string) old('branch_id') === (string) $b->branch_id ? 'selected' : '' }}>{{ $b->branch_name }}</option>
                    @endforeach
                  </select>
                  <div class="form-text">They can only open this branch.</div>
                </div>
                <div class="row g-2 mb-3">
                  <div class="col-6">
                    <label for="password" class="form-label small">First password</label>
                    <input type="password" class="form-control" id="password" name="password" minlength="8" autocomplete="new-password" required>
                  </div>
                  <div class="col-6">
                    <label for="password_confirmation" class="form-label small">Repeat</label>
                    <input type="password" class="form-control" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required>
                  </div>
                </div>
                <button class="btn btn-green w-100 py-2">Create account</button>
              </form>
            </div>
          </div>
        </div>

        {{-- Accounts --}}
        <div class="col-lg-8">
          <div class="card custom-card">
            <div class="card-header custom-header">Accounts <small class="text-muted fw-normal">{{ $users->where('is_active', true)->count() }} active</small></div>
            <div class="card-body p-0 table-responsive">
              <table class="table mb-0 records-table">
                <thead class="table-light"><tr><th class="ps-3">Name / username</th><th>Branch</th><th>Status</th><th style="min-width:190px">Last login</th><th style="min-width:260px">Change</th></tr></thead>
                <tbody>
                  @foreach ($users as $u)
                    <tr class="{{ $u->is_active ? '' : 'text-muted' }}">
                      <td class="ps-3"><strong>{{ $u->name }}</strong><br><small class="text-muted">{{ $u->username }}</small></td>
                      @if ($u->isOwner())
                        <td>All branches</td>
                        <td><span class="badge bg-info">Owner</span></td>
                      @else
                        <td>
                          @if ($u->branch) {{ $u->branch->branch_name }}
                          @else <span class="badge bg-danger">No branch: cannot open any branch</span> @endif
                        </td>
                        <td>
                          @if ($u->is_active) <span class="badge bg-success">Active</span>
                          @else <span class="badge bg-secondary">Switched off</span> @endif
                        </td>
                      @endif
                      <td>
                        @if ($u->last_login_at)
                          <span title="{{ $u->last_login_at->format('M d, Y g:i A') }}">{{ $u->last_login_at->diffForHumans() }}</span>
                          <br><small class="text-muted">
                            {{ $u->last_seen_at && $u->last_seen_at->gt(now()->subMinutes(5)) ? 'online now' : 'active ' . ($u->last_seen_at?->diffForHumans() ?? '–') }}
                            · {{ (int) ($logins30[$u->id] ?? 0) }} login(s) in 30 days
                          </small>
                          @if ($failed7[$u->id] ?? 0)
                            <br><a href="?user={{ $u->id }}&event=failed&days=7#access" class="small text-danger">{{ $failed7[$u->id] }} new failed attempt(s)</a>
                          @endif
                        @else
                          <span class="text-muted">never</span>
                        @endif
                        <br><a href="?user={{ $u->id }}#access" class="small">see access log</a>
                      </td>
                      <td>
                        @if ($u->isOwner())
                          <a href="/account/password" class="small">Change my password</a>
                        @else
                          <details>
                            <summary class="small fw-semibold" style="cursor:pointer">Edit</summary>
                            <form method="POST" action="/owner/staff/{{ $u->id }}" class="row g-1 mt-2">
                              @csrf
                              <div class="col-12"><input type="text" name="name" value="{{ $u->name }}" class="form-control form-control-sm" maxlength="100" required aria-label="Name"></div>
                              <div class="col-7">
                                <select name="branch_id" class="form-select form-select-sm" required aria-label="Branch">
                                  @if (!$u->branch_id)<option value="" selected disabled>Choose a branch</option>@endif
                                  @foreach ($branches as $b)
                                    <option value="{{ $b->branch_id }}" {{ (int) $u->branch_id === (int) $b->branch_id ? 'selected' : '' }}>{{ $b->branch_name }}</option>
                                  @endforeach
                                </select>
                              </div>
                              <div class="col-5">
                                <select name="is_active" class="form-select form-select-sm" aria-label="Status">
                                  <option value="1" {{ $u->is_active ? 'selected' : '' }}>Active</option>
                                  <option value="0" {{ $u->is_active ? '' : 'selected' }}>Switch off</option>
                                </select>
                              </div>
                              <div class="col-12"><button class="btn btn-sm btn-green">Save</button></div>
                            </form>
                            <form method="POST" action="/owner/staff/{{ $u->id }}/password" class="d-flex gap-1 mt-2">
                              @csrf
                              <input type="password" name="password" class="form-control form-control-sm" minlength="8" placeholder="New password (8+)" autocomplete="new-password" required aria-label="New password for {{ $u->name }}">
                              <button class="btn btn-sm btn-ghost text-nowrap">Reset password</button>
                            </form>
                            <form method="POST" action="/owner/staff/{{ $u->id }}/delete" class="mt-3 pt-2 border-top"
                                  onsubmit="return confirm('Delete the account of ' + {{ \Illuminate\Support\Js::from($u->name) }} + '? They will not be able to log in anymore.')">
                              @csrf
                              <label class="form-label small text-danger fw-semibold mb-1" for="del{{ $u->id }}">Delete account: type <code>{{ $u->username }}</code> to confirm</label>
                              <div class="d-flex gap-1">
                                <input type="text" id="del{{ $u->id }}" name="confirm_username" class="form-control form-control-sm" autocomplete="off" required>
                                <button class="btn btn-sm btn-red text-nowrap">Delete</button>
                              </div>
                              <div class="form-text">Their past records keep their name. If you only need to stop them for a while, switch the account off instead.</div>
                            </form>
                          </details>
                        @endif
                      </td>
                    </tr>
                  @endforeach
                </tbody>
              </table>
            </div>
            <div class="card-footer small text-muted">A switched-off account cannot log in and is logged out on its next click. A deleted account also leaves this list; an account with no records at all is removed completely.</div>
          </div>

          @if ($deleted->count())
            <div class="card custom-card">
              <div class="card-header custom-header">Deleted accounts <small class="text-muted fw-normal">(their records keep their name)</small></div>
              <div class="card-body p-0 table-responsive">
                <table class="table mb-0 records-table">
                  <thead class="table-light"><tr><th class="ps-3">Name / username</th><th>Branch</th><th>Deleted</th><th></th></tr></thead>
                  <tbody>
                    @foreach ($deleted as $u)
                      <tr class="deleted-row">
                        <td class="ps-3"><strong>{{ $u->name }}</strong><br><small>{{ $u->username }}</small></td>
                        <td>{{ $u->branch?->branch_name ?? '–' }}</td>
                        <td>{{ $u->deleted_at->format('M d, Y g:i A') }}</td>
                        <td class="pe-3 text-end">
                          <form method="POST" action="/owner/staff/{{ $u->id }}/restore" class="m-0">
                            @csrf
                            <button class="btn btn-sm btn-ghost">Restore</button>
                          </form>
                        </td>
                      </tr>
                    @endforeach
                  </tbody>
                </table>
              </div>
            </div>
          @endif

          {{-- Branches --}}
          <div class="card custom-card">
            <div class="card-header custom-header">Branches</div>
            <div class="card-body p-0 table-responsive">
              <table class="table mb-0 records-table">
                <thead class="table-light"><tr><th class="ps-3">#</th><th>Name, location and description</th><th class="text-center">Active staff</th></tr></thead>
                <tbody>
                  @foreach ($branches as $b)
                    <tr>
                      <td class="ps-3">{{ $b->branch_id }}</td>
                      <td>
                        <form method="POST" action="/owner/branches/{{ $b->branch_id }}" class="row g-1">
                          @csrf
                          <div class="col-md-3"><input type="text" name="branch_name" value="{{ $b->branch_name }}" class="form-control form-control-sm" maxlength="100" required aria-label="Branch name"></div>
                          <div class="col-md-3"><input type="text" name="location" value="{{ $b->location }}" class="form-control form-control-sm" maxlength="100" placeholder="Location" aria-label="Location"></div>
                          <div class="col-md-4"><input type="text" name="description" value="{{ $b->description }}" class="form-control form-control-sm" maxlength="255" placeholder="Short description" aria-label="Description"></div>
                          <div class="col-md-2"><button class="btn btn-sm btn-ghost w-100 text-nowrap">Save</button></div>
                        </form>
                      </td>
                      <td class="text-center">{{ $b->staff_count }}</td>
                    </tr>
                  @endforeach
                  <tr>
                    <td class="ps-3 text-muted">New</td>
                    <td colspan="2">
                      <form method="POST" action="/owner/branches" class="row g-1">
                        @csrf
                        <div class="col-md-3"><input type="text" name="branch_name" class="form-control form-control-sm" maxlength="100" placeholder="New branch name" required aria-label="New branch name"></div>
                        <div class="col-md-3"><input type="text" name="location" class="form-control form-control-sm" maxlength="100" placeholder="Location" aria-label="New branch location"></div>
                        <div class="col-md-4"><input type="text" name="description" class="form-control form-control-sm" maxlength="255" placeholder="Short description" aria-label="New branch description"></div>
                        <div class="col-md-2"><button class="btn btn-sm btn-green w-100 text-nowrap">Add</button></div>
                      </form>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
    </div>

    {{-- ======================= ACCESS LOG ======================= --}}
    <div class="tab-pane fade" id="access" role="tabpanel">
      <div class="card custom-card">
        <div class="card-header custom-header d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span>When accounts were used <small class="text-muted fw-normal">logins, logouts, failed attempts and account changes</small></span>
          <form method="GET" action="/owner/staff#access" class="d-flex flex-wrap gap-2" id="logFilter">
            <select name="user" class="form-select form-select-sm" style="width:auto" aria-label="Account" onchange="this.form.submit()">
              <option value="">All accounts</option>
              @foreach ($log_accounts as $a)
                <option value="{{ $a->id }}" {{ $log_user === $a->id ? 'selected' : '' }}>{{ $a->name }} ({{ $a->username }}){{ $a->deleted_at ? ' – deleted' : '' }}</option>
              @endforeach
            </select>
            <select name="event" class="form-select form-select-sm" style="width:auto" aria-label="What happened" onchange="this.form.submit()">
              <option value="">Everything</option>
              @foreach ($events as $key => [$label])
                <option value="{{ $key }}" {{ $log_event === $key ? 'selected' : '' }}>{{ $label }}</option>
              @endforeach
            </select>
            <select name="days" class="form-select form-select-sm" style="width:auto" aria-label="Period" onchange="this.form.submit()">
              @foreach ([1 => 'Today and yesterday', 7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days', 0 => 'All time'] as $d => $label)
                <option value="{{ $d }}" {{ $log_days === $d ? 'selected' : '' }}>{{ $label }}</option>
              @endforeach
            </select>
            @if ($log_user || $log_event || $log_days !== 30)
              <a href="/owner/staff#access" class="btn btn-sm btn-ghost" title="Show all accounts, everything, last 30 days">Reset filters</a>
            @endif
          </form>
        </div>

        {{-- Actions: review the warnings, export / print, clear the log --}}
        @php $qs = http_build_query(array_filter(['user' => $log_user, 'event' => $log_event, 'days' => $log_days], fn ($v) => $v !== null)); @endphp
        <div class="d-flex flex-wrap align-items-center gap-2 px-3 py-2 border-bottom log-actions">
          @if ($unknown_failed7 + $failed7->sum())
            <form method="POST" action="/owner/staff/access/reviewed" class="m-0">
              @csrf
              <button class="btn btn-sm btn-green">Mark as reviewed ({{ $unknown_failed7 + $failed7->sum() }})</button>
            </form>
          @else
            <span class="small text-muted">No new failed or blocked log-ins{{ $reviewed_at ? ' since you last reviewed on ' . $reviewed_at->format('M d, g:i A') : '' }}.</span>
          @endif
          <div class="ms-auto d-flex flex-wrap gap-2">
            <a href="/owner/staff/access/export?{{ $qs }}" class="btn btn-sm btn-ghost">Export to Excel (CSV)</a>
            <a href="/owner/staff/access/print?{{ $qs }}" target="_blank" rel="noopener" class="btn btn-sm btn-ghost">Print / save as PDF</a>
            <button class="btn btn-sm btn-ghost text-danger" type="button" data-bs-toggle="collapse" data-bs-target="#clearLog" aria-expanded="false" aria-controls="clearLog">Clear log…</button>
          </div>
        </div>
        @php $clearErr = $errors->hasAny(['confirm', 'older_than', 'from_date', 'to_date', 'from_time', 'to_time']); $rangeMode = old('mode') === 'range'; @endphp
        <div class="collapse {{ $clearErr ? 'show' : '' }}" id="clearLog">
          <form method="POST" action="/owner/staff/access/clear" class="px-3 py-3 border-bottom clear-log-box" id="clearForm">
            @csrf
            <div class="btn-group btn-group-sm mb-3" role="group" aria-label="What to delete">
              <input type="radio" class="btn-check" name="mode" id="modeAge" value="age" {{ $rangeMode ? '' : 'checked' }}>
              <label class="btn btn-outline-success" for="modeAge">By age</label>
              <input type="radio" class="btn-check" name="mode" id="modeRange" value="range" {{ $rangeMode ? 'checked' : '' }}>
              <label class="btn btn-outline-success" for="modeRange">
                <svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" style="margin:-2px 4px 0 0"><path fill="currentColor" d="M7 2a1 1 0 0 1 1 1v1h8V3a1 1 0 1 1 2 0v1h1a3 3 0 0 1 3 3v12a3 3 0 0 1-3 3H5a3 3 0 0 1-3-3V7a3 3 0 0 1 3-3h1V3a1 1 0 0 1 1-1zm13 8H4v9a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-9zM8 13h3v3H8v-3z"/></svg>Pick dates
              </label>
            </div>

            <div class="d-flex flex-wrap align-items-end gap-2 clear-mode" data-mode="age">
              <div>
                <label for="older_than" class="form-label small mb-1">Delete</label>
                <select name="older_than" id="older_than" class="form-select form-select-sm" style="width:auto">
                  @foreach ([90 => 'entries older than 90 days', 30 => 'entries older than 30 days', 7 => 'entries older than 7 days', 0 => 'everything'] as $v => $label)
                    <option value="{{ $v }}" {{ (string) old('older_than') === (string) $v ? 'selected' : '' }}>{{ $label }}</option>
                  @endforeach
                </select>
              </div>
            </div>

            <div class="clear-mode" data-mode="range">
              <div class="d-flex flex-wrap align-items-end gap-3">
                <fieldset class="d-flex gap-2 align-items-end">
                  <legend class="form-label small mb-1 float-none w-auto">From</legend>
                  <input type="date" name="from_date" id="from_date" class="form-control form-control-sm" style="width:auto" max="{{ now()->toDateString() }}" value="{{ old('from_date') }}" aria-label="From date">
                  <input type="time" name="from_time" id="from_time" class="form-control form-control-sm" style="width:auto" value="{{ old('from_time') }}" aria-label="From time (optional)">
                </fieldset>
                <fieldset class="d-flex gap-2 align-items-end">
                  <legend class="form-label small mb-1 float-none w-auto">To</legend>
                  <input type="date" name="to_date" id="to_date" class="form-control form-control-sm" style="width:auto" max="{{ now()->toDateString() }}" value="{{ old('to_date') }}" aria-label="To date">
                  <input type="time" name="to_time" id="to_time" class="form-control form-control-sm" style="width:auto" value="{{ old('to_time') }}" aria-label="To time (optional)">
                </fieldset>
                <button type="button" class="btn btn-sm btn-ghost" id="clearTimes">Remove times</button>
              </div>
              <small class="text-muted d-block mt-1">The times are optional. Without times, the whole days are deleted (from 12:00 AM of the first day to 11:59 PM of the last day). With times, only from that time up to that time.</small>
            </div>

            <div class="d-flex flex-wrap align-items-end gap-2 mt-3">
              <div>
                <label for="confirm" class="form-label small mb-1">Type <code>CLEAR</code> to confirm</label>
                <input type="text" name="confirm" id="confirm" class="form-control form-control-sm" style="width:130px" autocomplete="off" required>
              </div>
              <button class="btn btn-sm btn-red">Delete entries</button>
              <span class="small fw-semibold" id="clearPreview" aria-live="polite"></span>
            </div>
            <small class="text-muted d-block mt-2">This cannot be undone, so export or print first if you need a copy. Single entries cannot be deleted one by one, and "Log cleared" notes are never deleted: each one shows which dates were deleted, how many entries, and by whom.</small>
          </form>
        </div>
        @if ($unknown_failed7)
          <div class="alert alert-warning m-3 mb-0 py-2 small">
            {{ $unknown_failed7 }} new log-in attempt(s) used a username that does not exist.
            <a href="?event=failed&days=7#access">See them</a>. Many of these could mean someone is guessing; make sure staff keep their passwords private.
            Click <strong>Mark as reviewed</strong> when you have checked them.
          </div>
        @endif
        <div class="card-body p-0 table-responsive">
          <table class="table table-hover mb-0 records-table log-table">
            <thead class="table-light"><tr><th class="ps-3">When</th><th>Account</th><th>What happened</th><th>Details</th><th>Device</th><th>IP address</th></tr></thead>
            <tbody>
              @forelse ($log as $row)
                @php [$label, $badge] = $events[$row->event] ?? [ucfirst($row->event), 'bg-secondary']; @endphp
                <tr>
                  <td class="ps-3">{{ $row->created_at->format('D, M d, Y') }}<br><small class="text-muted">{{ $row->created_at->format('g:i:s A') }}</small></td>
                  <td>
                    @if ($row->user)
                      <strong>{{ $row->user->name }}</strong>
                      <br><small class="text-muted">{{ $row->username }}{{ $row->user->trashed() ? ' · deleted' : '' }}{{ $row->user->isOwner() ? ' · owner account' : '' }}</small>
                    @else
                      <span class="text-muted">{{ $row->username }}</span><br><small class="text-muted">no such account</small>
                    @endif
                  </td>
                  <td><span class="badge {{ $badge }}">{{ $label }}</span></td>
                  <td class="wrap"><small>{{ $row->detail ?? '–' }}</small></td>
                  <td><small>{{ $row->device ?? '–' }}</small></td>
                  <td><small>{{ $row->ip ?? '–' }}</small></td>
                </tr>
              @empty
                <tr><td colspan="6" class="text-center text-muted py-3">Nothing recorded for this filter.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
        <div class="card-footer small text-muted d-flex flex-wrap justify-content-between align-items-center gap-2">
          <span>Times are Philippine time. "Online now" in the account list = used the system in the last 5 minutes. {{ $log->total() }} entr{{ $log->total() === 1 ? 'y' : 'ies' }}.</span>
          {{ $log->links() }}
        </div>
      </div>
    </div>
  </div>
@endsection

@push('scripts')
<script>
  // Open the tab named in the address (#access), e.g. after filtering or paging the access log
  const showTab = () => {
    const btn = document.querySelector(`[data-bs-target="${location.hash || '#accounts'}"]`);
    if (btn) bootstrap.Tab.getOrCreateInstance(btn).show();
  };
  showTab();
  window.addEventListener('hashchange', showTab);

  // Clear log: show the fields for the chosen way, and preview how many entries would be deleted
  const clearForm = document.getElementById('clearForm');
  if (clearForm) {
    const preview = document.getElementById('clearPreview');
    const val = id => document.getElementById(id).value;
    const mode = () => clearForm.querySelector('input[name=mode]:checked').value;
    let timer = null;

    function showMode() {
      clearForm.querySelectorAll('.clear-mode').forEach(el => {
        const on = el.dataset.mode === mode();
        el.classList.toggle('d-none', !on);
        el.querySelectorAll('input[type=date]').forEach(i => i.required = on);
      });
      updatePreview();
    }

    function updatePreview() {
      clearTimeout(timer);
      timer = setTimeout(async () => {
        const params = new URLSearchParams({ mode: mode() });
        if (mode() === 'age') {
          params.set('older_than', val('older_than'));
        } else {
          if (!val('from_date') || !val('to_date')) { preview.textContent = 'Pick the dates.'; preview.className = 'small text-muted'; return; }
          ['from_date', 'from_time', 'to_date', 'to_time'].forEach(k => { if (val(k)) params.set(k, val(k)); });
        }
        try {
          const res = await fetch('/owner/staff/access/clear-preview?' + params, { headers: { 'Accept': 'application/json' } });
          const data = await res.json();
          if (data.error || data.errors) {
            preview.textContent = data.error || 'Check the dates.'; preview.className = 'small fw-semibold text-danger';
          } else {
            preview.textContent = `Will delete ${data.count} entr${data.count === 1 ? 'y' : 'ies'} (${data.label}).`;
            preview.className = 'small fw-semibold ' + (data.count ? 'text-danger' : 'text-muted');
          }
        } catch (e) { preview.textContent = ''; }
      }, 250);
    }

    clearForm.querySelectorAll('input[name=mode], #older_than, #from_date, #from_time, #to_date, #to_time')
      .forEach(el => el.addEventListener('change', showMode));
    document.getElementById('clearTimes').addEventListener('click', () => {
      document.getElementById('from_time').value = ''; document.getElementById('to_time').value = ''; updatePreview();
    });
    // The "to" date cannot be before the "from" date
    document.getElementById('from_date').addEventListener('change', e => { document.getElementById('to_date').min = e.target.value; });
    document.getElementById('clearLog').addEventListener('shown.bs.collapse', updatePreview);
    showMode();
  }
  document.querySelectorAll('[data-bs-toggle="tab"]').forEach(b =>
    b.addEventListener('shown.bs.tab', e => history.replaceState(null, '', e.target.dataset.bsTarget)));
</script>
@endpush
