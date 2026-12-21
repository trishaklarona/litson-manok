@php
  $navUser = auth()->user();
  $pendingCount = $navUser?->isOwner() ? \App\Models\InventoryRequest::where('status', 'pending')->count() : 0;
@endphp
<header class="navbar">
  <a href="/" class="logo" aria-label="Dashboard">
    <img src="{{ asset('images/logo.png') }}" alt="Marinduqueño's Litson Manok" class="header-logo">
  </a>
  <nav class="nav-links" aria-label="Main">
    <a href="/" class="{{ request()->is('/') ? 'active' : '' }}">{{ __('Dashboard') }}</a>
    @if ($navUser && !$navUser->isOwner() && $navUser->branch_id)
      <a href="/branch/{{ $navUser->branch_id }}" class="{{ request()->is('branch/*') ? 'active' : '' }}">{{ __('My branch') }}</a>
    @endif
    @if ($navUser?->isOwner())
      <a href="/summary" class="{{ request()->is('summary') ? 'active' : '' }}">Summary</a>
      <a href="/owner/verify" class="{{ request()->is('owner/verify') ? 'active' : '' }}">Verify
        @if ($pendingCount)<span class="nav-count" aria-label="{{ $pendingCount }} waiting">{{ $pendingCount }}</span>@endif
      </a>
      <a href="/owner/deliveries" class="{{ request()->is('owner/deliveries') ? 'active' : '' }}">Deliveries</a>
      <a href="/owner/commissary" class="{{ request()->is('owner/commissary') ? 'active' : '' }}">Commissary</a>
      <a href="/owner/pricing" class="{{ request()->is('owner/pricing') ? 'active' : '' }}">Pricing</a>
      <a href="/owner/staff" class="{{ request()->is('owner/staff') ? 'active' : '' }}">Staff</a>
    @endif
    <div class="nav-user">
      @include('partials.lang-toggle')
      @include('partials.theme-toggle')
      <a href="/account/password" class="nav-me {{ request()->is('account/password') ? 'active' : '' }}" title="{{ __('Change my password') }}">
        {{ $navUser->name }}<small>{{ $navUser->isOwner() ? __('Owner') : __('Staff') }} · {{ __('my password') }}</small>
      </a>
      <form method="POST" action="/logout" class="m-0">
        @csrf
        <button type="submit" class="btn-logout">{{ __('Log out') }}</button>
      </form>
    </div>
  </nav>
</header>
<div class="clock-strip" aria-label="Current date and time">
  @include('partials.clock', ['class' => 'strip-clock'])
</div>
