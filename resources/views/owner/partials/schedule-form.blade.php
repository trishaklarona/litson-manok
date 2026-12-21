{{-- One branch's weekly schedule: days + time. $b = branch, $days = weekday labels, $what = "supplier delivery" / "delivery" --}}
@php $set = $b->deliverySchedules->pluck('day_of_week')->map(fn ($d) => (int) $d)->all(); @endphp
<form method="POST" action="/owner/deliveries/schedule" class="border rounded p-3 mb-3">
  @csrf
  <input type="hidden" name="branch_id" value="{{ $b->branch_id }}">
  <div class="d-flex justify-content-between flex-wrap gap-2 mb-2">
    <strong>{{ $b->branch_name }}@if ($b->is_commissary) <span class="badge bg-info ms-1">Commissary</span>@endif</strong>
    <small class="text-muted">{{ count($set) }} {{ $what }} day(s) a week</small>
  </div>
  <div class="d-flex flex-wrap align-items-center gap-2">
    <div class="btn-group day-check flex-wrap" role="group" aria-label="{{ ucfirst($what) }} days for {{ $b->branch_name }}">
      @foreach ($days as $i => $label)
        <input type="checkbox" class="btn-check" name="days[]" value="{{ $i }}" id="day{{ $b->branch_id }}_{{ $i }}" {{ in_array($i, $set, true) ? 'checked' : '' }}>
        <label class="btn btn-outline-success btn-sm" for="day{{ $b->branch_id }}_{{ $i }}">{{ $label }}</label>
      @endforeach
    </div>
    <input type="time" name="delivery_time" class="form-control form-control-sm" style="width:120px" aria-label="{{ ucfirst($what) }} time"
           value="{{ substr($b->deliverySchedules->first()?->delivery_time ?? '06:00', 0, 5) }}" required>
    <button class="btn btn-sm btn-green">Save</button>
  </div>
</form>
