<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  @include('partials.theme-head')
  <title>@yield('title', 'Dashboard') - Marinduqueño's Litson Manok</title>
  <link rel="icon" href="{{ asset('favicon.ico') }}">
  <link href="{{ asset('vendor/bootstrap.min.css') }}" rel="stylesheet">
  <link rel="stylesheet" href="{{ asset('css/style.css') }}?v=15">
  @hasSection('styles')
    <style>@yield('styles')</style>
  @endif
</head>
<body>

@include('partials.navbar')

<main class="container page">
  @if ($errors->any())
    <div class="alert alert-danger">
      @foreach ($errors->all() as $error)
        <div>{{ $error }}</div>
      @endforeach
    </div>
  @endif
  @if (session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
  @endif
  @if (session('error'))
    <div class="alert alert-warning">{{ session('error') }}</div>
  @endif

  @yield('content')
</main>

<script src="{{ asset('vendor/bootstrap.bundle.min.js') }}"></script>
@stack('scripts')
  <script src="{{ asset('js/clock.js') }}?v=2"></script>
  <script src="{{ asset('js/theme.js') }}?v=1"></script>
  <script src="{{ asset('js/password-toggle.js') }}?v=1"></script>
</body>
</html>
