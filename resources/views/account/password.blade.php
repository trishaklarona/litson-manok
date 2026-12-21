@extends('layouts.app')

@section('title', __('My password'))

@section('content')
  <div class="page-head">
    <div>
      <h1 class="page-title">{{ __('My password') }}</h1>
      <p class="page-sub">{{ __('Logged in as') }} <strong>{{ auth()->user()->username }}</strong>. {{ __('If the owner gave you your first password, change it here.') }}</p>
    </div>
  </div>

  <div class="row">
    <div class="col-lg-5">
      <div class="card custom-card">
        <div class="card-header custom-header">{{ __('Change password') }}</div>
        <div class="card-body">
          <form method="POST" action="/account/password">
            @csrf
            <div class="mb-3">
              <label for="current_password" class="form-label small">{{ __('Current password') }}</label>
              <input type="password" class="form-control" id="current_password" name="current_password" autocomplete="current-password" required>
            </div>
            <div class="mb-3">
              <label for="password" class="form-label small">{{ __('New password') }} <span class="text-muted fw-normal">{{ __('(at least 8 characters)') }}</span></label>
              <input type="password" class="form-control" id="password" name="password" autocomplete="new-password" minlength="8" required>
            </div>
            <div class="mb-4">
              <label for="password_confirmation" class="form-label small">{{ __('Repeat new password') }}</label>
              <input type="password" class="form-control" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required>
            </div>
            <button class="btn btn-green w-100 py-2">{{ __('Change password') }}</button>
          </form>
        </div>
      </div>
    </div>
  </div>
@endsection
