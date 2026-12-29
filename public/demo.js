// What a betting site does around the payment window. The same code is in the developer guide.
(() => {
  document.querySelectorAll('[data-send]').forEach((s) => s.addEventListener('change', () => s.form.submit()));
  const page = document.querySelector('[data-reload]');
  if (page) setTimeout(() => location.reload(), (Number(page.dataset.reload) + 1) * 1000);
  const frame = document.getElementById('lalapay');
  if (!frame) return;
  const origin = new URL(frame.src).origin;
  addEventListener('message', (e) => {
    const m = e.data;
    if (e.origin !== origin || e.source !== frame.contentWindow || !m || m.source !== 'lalapay-checkout' || m.version !== 1) return;
    if (m.event === 'ready' || m.event === 'resize') frame.style.height = Math.max(320, Math.min(4000, Number(m.data.height) || 0)) + 'px';
    if (m.event === 'close') location.assign(frame.dataset.back);
  });
})();
