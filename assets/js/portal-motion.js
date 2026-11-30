/* Portal motion powered by locally hosted Anime.js 4.5.0 (MIT). */
(() => {
  if (!window.anime?.animate) return;
  const preference = matchMedia('(prefers-reduced-motion: reduce)');
  const active = new Map();
  const visible = el => el instanceof HTMLElement && !el.hidden && el.getClientRects().length > 0;
  function play(el, properties, delay = 0) {
    if (preference.matches || document.hidden || !visible(el)) return;
    active.get(el)?.revert();
    const animation = anime.animate(el, {
      ...properties, duration: 260, delay, ease: 'outQuad',
      onComplete: self => { self.revert(); active.delete(el); }
    });
    active.set(el, animation);
  }
  function reveal(el, delay = 0) {
    play(el, { opacity: [0.4, 1], translateY: [8, 0] }, delay);
  }
  // Bound the work and animate only what is currently on screen.
  const candidates = [...document.querySelectorAll('main > .panel, main > .cards > .card, main > .page-header, .login-card, .system-login-card')];
  candidates.filter(el => {
    const box = el.getBoundingClientRect();
    return box.bottom > 0 && box.top < innerHeight;
  }).slice(0, 10).forEach((el, i) => reveal(el, i * 30));
  document.querySelectorAll('.flash').forEach(el => reveal(el));

  const observer = new MutationObserver(records => {
    for (const record of records) {
      const el = record.target;
      if (record.type === 'attributes') {
        if (record.attributeName === 'open' && el.matches('dialog[open]')) {
          play(el, { opacity: [0.5, 1], scale: [0.98, 1] });
        } else if (record.attributeName === 'hidden' && el.matches('.portal-feedback') && !el.hidden) {
          reveal(el);
        } else if (record.attributeName === 'class' && el.matches('.school-id-copy-button.copied') && !(record.oldValue || '').split(/\s+/).includes('copied')) {
          play(el, { scale: [1.1, 1] });
        }
      } else {
        for (const node of record.addedNodes) {
          if (node instanceof HTMLElement && node.matches('.flash, .excel-upload-progress')) reveal(node);
        }
      }
    }
  });
  observer.observe(document.body, { subtree: true, childList: true, attributes: true, attributeOldValue: true, attributeFilter: ['open', 'hidden', 'class'] });
  // Add feedback without overriding the buttons' own transforms or click handlers.
  document.addEventListener('pointerdown', event => {
    const control = event.target.closest('button:not(:disabled), a.btn');
    if (control && event.button === 0) play(control, { opacity: [0.75, 1] });
  });
  const reset = () => { active.forEach(animation => animation.revert()); active.clear(); };
  preference.addEventListener('change', reset);
  window.addEventListener('pagehide', reset);
  document.addEventListener('visibilitychange', () => { if (document.hidden) reset(); });
})();
