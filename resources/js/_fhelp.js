/*
 * Seitenleiste des Editors: Hilfetexte an Feldern hinter einem kleinen (?) neben der Beschriftung – aufklappen per Klick statt
 * beim Fokus. So verschiebt sich beim Verlassen eines Feldes nichts (ein Klick daneben träfe sonst ins Leere). Die Hilfe bleibt
 * für Screenreader lesbar (nur optisch verborgen, aria-describedby am Feld bleibt).
 */
let seq = 0;
export function initHelpToggles(scope = document) {
  const root = scope.closest?.('.cms-drawer') || (scope.matches?.('.cms-drawer') ? scope : null);
  if (!root && !scope.querySelector?.('.cms-tab, [data-drawer-tunes]')) return;
  scope.querySelectorAll('.cms-tab .f > .f-help:not(.f-warn), [data-drawer-tunes] .f > .f-help').forEach(help => {
    const f = help.parentElement;
    if (f._help || f.closest('.f-lrow, .rep-row')) return;
    f._help = true;
    const head = f.querySelector(':scope > label, :scope > .f-label, :scope > legend');
    if (!head) return;
    help.id ||= 'fh-' + (++seq);
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'f-helpbtn';
    btn.textContent = '?';
    btn.setAttribute('aria-expanded', 'false');
    btn.setAttribute('aria-controls', help.id);
    btn.setAttribute('aria-label', (window.CMSAdmin?.t?.('Hilfe zu „{label}“', { label: head.textContent.trim() })) || 'Hilfe');
    btn.addEventListener('click', () => {
      const open = !f.classList.contains('is-help');
      f.classList.toggle('is-help', open);
      btn.setAttribute('aria-expanded', String(open));
    });
    f.classList.add('has-help');
    head.after(btn);
  });
}
