<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  @include('partials.theme-head')
  <title>@yield('title') - Marinduqueño's Litson Manok</title>
  <link rel="icon" href="{{ asset('favicon.ico') }}">
  <link href="{{ asset('vendor/bootstrap.min.css') }}" rel="stylesheet">
  <link rel="stylesheet" href="{{ asset('css/style.css') }}?v=15">
</head>
<body>
  <div class="auth">
    {{-- Green band across the whole page --}}
    <header class="auth-logo-band">
      <img src="{{ asset('images/logo.png') }}" alt="Marinduqueño's Litson Manok">
      <div class="auth-band-right">
        @include('partials.clock', ['class' => 'auth-clock'])
        @include('partials.lang-toggle')
        @include('partials.theme-toggle')
      </div>
    </header>

    {{-- Yellow sign across the whole page: slogan on the left, login card on the right --}}
    <div class="auth-body">
      <aside class="auth-sign">
        <div class="auth-copy">
          <p class="tagline">Yanong sarap!</p>
          <p>{{ __('Production, stock, deliveries and end-of-day sales for every branch, in one place.') }}</p>
        </div>
        <div class="auth-branches">
          @foreach (\App\Models\Branch::orderBy('branch_id')->pluck('branch_name') as $name)
            <span>{{ $name }}</span>
          @endforeach
        </div>
      </aside>

      <main class="auth-form">
        <div class="auth-form-inner">
          @yield('content')
        </div>
      </main>

      @include('partials.flame', ['class' => 'auth-flame'])
    </div>
  </div>
  <script src="{{ asset('js/clock.js') }}?v=2"></script>
  <script src="{{ asset('js/theme.js') }}?v=1"></script>
  <script src="{{ asset('js/password-toggle.js') }}?v=1"></script>
</body>
</html>
