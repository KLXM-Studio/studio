/*
 * Daten → „Anordnen“ (views/data/index.php, Core\Data\TableOrder): Tabellen per Ziehen, Pfeil-Knöpfen oder „Selten genutzt“ zwischen den
 * Listen „Tabellen“ (main[]) und „Weitere Tabellen“ (more[]) verschieben; gespeichert wird das Formular.
 */
import { t } from './_i18n.js';

export function initTableOrder(scope = document) {
  const form = scope.querySelector('[data-dt-arrange]');
  if (!form) return;
  const lists = [...form.querySelectorAll('[data-dt-arr-list]')], status = form.querySelector('[data-dt-arr-status]');
  const name = row => row.querySelector('.dt-arr__name').textContent;
  const sync = () => lists.forEach(l => {
    const rows = [...l.querySelectorAll('[data-dt-arr-row]')];
    rows.forEach((r, i) => {
      r.querySelector('input').name = l.dataset.dtArrList + '[]';
      r.querySelector('[data-dt-arr-move="-1"]').disabled = i === 0;
      r.querySelector('[data-dt-arr-move="1"]').disabled = i === rows.length - 1;
      const b = r.querySelector('[data-dt-arr-toggle]');
      b.textContent = l.dataset.dtArrList === 'main' ? b.dataset.labelMain : b.dataset.labelMore;
    });
    l.classList.toggle('is-empty', !rows.length);
  });
  const say = row => {
    const l = row.parentElement, rows = [...l.querySelectorAll('[data-dt-arr-row]')];
    if (status) status.textContent = t('„{name}“ an Position {pos} von {n}', { name: name(row), pos: rows.indexOf(row) + 1, n: rows.length }) + ' – ' + document.getElementById(l.getAttribute('aria-labelledby')).textContent;
  };
  form.addEventListener('click', e => {
    const row = e.target.closest('[data-dt-arr-row]'), mv = e.target.closest('[data-dt-arr-move]'), tg = e.target.closest('[data-dt-arr-toggle]');
    if (!row || (!mv && !tg)) return;
    if (tg) lists.find(l => l !== row.parentElement).append(row);
    else if (mv.dataset.dtArrMove === '-1') row.previousElementSibling?.before(row);
    else row.nextElementSibling?.after(row);
    sync();
    say(row);
    const f = tg || mv;
    (f.disabled ? row.querySelector('[data-dt-arr-move]:not(:disabled), [data-dt-arr-toggle]') : f).focus();
  });
  // Ziehen (Maus); auf Touch-Geräten die Knöpfe
  let drag = null;
  form.addEventListener('dragstart', e => { drag = e.target.closest('[data-dt-arr-row]'); if (!drag) return; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', name(drag)); requestAnimationFrame(() => drag?.classList.add('is-drag')); });
  form.addEventListener('dragover', e => {
    const l = drag && e.target.closest('[data-dt-arr-list]');
    if (!l) return;
    e.preventDefault();
    const after = [...l.querySelectorAll('[data-dt-arr-row]:not(.is-drag)')].find(r => { const q = r.getBoundingClientRect(); return e.clientY < q.top + q.height / 2; });
    if (after) { if (drag.nextElementSibling !== after || drag.parentElement !== l) after.before(drag); }
    else if (l.lastElementChild !== drag) l.append(drag);
    l.classList.remove('is-empty');
  });
  form.addEventListener('drop', e => e.preventDefault());
  form.addEventListener('dragend', () => { if (!drag) return; drag.classList.remove('is-drag'); sync(); say(drag); drag = null; });
  sync();
}
