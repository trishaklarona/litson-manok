// Live clock for every page (partials/clock.blade.php).
// Uses the server's time at page load plus the time passed since, shown in the store's time zone.
(function () {
  const clocks = document.querySelectorAll('.live-clock');
  if (!clocks.length) return;

  const first = clocks[0];
  const offset = Number(first.dataset.serverMs) - Date.now();   // device clock error
  const tz = first.dataset.tz || 'Asia/Manila';
  const loc = document.documentElement.lang === 'fil' ? 'fil-PH' : 'en-PH';   // EN | TL switch
  const timeFmt = new Intl.DateTimeFormat(loc, { timeZone: tz, hour: 'numeric', minute: '2-digit', second: '2-digit', hour12: true });
  const dateFmt = new Intl.DateTimeFormat(loc, { timeZone: tz, weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });

  function tick() {
    const now = new Date(Date.now() + offset);
    const t = timeFmt.format(now).replace(/\u202f/g, ' ').toUpperCase();
    const d = dateFmt.format(now);
    clocks.forEach(c => {
      c.querySelector('.clock-time').textContent = t;
      c.querySelector('.clock-date').textContent = d;
    });
  }
  tick();
  setTimeout(function loop() { tick(); setTimeout(loop, 1000 - (Date.now() + offset) % 1000); }, 1000 - (Date.now() + offset) % 1000);
})();
