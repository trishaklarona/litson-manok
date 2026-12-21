{{-- Live clock (Philippine time). Starts from the server's time, so a wrong device clock does not matter. --}}
<div class="live-clock {{ $class ?? '' }}" role="timer" aria-live="off" aria-label="Current date and time"
     data-server-ms="{{ now()->getTimestampMs() }}" data-tz="{{ config('app.timezone') }}">
  <span class="clock-time">{{ now()->format('g:i:s A') }}</span>
  <span class="clock-date">{{ now()->format('D, M j, Y') }}</span>
</div>
