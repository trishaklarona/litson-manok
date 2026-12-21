@extends('layouts.app')

@section('title', 'Pricing Setup')

@section('content')
  <div class="page-head"><div><h1 class="page-title">Pricing</h1><p class="page-sub">Selling prices for whole and half litson manok.</p></div></div>

  <div class="row">
    <div class="col-lg-5">
      <div class="card custom-card">
        <div class="card-header custom-header">Selling prices</div>
        <div class="card-body">
          <form method="POST" action="/owner/pricing">
            @csrf
            @foreach ($products as $p)
              <div class="mb-3">
                <label for="price_{{ $p->code }}" class="form-label small">{{ $p->product_name }}</label>
                <div class="input-group">
                  <span class="input-group-text">₱</span>
                  <input type="number" step="0.01" min="1" class="form-control form-control-lg" id="price_{{ $p->code }}"
                         name="price[{{ $p->code }}]" value="{{ old("price.{$p->code}", number_format($p->price, 2, '.', '')) }}" required>
                </div>
                <div class="form-text">
                  Counts as {{ rtrim(rtrim(number_format($p->chicken_equiv, 2), '0'), '.') }} chicken.
                  @if ($p->updated_at) Last changed {{ $p->updated_at->format('M d, Y') }}. @endif
                </div>
              </div>
            @endforeach
            <div class="alert alert-light border small" id="halfCheck"></div>
            <button class="btn btn-green w-100 py-2">Save prices</button>
          </form>
        </div>
      </div>
      <p class="small text-muted">
        Staff see these prices on the End-of-Day form. Each report saves the price used that day,
        so changing a price does not change past sales.
      </p>
    </div>

    <div class="col-lg-7">
      <div class="card custom-card">
        <div class="card-header custom-header">Price history</div>
        <div class="card-body p-0 table-responsive">
          <table class="table table-hover mb-0 records-table">
            <thead class="table-light"><tr><th class="ps-3">Date</th><th>Product</th><th>Old</th><th>New</th><th>Change</th><th>By</th></tr></thead>
            <tbody>
              @forelse ($history as $h)
                @php $chg = $h->old_price ? ($h->new_price - $h->old_price) / $h->old_price * 100 : null; @endphp
                <tr>
                  <td class="ps-3">{{ $h->changed_at->format('M d, Y g:i A') }}</td>
                  <td>{{ $h->product->product_name }}</td>
                  <td>₱{{ number_format($h->old_price, 2) }}</td>
                  <td><strong>₱{{ number_format($h->new_price, 2) }}</strong></td>
                  <td class="{{ $chg > 0 ? 'text-success' : 'text-danger' }}">{{ $chg !== null ? ($chg > 0 ? '+' : '') . round($chg, 1) . '%' : '' }}</td>
                  <td>{{ $h->user?->name }}</td>
                </tr>
              @empty
                <tr><td colspan="6" class="text-center text-muted py-3">No price changes yet.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
@endsection

@push('scripts')
<script>
  // Show how the half price compares with half of the whole price
  const whole = document.getElementById('price_whole'), half = document.getElementById('price_half');
  const box = document.getElementById('halfCheck');
  function check() {
    const w = parseFloat(whole.value) || 0, h = parseFloat(half.value) || 0;
    if (!w || !h) { box.textContent = ''; return; }
    const diff = h * 2 - w;
    box.textContent = diff >= 0
      ? `Two halves cost ₱${diff.toFixed(2)} more than one whole (premium for buying half).`
      : `Two halves cost ₱${(-diff).toFixed(2)} less than one whole. Check the half price.`;
  }
  whole.addEventListener('input', check); half.addEventListener('input', check); check();
</script>
@endpush
