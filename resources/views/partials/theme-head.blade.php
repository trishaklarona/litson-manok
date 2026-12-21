{{-- Applies the saved light/dark choice before the page is drawn, so it never flashes white. --}}
<meta name="color-scheme" content="light dark">
<script>
  (function () {
    var t = 'light';
    try { t = localStorage.getItem('lm-theme') === 'dark' ? 'dark' : 'light'; } catch (e) {}
    document.documentElement.setAttribute('data-theme', t);
    document.documentElement.setAttribute('data-bs-theme', t);
  })();
</script>
