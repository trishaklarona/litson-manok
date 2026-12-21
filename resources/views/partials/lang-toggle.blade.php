{{-- Language switch: English or Filipino (Tagalog). Remembered on this device. --}}
@php $loc = app()->getLocale(); @endphp
<div class="lang-switch {{ $class ?? '' }}" role="group" aria-label="Language / Wika">
  <a href="/lang/en" class="{{ $loc === 'en' ? 'on' : '' }}" lang="en" hreflang="en" title="English" @if ($loc === 'en') aria-current="true" @endif>EN</a>
  <a href="/lang/fil" class="{{ $loc === 'fil' ? 'on' : '' }}" lang="fil" hreflang="fil" title="Tagalog" @if ($loc === 'fil') aria-current="true" @endif>TL</a>
</div>
