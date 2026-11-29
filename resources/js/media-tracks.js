/*
 * Untertitel/Kapitel per Skript statt <track> (Core\MediaTracks::script) – nur für Videos mit mehreren Spuren.
 *
 * iOS 18 (Safari): Ein <video> mit zwei oder mehr <track>-Kindern scheitert beim Abspielen mit MEDIA_ERR_SRC_NOT_SUPPORTED,
 * obwohl MP4 und WebVTT stimmen (videojs/video.js#9648) – eine Spur geht. Deshalb legt das Skript für jede <track> mit
 * addTextTrack() eine gleiche Spur an, lädt die WebVTT-Datei selbst, setzt die Cues und nimmt das Element heraus. Die
 * Steuerung des Browsers zeigt die Spuren wie vorher (Untertitel-Menü), die Standardspur ist eingeschaltet.
 * Ohne JavaScript bleiben die <track>-Elemente stehen. Videos im Player von NativeCSS (<ncss-video-player>, Kit native)
 * übernimmt dessen eigener Code (media-core.js, gleiches Verfahren).
 */
(() => {
  const toSec = (s) => s.trim().split(':').reverse().reduce((sum, v, i) => sum + parseFloat(v.replace(',', '.')) * 60 ** i, 0);
  const parseVtt = (text) => {
    const cues = [];
    String(text).replace(/\r\n?/g, '\n').split(/\n{2,}/).forEach((block) => {
      const lines = block.split('\n');
      const at = lines.findIndex((l) => l.includes('-->'));
      if (at === -1) return;   // Kopf, NOTE, STYLE, REGION
      const [from, rest] = lines[at].split('-->');
      const body = lines.slice(at + 1).join('\n').trim();
      if (body) cues.push({ start: toSec(from), end: toSec(rest.trim().split(/\s+/)[0]), text: body });
    });
    return cues;
  };

  const adopt = (video) => {
    const els = Array.from(video.querySelectorAll(':scope > track[src]'));
    if (els.length < 2 || video.closest('ncss-video-player')) return;
    els.forEach((el) => {
      const kind = el.kind || 'subtitles';
      const tt = video.addTextTrack(kind, el.label, el.srclang);
      const show = el.default && kind !== 'chapters' && kind !== 'metadata';
      tt.mode = show ? 'showing' : (kind === 'chapters' || kind === 'metadata' ? 'hidden' : 'disabled');
      const src = el.src;
      el.remove();
      fetch(src, { credentials: 'same-origin' }).then((r) => (r.ok ? r.text() : '')).then((text) => {
        for (const c of parseVtt(text)) {
          try { tt.addCue(new VTTCue(c.start, c.end, c.text)); } catch { /* ungültige Zeit */ }
        }
      }).catch(() => {});
    });
  };

  const run = () => {
    if (typeof window.VTTCue !== 'function') return;
    document.querySelectorAll('video').forEach((v) => { if (typeof v.addTextTrack === 'function') adopt(v); });
  };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run, { once: true });
  else run();
})();
