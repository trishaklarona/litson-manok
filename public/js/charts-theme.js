// Shared Chart.js look: brand fonts and colors, in light and dark mode. Load right after chart.umd.min.js.
(function () {
  if (!window.Chart) return;
  const d = Chart.defaults;
  const LIGHT = { text: '#5E6E62', grid: '#E6ECE1', tooltip: '#0E4A25', leaf: '#0E4A25', grey: '#C9D3C3' };
  const DARK  = { text: '#A9BBAD', grid: '#243A2B', tooltip: '#0B2E18', leaf: '#BFE8C9', grey: '#4C6052' };
  const isDark = () => document.documentElement.getAttribute('data-theme') === 'dark';

  d.font.family = "'DM Sans', 'Segoe UI', system-ui, sans-serif";
  d.font.size = 12;
  d.plugins.legend.labels.usePointStyle = true;
  d.plugins.legend.labels.boxWidth = 8;
  d.plugins.tooltip.titleFont = { family: "'Bitter', Georgia, serif", weight: '700' };
  d.plugins.tooltip.padding = 10;
  d.plugins.tooltip.cornerRadius = 8;
  d.elements.bar.borderRadius = 4;
  window.BRAND = { green: '#2BA84A', leaf: '#0E4A25', sign: '#F7D51D', flame: '#EE6A1F', danger: '#C23A22', warn: '#E0A526', grey: '#C9D3C3' };

  function setDefaults(p) {
    d.color = p.text;
    d.borderColor = p.grid;
    d.plugins.tooltip.backgroundColor = p.tooltip;
    BRAND.leaf = p.leaf;
    BRAND.grey = p.grey;
  }
  setDefaults(isDark() ? DARK : LIGHT);

  // Re-color charts already on the page when the theme is switched
  document.addEventListener('themechange', () => {
    const to = isDark() ? DARK : LIGHT, from = isDark() ? LIGHT : DARK;
    setDefaults(to);
    const swap = c => Array.isArray(c) ? c.map(swap) : (c === from.leaf ? to.leaf : c === from.grey ? to.grey : c);
    Object.values(Chart.instances).forEach(ch => {
      ch.data.datasets.forEach(ds => { ds.borderColor = swap(ds.borderColor); ds.backgroundColor = swap(ds.backgroundColor); });
      Object.values(ch.options.scales || {}).forEach(s => {
        if (s.grid) s.grid.color = to.grid;
        if (s.ticks) s.ticks.color = to.text;
        if (s.title) s.title.color = to.text;
      });
      if (ch.options.plugins?.legend?.labels) ch.options.plugins.legend.labels.color = to.text;
      if (ch.options.plugins?.title) ch.options.plugins.title.color = to.text;
      if (ch.options.plugins?.tooltip) ch.options.plugins.tooltip.backgroundColor = to.tooltip;
      ch.update('none');
    });
  });
})();
