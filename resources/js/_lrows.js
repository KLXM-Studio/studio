/*
 * Link-Zeilen der Seitenleiste (Core\Fields::renderLinkRows): „Button 1“, „Button 2“ … – leere Zeilen nach der letzten befüllten
 * stecken hinter „+ Weiterer Button“. Gespeichert wird wie bisher in den einzelnen Feldern (button_label, button2_link …).
 * „Leeren“ (×) löscht Beschriftung und Ziel einer Zeile; die letzte sichtbare leere Zeile (nicht die erste) verschwindet wieder.
 */
const filled = row => [...row.querySelectorAll('input[name], textarea[name]')].some(i => i.type !== 'hidden' ? i.value.trim() !== '' : false)
  || [...row.querySelectorAll('input[type=hidden][name]')].some(i => i.value.trim() !== '');

function sync(box) {
  const rows = [...box.querySelectorAll(':scope > [data-lrow]')];
  const add = box.querySelector(':scope > [data-lrow-add]');
  if (add) add.hidden = !rows.some(r => r.hidden);
}

function clearRow(row) {
  row.querySelectorAll('input[name]:not([type=hidden]), textarea[name]').forEach(i => {
    if (i.closest('[data-link-field]')) return;
    i.value = '';
    i.dispatchEvent(new Event('input', { bubbles: true }));
    i.dispatchEvent(new Event('change', { bubbles: true }));
  });
  row.querySelectorAll('[data-link-field]').forEach(box => {
    const btn = box.querySelector('[data-link-clear]');
    if (btn) { btn.click(); return; }
    const i = box.querySelector('input');
    if (i && i.value !== '') { i.value = ''; i.dispatchEvent(new Event('input', { bubbles: true })); i.dispatchEvent(new Event('change', { bubbles: true })); }
  });
}

export function initLinkRows(scope = document) {
  const list = [...(scope.querySelectorAll?.('[data-lrows]') || [])];
  list.forEach(box => {
    if (box._lrows) return;
    box._lrows = true;
    box.addEventListener('click', e => {
      const add = e.target.closest('[data-lrow-add]');
      if (add && box.contains(add)) {
        const next = box.querySelector(':scope > [data-lrow][hidden]');
        if (next) { next.hidden = false; next.querySelector('input:not([type=hidden])')?.focus(); }
        sync(box);
        return;
      }
      const del = e.target.closest('[data-lrow-clear]');
      if (!del || !box.contains(del)) return;
      const row = del.closest('[data-lrow]');
      clearRow(row);
      const rows = [...box.querySelectorAll(':scope > [data-lrow]')];
      const i = rows.indexOf(row);
      const later = rows.slice(i + 1).filter(r => !r.hidden);
      // Nur die letzte sichtbare Zeile verschwindet – sonst entstünde eine Lücke zwischen Button 1 und Button 3
      if (i > 0 && !later.length && !filled(row)) {
        row.hidden = true;
        box.querySelector(':scope > [data-lrow-add]')?.focus();
      } else row.querySelector('input:not([type=hidden])')?.focus();
      sync(box);
    });
    sync(box);
  });
}
