/**
 * Behaviour for the ad landing pages (src/components/closing/BuyShell.astro):
 * funnel events, ad attribution and a voucher code carried into every
 * checkout link, the voucher line in the price block, and the phone buy bar.
 */

import { mountUrgency, type VoucherTiming } from '../lib/voucherUrgency';

type Voucher = { code: string; text: string; timing: VoucherTiming };

const root = document.querySelector<HTMLElement>('[data-closing]');

if (root) {
  const { slug = '', api = '', itemId = '', itemName = '', intent = 'begin_checkout' } = root.dataset;
  const price = Number(root.dataset.price) || 0;
  const item = { item_id: itemId, item_name: itemName, price, quantity: 1 };
  const commerce = { currency: 'IDR', value: price, items: [item] };
  const rupiah = (n: number) => 'Rp' + Math.round(n).toLocaleString('id-ID');

  // Module scripts run in order with the analytics module, but it may still be
  // defining trackFunnelEvent; DOMContentLoaded comes after every module.
  const whenReady = (fn: () => void) =>
    document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', fn) : fn();
  whenReady(() => window.trackFunnelEvent?.('view_item', commerce));

  // ---- voucher ----
  let voucher: Voucher | null = null;
  const fromUrl = new URLSearchParams(window.location.search).get('voucher')?.trim().toUpperCase() || '';

  function showVoucher(v: Voucher) {
    voucher = v;
    const box = document.querySelector<HTMLElement>('[data-cl-voucher]');
    const text = document.querySelector<HTMLElement>('[data-cl-voucher-text]');
    if (!box || !text) return;
    text.replaceChildren();
    const code = document.createElement('strong');
    code.className = 'font-semibold text-accent';
    code.textContent = v.code;
    text.append('Voucher ', code, `: ${v.text}. Tekan "Pakai" di halaman checkout untuk memasangnya.`);
    box.hidden = false;
    const urgency = document.querySelector<HTMLElement>('[data-cl-urgency]');
    if (urgency) {
      mountUrgency(urgency, v.timing, () => {
        // Expired while the page was open: drop the line and stop carrying the code.
        voucher = null;
        box.hidden = true;
      });
    }
  }

  type Featured = { code: string; label?: string; type: 'fixed' | 'percent'; amount: number; max_discount?: number | null; ends_at?: string | null; remaining?: number | null };

  function describe(v: Featured): string {
    if (v.type === 'percent') {
      const cap = v.max_discount ? `, maksimal ${rupiah(v.max_discount)}` : '';
      return `potongan ${v.amount}%${cap}`;
    }
    return `potongan ${rupiah(v.amount)}`;
  }

  async function loadVoucher() {
    try {
      if (fromUrl) {
        // A code from a link (a follow-up message, an ad) is checked first, so
        // the page never promises a discount the checkout will refuse.
        const res = await fetch(`${api}/api/checkout/voucher`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          body: JSON.stringify({ code: fromUrl, course: slug }),
        });
        if (res.ok) {
          const data = (await res.json()) as { code: string; discount: number; total: number; ends_at?: string | null; remaining?: number | null };
          showVoucher({ code: data.code, text: `potongan ${rupiah(data.discount)}, jadi ${rupiah(data.total)}`, timing: data });
          return;
        }
      }
      const res = await fetch(`${api}/api/checkout/courses/${encodeURIComponent(slug)}`, { headers: { Accept: 'application/json' } });
      if (!res.ok) return;
      const data = (await res.json()) as { featured_voucher?: Featured | null };
      const featured = data.featured_voucher;
      if (featured && typeof featured.code === 'string' && typeof featured.amount === 'number') {
        showVoucher({ code: featured.code, text: describe(featured), timing: featured });
      }
    } catch {
      // No voucher line is better than a wrong one; the checkout still validates codes.
    }
  }
  loadVoucher();

  // ---- checkout links ----
  // The checkout reads these off its own URL, so carrying them keeps the ad source on the order.
  const attributionParams = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'ttclid', 'fbclid'];

  document.addEventListener('click', (event) => {
    const link = (event.target as Element | null)?.closest<HTMLAnchorElement>('a[data-checkout]');
    if (!link) return;
    const to = new URL(link.href);
    const toCheckout = to.hostname === window.location.hostname && to.pathname.startsWith('/checkout');
    if (toCheckout) {
      const from = new URLSearchParams(window.location.search);
      for (const key of attributionParams) {
        if (from.has(key) && !to.searchParams.has(key)) to.searchParams.set(key, from.get(key)!);
      }
      if (voucher && !to.searchParams.has('voucher')) to.searchParams.set('voucher', voucher.code);
      link.href = to.toString();
    }

    const source = link.dataset.sourceCta || 'unknown';
    window.trackFunnelEvent?.(intent, { ...commerce, source_cta: source });
    const pixelEvent = intent === 'add_to_cart' ? 'AddToCart' : 'InitiateCheckout';
    window.fbq?.('track', pixelEvent, { value: price, currency: 'IDR', content_name: itemName, content_ids: [itemId], content_type: 'product' });
    // The checkout sends InitiateCheckout itself unless told this click already did.
    if (toCheckout && intent === 'begin_checkout') {
      try {
        sessionStorage.setItem('pitcar_checkout_initiated', to.searchParams.get('kelas') || '');
      } catch {
        /* storage blocked */
      }
    }
  });

  // ---- phone buy bar ----
  // Shown once the visitor has scrolled past the hero and no other buy button
  // is on screen, so it never sits on top of the button it repeats.
  const bar = document.querySelector<HTMLElement>('[data-cl-sticky]');
  if (bar && 'IntersectionObserver' in window) {
    const watched = [...document.querySelectorAll<HTMLElement>('a[data-checkout]')].filter(
      (a) => !bar.contains(a) && !a.hasAttribute('data-floating-consultation'),
    );
    const visible = new Map<Element, boolean>();
    const update = () => {
      const show = window.scrollY > 240 && ![...visible.values()].some(Boolean);
      bar.toggleAttribute('data-shown', show);
      bar.toggleAttribute('inert', !show);
      bar.setAttribute('aria-hidden', String(!show));
    };
    const observer = new IntersectionObserver((entries) => {
      entries.forEach((entry) => visible.set(entry.target, entry.isIntersecting));
      update();
    });
    watched.forEach((a) => observer.observe(a));
    window.addEventListener('scroll', update, { passive: true });
  }
}
