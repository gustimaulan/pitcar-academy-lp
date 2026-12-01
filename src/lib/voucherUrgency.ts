/**
 * The "act now" line under a voucher, built only from what the voucher really
 * has: its end date (a live countdown in the last 48 hours) and its remaining
 * quota. A voucher with neither gets the one true constraint left: the code
 * only counts if it is applied before payment. Nothing here invents a deadline.
 *
 * Markup it fills (any element can hold it):
 *   [data-u-main]  the headline: "Berakhir dalam" or "Berlaku sampai ..."
 *   [data-u-clock] the ticking hh:mm:ss, aria-hidden (the note carries the date)
 *   [data-u-note]  the date in words and the remaining quota
 *   [data-u-icon]  the clock icon, hidden when there is no deadline
 */

export type VoucherTiming = { ends_at?: string | null; remaining?: number | null };

const COUNTDOWN_FROM_MS = 48 * 60 * 60 * 1000;

const dateLabel = (d: Date) =>
  new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta' })
    .format(d)
    .replace(/\s+pukul\s+/, ', ') + ' WIB';

function clock(ms: number): string {
  const total = Math.max(0, Math.floor(ms / 1000));
  const days = Math.floor(total / 86400);
  const pad = (n: number) => String(n).padStart(2, '0');
  const hms = `${pad(Math.floor((total % 86400) / 3600))}:${pad(Math.floor((total % 3600) / 60))}:${pad(total % 60)}`;
  return days > 0 ? `${days} hari ${hms}` : hms;
}

/** Fills the box and keeps the countdown running. Returns a stop function. */
export function mountUrgency(box: HTMLElement, timing: VoucherTiming, onExpire?: () => void): () => void {
  const main = box.querySelector<HTMLElement>('[data-u-main]');
  const tick = box.querySelector<HTMLElement>('[data-u-clock]');
  const note = box.querySelector<HTMLElement>('[data-u-note]');
  const icon = box.querySelector<HTMLElement>('[data-u-icon]');
  const ends = timing.ends_at ? new Date(timing.ends_at) : null;
  const quota = typeof timing.remaining === 'number' && timing.remaining > 0
    ? `Tinggal ${timing.remaining.toLocaleString('id-ID')} kuota lagi.`
    : '';
  let timer: number | undefined;

  const set = (el: HTMLElement | null, text: string) => {
    if (el) {
      el.textContent = text;
      el.hidden = !text;
    }
  };

  const render = () => {
    if (!ends || Number.isNaN(ends.getTime())) {
      set(main, quota || 'Potongan hanya terpasang kalau kodenya dipakai sebelum lanjut ke pembayaran.');
      set(tick, '');
      set(note, quota ? 'Potongan hanya terpasang kalau kodenya dipakai sebelum lanjut ke pembayaran.' : '');
      if (icon) icon.hidden = true;
      return;
    }

    const left = ends.getTime() - Date.now();
    if (icon) icon.hidden = false;

    if (left <= 0) {
      window.clearInterval(timer);
      set(main, 'Voucher ini sudah berakhir.');
      set(tick, '');
      set(note, '');
      onExpire?.();
      return;
    }

    if (left < COUNTDOWN_FROM_MS) {
      set(main, 'Berakhir dalam');
      set(tick, clock(left));
      set(note, `Berlaku sampai ${dateLabel(ends)}. ${quota}`.trim());
    } else {
      set(main, `Berlaku sampai ${dateLabel(ends)}.`);
      set(tick, '');
      set(note, quota);
    }
  };

  render();
  box.hidden = false;
  if (ends && ends.getTime() - Date.now() > 0) timer = window.setInterval(render, 1000);

  return () => window.clearInterval(timer);
}
