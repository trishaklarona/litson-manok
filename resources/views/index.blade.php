@extends('layouts.app')

@section('title', __('Dashboard'))

@section('content')
  @if (!$user->isOwner() && $cards->isEmpty())
    <div class="alert alert-warning">
      <strong>{{ __('Your account has no branch yet.') }}</strong> {{ __('Ask the owner to assign you to a branch on the Staff page, then log in again.') }}
    </div>
  @else
  {{-- Signboard: today at a glance --}}
  <section class="signboard" aria-labelledby="greeting">
    <div class="signboard-body">
      @include('partials.flame', ['class' => 'signboard-flame'])
      <p class="signboard-date">{{ now()->translatedFormat('l, F j') }}</p>
      <h1 id="greeting">{{ $greeting }}, {{ \Illuminate\Support\Str::before($user->name, ' - ') }}!</h1>
      <p class="signboard-lead">
        @if ($user->isOwner())
          {{ __('Here is how the :count branches are doing today.', ['count' => $cards->count()]) }}
        @else
          {{ __('Here is how :name is doing today.', ['name' => $cards->first()['name'] ?? __('your branch')]) }}
        @endif
      </p>

      <div class="sign-stats">
        <div class="sign-stat">
          <span class="n">{{ number_format($grilled) }}</span>
          <span class="t">{{ __('chickens grilled today') }}</span>
        </div>
        <div class="sign-stat">
          <span class="n">₱{{ number_format($sales, 0) }}</span>
          <span class="t">{{ __('sales counted (:done of :total end-of-day)', ['done' => $eod_done, 'total' => $cards->count()]) }}</span>
        </div>
        @if ($user->isOwner())
          <a href="/owner/verify" class="sign-stat {{ $pending ? 'alert-stat' : '' }}">
            <span class="n">{{ $pending }}</span>
            <span class="t">{{ $pending === 1 ? __('entry to verify') : __('entries to verify') }}</span>
          </a>
        @else
          <a href="/branch/{{ $cards->first()['id'] ?? '' }}#deliveries" class="sign-stat {{ $incoming ? 'alert-stat' : '' }}">
            <span class="n">{{ $incoming }}</span>
            <span class="t">{{ $incoming === 1 ? __('delivery to receive') : __('deliveries to receive') }}</span>
          </a>
        @endif
        @if ($user->isOwner())
          <a href="/owner/deliveries" class="sign-stat {{ $urgent ? 'alert-stat' : '' }}">
            <span class="n">{{ $urgent }}</span>
            <span class="t">{{ $urgent === 1 ? __('branch needs marinated chicken now') : __('branches need marinated chicken now') }}</span>
          </a>
        @else
          @php $mine = $cards->first(); @endphp
          <a href="/branch/{{ $mine['id'] ?? '' }}#inventory" class="sign-stat {{ ($mine['level'] ?? '') === 'danger' ? 'alert-stat' : '' }}">
            <span class="n">{{ $mine['raw'] ?? 0 }}</span>
            <span class="t">{{ ($mine['level'] ?? '') === 'danger' ? __('chicken left, running out') : __('chicken left') }}</span>
          </a>
        @endif
      </div>
    </div>
    <div class="signboard-band">
      @forelse ($cards->filter(fn ($c) => $c['next']) as $c)
        @php $when = $c['next']->isToday() ? __('today') : $c['next']->translatedFormat('D, M j'); @endphp
        <span>{{ !empty($c['is_commissary'])
          ? __('Next supplier delivery to :name: :when', ['name' => $c['name'], 'when' => $when])
          : __('Next delivery to :name: :when', ['name' => $c['name'], 'when' => $when]) }}</span>
      @empty
        <span>{{ __('No delivery schedule yet.') }}</span>
      @endforelse
    </div>
  </section>

  {{-- Branches --}}
  <section id="branches" aria-labelledby="branches-title">
    <h2 id="branches-title" class="section-title">{{ $cards->count() > 1 ? __('Branches') : __('Your branch') }}</h2>

    <div class="branch-grid">
      @foreach ($cards as $c)
        <article class="branch-card">
          <div class="branch-photo">
            @if ($c['photo'])
              <img src="{{ asset($c['photo']) }}" alt="{{ $c['name'] }} stall" loading="lazy">
            @endif
            <span class="branch-no">{{ __('Branch :id', ['id' => $c['id']]) }}</span>
          </div>
          <div class="branch-body">
            <div>
              <h3>{{ $c['name'] }}</h3>
              @if ($c['about'])<p>{{ $c['about'] }}</p>@endif
            </div>

            <div class="branch-figures">
              <div><span class="n">{{ $c['produced'] }}</span><span class="t">{{ __('grilled today') }}</span></div>
              <div><span class="n">{{ $c['sold'] !== null ? rtrim(rtrim(number_format($c['sold'], 1), '0'), '.') : '–' }}</span><span class="t">{{ __('sold today') }}</span></div>
              <div><span class="n">{{ $c['raw'] }}</span><span class="t">{{ !empty($c['is_commissary']) ? __('chicken at the commissary') : __('marinated chicken left') }}</span></div>
            </div>

            <span class="status-chip status-{{ $c['level'] }}">{{ $c['status'] }}</span>

            <a href="/branch/{{ $c['id'] }}" class="btn btn-green w-100">{{ __('Open :name', ['name' => $c['name']]) }}</a>
          </div>
        </article>
      @endforeach
    </div>
  </section>
  @endif
@endsection
