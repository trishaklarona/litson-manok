@extends('layouts.auth')

@section('title', __('Log in'))

@section('content')
  <h2>{{ __('Log in') }}</h2>
  <p class="sub">{{ __('For branch staff and the owner.') }}</p>

  @error('username')
    <div class="alert alert-danger py-2">{{ $message }}</div>
  @enderror

  <form method="POST" action="/login">
    @csrf
    <div class="mb-3">
      <label for="username" class="form-label small">{{ __('Username') }}</label>
      <input type="text" class="form-control form-control-lg" id="username" name="username" value="{{ old('username') }}" autocomplete="username" required autofocus>
    </div>
    <div class="mb-4">
      <label for="password" class="form-label small">{{ __('Password') }}</label>
      <input type="password" class="form-control form-control-lg" id="password" name="password" autocomplete="current-password" required>
    </div>
    <button type="submit" class="btn btn-green w-100">{{ __('Log in') }}</button>
  </form>

  <p class="text-center small mt-4 mb-0 text-muted">
    {{ __('New staff member? Ask the owner to create your account.') }}
  </p>
@endsection
