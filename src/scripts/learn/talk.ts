import { api, apiStream, ApiError } from './api';
import { mountMotion } from '../motion/player.js';

type Lesson = { id: number; title: string };
type Ref = { id: number; author: string; removed?: boolean };
type Post = {
  id: number;
  author: string;
  team: boolean;
  mine: boolean;
  body: string;
  created_at: string;
  lesson?: Lesson;
  reply_count?: number;
  answered?: boolean;
  reply_to?: Ref;
  reported?: boolean;
};
type Page = { total: number; class_total: number; has_more: boolean; threads: Post[] };
type Turn = { id?: number; role: 'user' | 'assistant'; text: string; motion?: Record<string, unknown> | null };
type Room = { id: number; title: string | null; updated_at: string | null; message_count: number };

const el = <K extends keyof HTMLElementTagNameMap>(tag: K, className = '', text = ''): HTMLElementTagNameMap[K] => {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text) node.textContent = text;
  return node;
};

const problem = (e: unknown, fallback: string) =>
  e instanceof ApiError ? (e.status === 429 && !e.message.includes('Jatah') ? 'Terlalu sering. Tunggu satu menit, lalu coba lagi.' : e.message) : fallback;

const relative = new Intl.RelativeTimeFormat('id', { numeric: 'auto' });
const dateOnly = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });

function ago(iso: string): string {
  const seconds = (Date.parse(iso) - Date.now()) / 1000;
  const abs = Math.abs(seconds);
  if (abs < 60) return 'baru saja';
  if (abs < 3600) return relative.format(Math.round(seconds / 60), 'minute');
  if (abs < 86400) return relative.format(Math.round(seconds / 3600), 'hour');
  if (abs < 7 * 86400) return relative.format(Math.round(seconds / 86400), 'day');
  return dateOnly.format(new Date(iso));
}

/** A small, safe Markdown subset for AI answers: paragraphs, lists, bold, italic, code. */
export function markdown(source: string): string {
  const escape = (s: string) => s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]!);
  const inline = (s: string) =>
    escape(s)
      .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
      .replace(/(^|[^*])\*([^*\n]+)\*/g, '$1<em>$2</em>')
      .replace(/`([^`]+)`/g, '<code>$1</code>');

  const out: string[] = [];
  let list: 'ol' | 'ul' | null = null;
  let paragraph: string[] = [];
  const flushParagraph = () => {
    if (paragraph.length) out.push(`<p>${paragraph.join('<br>')}</p>`);
    paragraph = [];
  };
  const closeList = () => {
    if (list) out.push(`</${list}>`);
    list = null;
  };

  for (const raw of source.replace(/\r/g, '').split('\n')) {
    const line = raw.trim();
    const ordered = /^\d+[.)]\s+(.*)$/.exec(line);
    const bullet = /^[-*•]\s+(.*)$/.exec(line);
    const heading = /^#{1,6}\s+(.*)$/.exec(line);

    if (!line) {
      flushParagraph();
      closeList();
    } else if (ordered || bullet) {
      flushParagraph();
      const kind = ordered ? 'ol' : 'ul';
      if (list !== kind) {
        closeList();
        out.push(`<${kind}>`);
        list = kind;
      }
      out.push(`<li>${inline((ordered ?? bullet)![1])}</li>`);
    } else if (heading) {
      flushParagraph();
      closeList();
      out.push(`<p><strong>${inline(heading[1])}</strong></p>`);
    } else {
      closeList();
      paragraph.push(inline(line));
    }
  }
  flushParagraph();
  closeList();
  return out.join('');
}

export function mountTalk(root: HTMLElement, slug: string) {
  const $ = <T extends HTMLElement>(sel: string) => root.querySelector<T>(sel)!;
  const path = `/learn/courses/${encodeURIComponent(slug)}`;
  let lesson: Lesson | null = null;

  /* ---------- Tabs ---------- */
  const tabs = [...root.querySelectorAll<HTMLButtonElement>('[role="tab"]')];
  function select(tab: HTMLButtonElement, focus = false) {
    for (const t of tabs) {
      const on = t === tab;
      t.setAttribute('aria-selected', String(on));
      t.tabIndex = on ? 0 : -1;
      $(`[data-panel="${t.dataset.tab}"]`).hidden = !on;
    }
    if (focus) tab.focus();
    if (tab.dataset.tab === 'ai') startAi();
    else startDiscussion();
  }
  tabs.forEach((tab, i) => {
    tab.addEventListener('click', () => select(tab));
    tab.addEventListener('keydown', (e) => {
      const step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
      if (step) {
        e.preventDefault();
        select(tabs[(i + step + tabs.length) % tabs.length], true);
      }
    });
  });

  /* ---------- Discussion ---------- */
  const status = $('[data-discuss-status]');
  const list = $<HTMLOListElement>('[data-threads]');
  const more = $<HTMLButtonElement>('[data-more]');
  const count = $('[data-discuss-count]');
  const compose = $<HTMLFormElement>('[data-compose]');
  const composeOpen = $<HTMLButtonElement>('[data-compose-open]');
  const composeError = $('[data-compose-error]');
  const composeSubmit = $<HTMLButtonElement>('[data-compose-submit]');
  let scope: 'lesson' | 'all' = 'lesson';
  let offset = 0;
  let started = false;
  let loading = 0;

  function startDiscussion() {
    if (started) return;
    started = true;
    loadThreads(true);
  }

  async function loadThreads(reset: boolean) {
    const ticket = ++loading;
    if (reset) {
      offset = 0;
      status.textContent = 'Memuat diskusi.';
      status.hidden = false;
      list.hidden = true;
      more.hidden = true;
    }
    more.disabled = true;
    try {
      const query = new URLSearchParams({ offset: String(offset) });
      if (scope === 'lesson' && lesson) query.set('lesson', String(lesson.id));
      const page = await api<Page>(`${path}/discussions?${query}`);
      if (ticket !== loading) return;
      count.textContent = page.class_total ? `(${page.class_total})` : '';
      if (reset) list.replaceChildren();
      list.append(...page.threads.map(threadRow));
      offset += page.threads.length;
      list.hidden = list.childElementCount === 0;
      more.hidden = !page.has_more;
      renderEmpty(page);
    } catch (e) {
      if (ticket !== loading) return;
      status.textContent = problem(e, 'Diskusi tidak bisa dimuat. Coba lagi sebentar lagi.');
      status.hidden = false;
    } finally {
      more.disabled = false;
    }
  }

  function renderEmpty(page: Page) {
    if (list.childElementCount > 0) {
      status.hidden = true;
      return;
    }
    status.hidden = false;
    status.replaceChildren();
    if (scope === 'lesson' && page.class_total > 0) {
      const link = el('button', 'talk-link talk-link--strong', `lihat ${page.class_total} diskusi di semua video`);
      link.type = 'button';
      link.addEventListener('click', () => setScope('all'));
      status.append('Belum ada pertanyaan di video ini. Tanyakan yang belum jelas, atau ', link, '.');
    } else {
      status.textContent = scope === 'lesson' ? 'Belum ada pertanyaan di video ini. Tanyakan yang belum jelas dari videonya.' : 'Belum ada diskusi di kelas ini. Tanyakan yang belum jelas dari videonya.';
    }
  }

  function setScope(next: 'lesson' | 'all') {
    scope = next;
    root.querySelectorAll<HTMLInputElement>('input[name="talk-scope"]').forEach((r) => (r.checked = r.value === next));
    loadThreads(true);
  }
  root.querySelectorAll<HTMLInputElement>('input[name="talk-scope"]').forEach((r) =>
    r.addEventListener('change', () => r.checked && setScope(r.value as 'lesson' | 'all')),
  );
  more.addEventListener('click', () => loadThreads(false));

  function meta(post: Post, withLesson: boolean) {
    const row = el('p', 'talk-meta');
    row.append(el('strong', '', post.author));
    if (post.team) row.append(el('span', 'talk-team', 'Tim Pitcar'));
    const time = el('time', '', ago(post.created_at));
    time.dateTime = post.created_at;
    row.append(time);
    if (post.reply_to) row.append(el('span', '', post.reply_to.removed ? 'membalas pesan yang sudah dihapus' : `membalas ${post.reply_to.author}`));
    if (withLesson && post.lesson) row.append(el('span', '', post.lesson.title));
    if (post.answered) row.append(el('span', '', 'Dijawab tim'));
    return row;
  }

  function linkButton(text: string, onClick: (b: HTMLButtonElement) => void, strong = false) {
    const b = el('button', 'talk-link' + (strong ? ' talk-link--strong' : ''), text);
    b.type = 'button';
    b.addEventListener('click', () => onClick(b));
    return b;
  }

  /**
   * Report and delete ask for confirmation in place, not in a dialog. They
   * live in their own slot, so the reply toggle beside them stays put.
   */
  function moderation(post: Post, actions: HTMLElement, onRemoved: () => void) {
    const slot = el('span', 'contents');
    const note = (text: string) => el('span', 'inline-flex min-h-11 items-center text-sm text-muted', text);
    if (post.mine) {
      slot.append(
        linkButton('Hapus', () => confirmInline(slot, 'Hapus pesanmu? Ini tidak bisa dibatalkan.', 'Hapus', null, async () => {
          await api(`/learn/discussions/${post.id}/delete`, { method: 'POST' });
          onRemoved();
        })),
      );
    } else if (post.reported) {
      slot.append(note('Sudah kamu laporkan'));
    } else {
      slot.append(
        linkButton('Laporkan', () => confirmInline(slot, 'Laporkan pesan ini ke tim Pitcar?', 'Laporkan', 'Alasan (boleh dikosongkan)', async (reason) => {
          await api(`/learn/discussions/${post.id}/report`, { method: 'POST', body: { reason } });
          post.reported = true;
          slot.replaceChildren(note('Dilaporkan. Tim akan memeriksanya.'));
        })),
      );
    }
    actions.append(slot);
  }

  /** Returns a function that backs out of the confirmation. */
  function confirmInline(actions: HTMLElement, question: string, verb: string, reasonLabel: string | null, run: (reason: string) => Promise<void>, onCancel?: () => void) {
    const saved = [...actions.childNodes];
    const trigger = document.activeElement instanceof HTMLElement && actions.contains(document.activeElement) ? document.activeElement : null;
    const box = el('form', 'talk-inline talk-inline--row');
    box.noValidate = true;
    box.append(el('p', 'text-sm font-semibold', question));
    let reason: HTMLInputElement | null = null;
    if (reasonLabel) {
      const id = `talk-reason-${Math.random().toString(36).slice(2)}`;
      const label = el('label', 'mt-2 block text-sm text-muted', reasonLabel);
      label.htmlFor = id;
      reason = el('input', 'learn-input mt-1');
      reason.id = id;
      reason.maxLength = 300;
      box.append(label, reason);
    }
    const error = el('p', 'learn-error mt-2');
    error.setAttribute('role', 'alert');
    error.hidden = true;
    const row = el('div', 'mt-3 flex flex-wrap gap-3');
    const go = el('button', 'btn btn-primary', verb);
    go.type = 'submit';
    const cancel = el('button', 'btn btn-ghost', 'Batal');
    cancel.type = 'button';
    row.append(go, cancel);
    box.append(error, row);
    actions.replaceChildren(box);
    (reason ?? go).focus();

    const back = () => {
      actions.replaceChildren(...saved);
      trigger?.focus();
      onCancel?.();
    };
    cancel.addEventListener('click', back);
    box.addEventListener('keydown', (e) => {
      if (e.key !== 'Escape') return;
      e.preventDefault();
      e.stopPropagation();
      back();
    });
    box.addEventListener('submit', async (e) => {
      e.preventDefault();
      go.disabled = true;
      error.hidden = true;
      try {
        await run(reason?.value.trim() ?? '');
      } catch (err) {
        error.textContent = problem(err, 'Belum berhasil. Coba lagi.');
        error.hidden = false;
        go.disabled = false;
      }
    });
    return back;
  }

  function threadRow(post: Post): HTMLLIElement {
    const li = el('li', 'talk-thread');
    const article = el('article');
    article.setAttribute('aria-label', `Pertanyaan dari ${post.author}`);
    const body = el('p', 'talk-body', post.body);
    const actions = el('div', 'talk-actions');
    const replies = el('div');
    let open = false;

    const toggleLabel = () => (open ? 'Tutup balasan' : post.reply_count ? `${post.reply_count} balasan` : 'Balas');
    const toggle = linkButton(toggleLabel(), async () => {
      open = !open;
      toggle.setAttribute('aria-expanded', String(open));
      toggle.textContent = toggleLabel();
      if (!open) return replies.replaceChildren();
      replies.replaceChildren(el('p', 'mt-3 text-sm text-muted', 'Memuat balasan.'));
      try {
        const data = await api<{ thread: Post; replies: Post[] }>(`/learn/discussions/${post.id}`);
        renderReplies(post, data.replies, replies, () => {
          post.reply_count = replies.querySelectorAll('.talk-reply').length;
        });
      } catch (e) {
        replies.replaceChildren(el('p', 'learn-error mt-3', problem(e, 'Balasan tidak bisa dimuat.')));
      }
    }, true);
    toggle.setAttribute('aria-expanded', 'false');
    actions.append(toggle);
    moderation(post, actions, () => li.remove());

    article.append(meta(post, scope === 'all'), body, actions, replies);
    li.append(article);
    return li;
  }

  function replyRow(post: Post, onReply: (p: Post) => void, onRemoved: () => void): HTMLLIElement {
    const li = el('li', 'talk-reply');
    const actions = el('div', 'talk-actions');
    actions.append(linkButton('Balas', () => onReply(post)));
    moderation(post, actions, () => {
      li.remove();
      onRemoved();
    });
    li.append(meta(post, false), el('p', 'talk-body', post.body), actions);
    return li;
  }

  function renderReplies(thread: Post, posts: Post[], into: HTMLElement, changed: () => void) {
    const ol = el('ol', 'talk-replies');
    const form = el('form', 'talk-inline');
    form.noValidate = true;
    const id = `talk-reply-${thread.id}`;
    const label = el('label', 'text-sm font-semibold', 'Balasanmu');
    label.htmlFor = id;
    const target = el('p', 'text-sm text-muted');
    target.hidden = true;
    const textarea = el('textarea', 'learn-input mt-1.5');
    textarea.id = id;
    textarea.maxLength = 2000;
    textarea.rows = 3;
    const error = el('p', 'learn-error mt-2');
    error.setAttribute('role', 'alert');
    error.hidden = true;
    const send = el('button', 'btn btn-primary mt-3', 'Kirim balasan');
    send.type = 'submit';
    form.append(label, target, textarea, error, send);
    let replyTo: Post | null = null;

    const aim = (p: Post | null) => {
      replyTo = p;
      target.replaceChildren();
      target.hidden = !p;
      if (p) {
        target.append(`Membalas ${p.author} `, linkButton('Batal', () => aim(null)));
        textarea.focus();
      }
    };
    const add = (p: Post) => ol.append(replyRow(p, aim, changed));
    posts.forEach(add);
    ol.hidden = posts.length === 0;

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const body = textarea.value.trim();
      if (body.length < 2) {
        error.textContent = 'Tulis balasanmu dulu.';
        error.hidden = false;
        return textarea.focus();
      }
      error.hidden = true;
      send.disabled = true;
      send.textContent = 'Mengirim';
      try {
        const res = await api<{ reply: Post }>(`/learn/discussions/${thread.id}/replies`, { method: 'POST', body: { body, reply_to_id: replyTo?.id ?? null } });
        add(res.reply);
        ol.hidden = false;
        textarea.value = '';
        aim(null);
        changed();
      } catch (err) {
        error.textContent = problem(err, 'Balasan belum terkirim. Coba lagi.');
        error.hidden = false;
      } finally {
        send.disabled = false;
        send.textContent = 'Kirim balasan';
      }
    });
    textarea.addEventListener('input', () => (error.hidden = true));

    into.replaceChildren(ol, form);
  }

  composeOpen.addEventListener('click', () => {
    compose.hidden = false;
    composeOpen.hidden = true;
    compose.querySelector<HTMLTextAreaElement>('textarea')!.focus();
  });
  $('[data-compose-cancel]').addEventListener('click', () => {
    compose.hidden = true;
    composeOpen.hidden = false;
    composeError.hidden = true;
    composeOpen.focus();
  });
  compose.addEventListener('input', () => (composeError.hidden = true));
  compose.addEventListener('submit', async (e) => {
    e.preventDefault();
    const textarea = compose.querySelector<HTMLTextAreaElement>('textarea')!;
    const body = textarea.value.trim();
    if (body.length < 3) {
      composeError.textContent = 'Tulis pertanyaanmu dulu.';
      composeError.hidden = false;
      return textarea.focus();
    }
    const aboutLesson = compose.querySelector<HTMLInputElement>('[name="about_lesson"]')!.checked && lesson;
    composeSubmit.disabled = true;
    composeSubmit.textContent = 'Mengirim';
    try {
      await api<{ thread: Post }>(`${path}/discussions`, { method: 'POST', body: { body, lesson_id: aboutLesson ? lesson!.id : null } });
      textarea.value = '';
      compose.hidden = true;
      composeOpen.hidden = false;
      if (scope === 'lesson' && !aboutLesson) setScope('all');
      else await loadThreads(true);
      list.querySelector<HTMLElement>('.talk-thread')?.setAttribute('tabindex', '-1');
      list.querySelector<HTMLElement>('.talk-thread')?.focus();
    } catch (err) {
      composeError.textContent = problem(err, 'Pertanyaan belum terkirim. Coba lagi.');
      composeError.hidden = false;
    } finally {
      composeSubmit.disabled = false;
      composeSubmit.textContent = 'Kirim';
    }
  });

  /* ---------- AI Pitcar Academy ---------- */
  const log = $<HTMLOListElement>('[data-ai-log]');
  const aiForm = $<HTMLFormElement>('[data-ai-form]');
  const aiInput = aiForm.querySelector<HTMLTextAreaElement>('textarea')!;
  const aiSubmit = $<HTMLButtonElement>('[data-ai-submit]');
  const aiError = $('[data-ai-error]');
  const aiLeft = $('[data-ai-left]');
  const suggest = $('[data-ai-suggest]');
  const intro = $('[data-ai-intro]');
  const layoutBox = $('[data-ai-layout]');
  const bar = $('[data-ai-bar]');
  const side = $('[data-rooms-side]');
  const rooms = $('[data-rooms]');
  const sheet = $<HTMLDialogElement>('[data-rooms-sheet]');
  const sheetOpen = $<HTMLButtonElement>('[data-rooms-open]');
  const sheetClose = $<HTMLButtonElement>('[data-rooms-close]');
  const roomsCount = $('[data-rooms-count]');
  const roomsStatus = $('[data-rooms-status]');
  const roomsRetry = $<HTMLButtonElement>('[data-rooms-retry]');
  const roomsList = $<HTMLUListElement>('[data-rooms-list]');
  const roomTitle = $('[data-room-title]');
  const roomStatus = $('[data-room-status]');
  const roomStatusText = $('[data-room-status-text]');
  const roomRetry = $<HTMLButtonElement>('[data-room-retry]');
  const newButtons = [...root.querySelectorAll<HTMLButtonElement>('[data-ai-new]')];
  const aiPath = `${path}/ai`;
  let aiStarted = false;
  let aiEnabled = true;
  let asking = false;

  // The chat on screen. null is a new chat that exists only once its first question is sent.
  let current: number | null = null;
  let currentTitle: string | null = null;
  let roomList: Room[] = [];
  let roomsReady = false;
  let opening = 0;
  let editing: (() => void) | null = null;

  const roomName = (title: string | null) => title || 'Chat tanpa judul';

  async function startAi() {
    if (aiStarted) return;
    aiStarted = true;
    aiLeft.textContent = 'Memuat.';
    loadRooms();
    try {
      const data = await api<{ enabled: boolean; limit: number; remaining: number; motion_limit?: number; motion_remaining?: number; conversation_id: number | null; title: string | null; messages: Turn[] }>(aiPath);
      aiEnabled = data.enabled;
      motionLimit = data.motion_limit ?? 0;
      motionLeft = data.motion_remaining ?? 0;
      // The chat used last opens again; an empty one is just a new chat.
      if (data.messages.length && current === null && opening === 0) {
        current = data.conversation_id;
        currentTitle = data.title;
        showTurns(data.messages);
        renderRooms();
      }
      setLeft(data.remaining, data.limit);
      if (!aiEnabled) {
        // Not switched on yet is a state, not an error: say so plainly and drop the form.
        intro.textContent = 'AI Pitcar Academy belum aktif di kelas ini. Sementara itu, tanyakan hal yang belum jelas di Diskusi kelas.';
        aiForm.hidden = true;
      }
    } catch (e) {
      aiStarted = false;
      aiLeft.textContent = '';
      showAiError(problem(e, 'AI Pitcar Academy tidak bisa dimuat. Coba lagi sebentar lagi.'));
    }
    setRoomTitle();
    renderSuggestions();
    lockAi(false);
  }

  let limit = 0;
  let remaining = 0;
  let motionLimit = 0;
  let motionLeft = 0;
  function setLeft(left: number, max = limit) {
    remaining = left;
    limit = max;
    aiLeft.textContent = left > 0 ? `Sisa ${left} dari ${max} pertanyaan hari ini` : `Jatah ${max} pertanyaan hari ini sudah habis. Bisa bertanya lagi besok.`;
  }

  function showAiError(message: string) {
    aiError.textContent = message;
    aiError.hidden = false;
  }

  function lockAi(on: boolean) {
    asking = on;
    const off = on || !aiEnabled || remaining <= 0;
    aiSubmit.disabled = off;
    aiInput.disabled = !aiEnabled;
    aiSubmit.textContent = on ? 'Menjawab' : 'Tanya';
    suggest.querySelectorAll<HTMLButtonElement>('button').forEach((b) => (b.disabled = off));
    // Another chat cannot open while an answer is still being written into this one.
    newButtons.forEach((b) => (b.disabled = on));
    roomsList.querySelectorAll<HTMLButtonElement>('button').forEach((b) => (b.disabled = on));
  }

  function renderSuggestions() {
    const empty = log.childElementCount === 0 && roomStatus.hidden;
    suggest.hidden = !empty || !aiEnabled;
    intro.hidden = !empty && aiEnabled;
    if (!empty) return;
    // The AI is told which video is open, so the suggestions can just say "video ini".
    suggest.replaceChildren(
      ...[
        'Jelaskan ulang video ini dengan bahasa yang lebih sederhana.',
        'Apa kesalahan yang sering terjadi saat mengerjakan materi video ini?',
        'Buatkan 5 pertanyaan latihan dari video ini.',
        'Jelaskan langkah kerja di video ini satu per satu, lalu buat motionnya.',
      ].map((text) => {
        const b = el('button', 'talk-suggest', text);
        b.type = 'button';
        b.addEventListener('click', () => ask(text));
        return b;
      }),
    );
  }

  function turn(role: 'user' | 'assistant', text: string, id?: number, motion?: Turn['motion']) {
    const li = el('li', 'talk-turn');
    li.append(el('p', 'talk-who', role === 'user' ? 'Kamu' : 'AI Pitcar Academy'));
    if (role === 'user') li.append(el('p', 'talk-question', text));
    else {
      const answer = el('div', 'talk-answer');
      answer.innerHTML = markdown(text);
      li.append(answer);
      if (id) attachMotion(li, id, motion ?? null);
    }
    return li;
  }

  /* Motion: a short animation of one answer, made on request and drawn in the page. */

  function attachMotion(li: HTMLLIElement, id: number, motion: Turn['motion']) {
    const box = el('div', 'talk-motion');
    li.append(box);
    if (motion) {
      mountMotion(box, motion);
      return;
    }
    if (motionLimit <= 0) return;
    const button = el('button', 'talk-motion-ask', 'Lihat sebagai motion');
    button.type = 'button';
    const note = el('p', 'talk-motion-note');
    note.hidden = true;
    button.addEventListener('click', async () => {
      if (motionLeft <= 0) {
        note.textContent = `Jatah ${motionLimit} motion hari ini sudah habis. Bisa membuat lagi besok.`;
        note.hidden = false;
        return;
      }
      button.disabled = true;
      button.setAttribute('aria-busy', 'true');
      button.textContent = 'Membuat motion. Biasanya 10 sampai 30 detik.';
      note.hidden = true;
      try {
        const res = await api<{ motion: Record<string, unknown>; motion_remaining: number }>(`${aiPath}/messages/${id}/motion`, { method: 'POST' });
        motionLeft = res.motion_remaining;
        box.replaceChildren();
        mountMotion(box, res.motion);
      } catch (e) {
        note.textContent = problem(e, 'Motion gagal dibuat. Coba lagi sebentar lagi.');
        note.hidden = false;
        button.disabled = false;
        button.removeAttribute('aria-busy');
        button.textContent = 'Lihat sebagai motion';
      }
    });
    box.append(button, note);
  }

  function showTurns(turns: Turn[]) {
    log.replaceChildren(...turns.map((m) => turn(m.role, m.text, m.id, m.motion)));
    log.hidden = turns.length === 0;
  }

  function setRoomTitle() {
    roomTitle.textContent = current === null ? 'Chat baru' : roomName(currentTitle);
  }

  function setRoomStatus(text: string, retry: (() => void) | null = null) {
    roomStatus.hidden = !text;
    roomStatusText.textContent = text;
    roomRetry.hidden = !retry;
    roomRetry.onclick = retry;
  }

  /* Chat list */

  async function loadRooms() {
    roomsReady = false;
    roomsStatus.textContent = 'Memuat riwayat chat.';
    roomsStatus.hidden = false;
    roomsRetry.hidden = true;
    roomsList.hidden = true;
    try {
      const data = await api<{ conversations: Room[] }>(`${aiPath}/conversations`);
      roomList = data.conversations;
      roomsReady = true;
      renderRooms();
    } catch (e) {
      roomsStatus.textContent = problem(e, 'Riwayat chat tidak bisa dimuat.');
      roomsRetry.hidden = false;
    }
  }
  roomsRetry.addEventListener('click', () => loadRooms());

  function renderRooms(note = '') {
    roomsCount.textContent = roomList.length ? `(${roomList.length})` : '';
    if (!roomsReady) return;
    const hadFocus = roomsList.contains(document.activeElement);
    editing = null;
    roomsList.replaceChildren(...roomList.map(roomItem));
    roomsList.hidden = roomList.length === 0;
    roomsStatus.textContent = note || (roomList.length ? '' : 'Belum ada chat. Tulis pertanyaan pertamamu di bawah.');
    roomsStatus.hidden = !roomsStatus.textContent;
    if (asking) lockAi(true);
    if (hadFocus) activeButton()?.focus();
  }

  const activeButton = () => roomsList.querySelector<HTMLButtonElement>('[aria-current="true"]');

  function roomItem(room: Room): HTMLLIElement {
    const li = el('li', 'talk-room-item');
    const active = room.id === current;
    const open = el('button', 'talk-room-open');
    open.type = 'button';
    open.append(el('span', 'talk-room-name', roomName(room.title)));
    if (room.updated_at) {
      const time = el('time', 'talk-room-date', ago(room.updated_at));
      time.dateTime = room.updated_at;
      open.append(time);
    }
    open.addEventListener('click', () => openRoom(room.id));
    li.append(open);

    if (active) {
      li.dataset.active = '';
      open.setAttribute('aria-current', 'true');
      const actions = el('div', 'talk-actions');
      const rename = linkButton('Ubah nama', () => renameRoom(li, room, rename));
      rename.setAttribute('aria-label', `Ubah nama chat ${roomName(room.title)}`);
      const slot = el('span', 'contents');
      const remove = linkButton('Hapus', () => {
        const back = confirmInline(slot, 'Hapus chat ini? Isinya hilang dari riwayat. Jatah pertanyaan hari ini tidak kembali.', 'Hapus', null, async () => {
          await api(`${aiPath}/conversations/${room.id}`, { method: 'DELETE' });
          dropRoom(room.id, 'Chat dihapus.');
        }, () => (editing = null));
        editing = back;
      });
      remove.setAttribute('aria-label', `Hapus chat ${roomName(room.title)}`);
      slot.append(remove);
      actions.append(rename, slot);
      li.append(actions);
    }
    return li;
  }

  function renameRoom(li: HTMLLIElement, room: Room, trigger: HTMLButtonElement) {
    const saved = [...li.childNodes];
    const form = el('form', 'talk-inline');
    form.noValidate = true;
    const id = `talk-room-name-${room.id}`;
    const label = el('label', 'text-sm font-semibold', 'Nama chat');
    label.htmlFor = id;
    const input = el('input', 'learn-input mt-1.5');
    input.id = id;
    input.maxLength = 80;
    input.value = room.title ?? '';
    input.autocomplete = 'off';
    const error = el('p', 'learn-error mt-2');
    error.setAttribute('role', 'alert');
    error.hidden = true;
    const row = el('div', 'mt-3 flex flex-wrap gap-3');
    const save = el('button', 'btn btn-primary', 'Simpan');
    save.type = 'submit';
    const cancel = el('button', 'btn btn-ghost', 'Batal');
    cancel.type = 'button';
    row.append(save, cancel);
    form.append(label, input, error, row);
    li.replaceChildren(form);
    input.focus();
    input.select();

    const close = () => {
      editing = null;
      li.replaceChildren(...saved);
      trigger.focus();
    };
    editing = close;
    cancel.addEventListener('click', close);
    form.addEventListener('keydown', (e) => {
      if (e.key !== 'Escape') return;
      // Escape ends the edit only; the sheet around it stays open.
      e.preventDefault();
      e.stopPropagation();
      close();
    });
    input.addEventListener('input', () => (error.hidden = true));
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const title = input.value.trim();
      if (!title) {
        error.textContent = 'Tulis nama chatnya dulu.';
        error.hidden = false;
        return input.focus();
      }
      save.disabled = true;
      try {
        const res = await api<{ conversation: Room }>(`${aiPath}/conversations/${room.id}`, { method: 'PATCH', body: { title } });
        room.title = res.conversation.title;
        if (room.id === current) {
          currentTitle = room.title;
          setRoomTitle();
        }
        editing = null;
        renderRooms();
        roomsList.querySelector<HTMLButtonElement>('[aria-current="true"] ~ .talk-actions button')?.focus();
      } catch (err) {
        error.textContent = problem(err, 'Nama belum tersimpan. Coba lagi.');
        error.hidden = false;
        save.disabled = false;
      }
    });
  }

  /** Takes a chat off the list; if it was open, the screen becomes a new chat. */
  function dropRoom(id: number, note: string) {
    roomList = roomList.filter((r) => r.id !== id);
    if (current === id) clearRoom();
    renderRooms(note);
    newButtons.find((b) => !b.closest('[hidden]') && b.offsetParent !== null)?.focus();
  }

  function clearRoom() {
    current = null;
    currentTitle = null;
    opening++;
    log.replaceChildren();
    log.hidden = true;
    aiError.hidden = true;
    setRoomStatus('');
    setRoomTitle();
    renderSuggestions();
  }

  function newChat() {
    if (asking) return;
    clearRoom();
    renderRooms();
    closeSheet(false);
    if (aiEnabled) aiInput.focus();
    else roomTitle.focus();
  }
  newButtons.forEach((b) => b.addEventListener('click', newChat));

  async function openRoom(id: number, force = false) {
    if (asking) return;
    const fromSheet = sheet.open;
    closeSheet(false);
    if (id === current && !force) {
      if (fromSheet) roomTitle.focus();
      return;
    }
    const room = roomList.find((r) => r.id === id);
    current = id;
    currentTitle = room?.title ?? null;
    aiError.hidden = true;
    setRoomTitle();
    renderRooms();
    log.replaceChildren();
    log.hidden = true;
    setRoomStatus('Memuat chat.');
    renderSuggestions();
    if (fromSheet) roomTitle.focus();

    const ticket = ++opening;
    try {
      const data = await api<Room & { messages: Turn[] }>(`${aiPath}/conversations/${id}`);
      if (ticket !== opening) return;
      currentTitle = data.title;
      setRoomStatus('');
      showTurns(data.messages);
      setRoomTitle();
    } catch (e) {
      if (ticket !== opening) return;
      if (e instanceof ApiError && e.status === 404) {
        dropRoom(id, 'Chat itu sudah tidak ada.');
        return;
      }
      setRoomStatus(problem(e, 'Chat ini tidak bisa dimuat.'), () => openRoom(id, true));
    }
    renderSuggestions();
  }

  /** Puts a chat that just got an answer at the top of the list. */
  function bumpRoom(room: Room) {
    roomList = [room, ...roomList.filter((r) => r.id !== room.id)];
    renderRooms();
  }

  /* Sheet (narrow panel) or column (wide panel) */

  let wide: boolean | null = null;
  let returnFocus = true;

  function placeRooms() {
    // Hidden panels measure 0 and keep their layout until they are shown.
    if (layoutBox.clientWidth === 0) return;
    const next = layoutBox.clientWidth >= 672;
    if (next === wide) return;
    wide = next;
    if (wide && sheet.open) closeSheet(false);
    (wide ? side : sheet).append(rooms);
    layoutBox.toggleAttribute('data-wide', wide);
    side.hidden = !wide;
    bar.hidden = wide;
    sheetClose.hidden = wide;
  }
  if ('ResizeObserver' in window) new ResizeObserver(placeRooms).observe(layoutBox);
  else addEventListener('resize', placeRooms);

  function closeSheet(focusTrigger = true) {
    if (!sheet.open) return;
    returnFocus = focusTrigger;
    sheet.close();
  }

  sheetOpen.addEventListener('click', () => {
    placeRooms();
    if (wide) return;
    returnFocus = true;
    sheet.showModal();
    document.documentElement.style.overflow = 'hidden';
    (activeButton() ?? newButtons.find((b) => sheet.contains(b)))?.focus();
  });
  sheetClose.addEventListener('click', () => closeSheet());
  sheet.addEventListener('close', () => {
    document.documentElement.style.overflow = '';
    editing?.();
    if (returnFocus) sheetOpen.focus();
    returnFocus = true;
  });
  sheet.addEventListener('cancel', (e) => {
    // Escape inside a rename closes the rename, not the sheet.
    if (editing) {
      e.preventDefault();
      editing();
    }
  });
  // A tap on the dimmed page beside the sheet closes it.
  sheet.addEventListener('click', (e) => {
    if (e.target !== sheet) return;
    const box = sheet.getBoundingClientRect();
    if (e.clientX > box.right || e.clientX < box.left || e.clientY < box.top || e.clientY > box.bottom) closeSheet();
  });

  /* Asking */

  async function ask(question: string) {
    if (asking || !aiEnabled) return;
    aiError.hidden = true;
    lockAi(true);

    // A new chat is made on the server only when its first question is sent.
    if (current === null) {
      try {
        const res = await api<{ conversation: Room }>(`${aiPath}/conversations`, { method: 'POST' });
        current = res.conversation.id;
        currentTitle = res.conversation.title;
      } catch (e) {
        showAiError(problem(e, 'Chat baru belum bisa dibuat. Coba lagi.'));
        lockAi(false);
        return;
      }
    }
    const askedInto = current;

    log.hidden = false;
    suggest.hidden = true;
    intro.hidden = true;
    log.append(turn('user', question));
    const reply = turn('assistant', '');
    const answer = reply.querySelector<HTMLElement>('.talk-answer')!;
    answer.classList.add('talk-caret');
    answer.setAttribute('aria-busy', 'true');
    log.append(reply);
    aiInput.value = '';

    let text = '';
    let frame = 0;
    const paint = () => {
      frame = 0;
      answer.innerHTML = markdown(text);
    };
    let failed: string | null = null;
    let gone = false;
    let room: Room | null = null;
    let answerId = 0;

    try {
      await apiStream(aiPath, { question, lesson_id: lesson?.id ?? null, conversation_id: askedInto }, (event, data) => {
        if (event === 'delta') {
          text += data.text;
          if (!frame) frame = requestAnimationFrame(paint);
        } else if (event === 'done') {
          text = data.text;
          answerId = data.id ?? 0;
          setLeft(data.remaining);
          room = data.conversation ?? null;
        } else if (event === 'error') {
          failed = data.message;
        }
      });
    } catch (e) {
      gone = e instanceof ApiError && e.status === 404;
      failed = gone ? 'Chat ini sudah dihapus. Kirim lagi pertanyaanmu untuk memulai chat baru.' : problem(e, 'AI Pitcar Academy sedang tidak bisa menjawab. Coba lagi sebentar lagi.');
    }

    if (frame) cancelAnimationFrame(frame);
    answer.classList.remove('talk-caret');
    answer.removeAttribute('aria-busy');
    if (failed && !text) {
      reply.remove();
      log.lastElementChild?.remove();
      log.hidden = log.childElementCount === 0;
      aiInput.value = question;
      if (gone) {
        roomList = roomList.filter((r) => r.id !== askedInto);
        clearRoom();
        renderRooms();
      }
      showAiError(failed);
      if (log.hidden) renderSuggestions();
    } else {
      paint();
      if (answerId) attachMotion(reply, answerId, null);
      if (room) {
        const saved: Room = room;
        if (saved.id !== askedInto) {
          // The chat was full, so the server carried on in a new one: show only what belongs to it.
          while (log.childElementCount > 2) log.firstElementChild!.remove();
          setRoomStatus('Chat sebelumnya sudah penuh, jadi pertanyaan ini masuk ke chat baru.');
        }
        current = saved.id;
        currentTitle = saved.title;
        setRoomTitle();
        bumpRoom(saved);
      }
    }
    lockAi(false);
  }

  aiForm.addEventListener('submit', (e) => {
    e.preventDefault();
    const question = aiInput.value.trim();
    if (question.length < 3) {
      showAiError('Tulis pertanyaanmu dulu.');
      return aiInput.focus();
    }
    ask(question);
  });
  aiInput.addEventListener('input', () => (aiError.hidden = true));
  aiInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) aiForm.requestSubmit();
  });

  /* ---------- Wiring ---------- */
  // The discussion loads when the section comes near, not with the video.
  if ('IntersectionObserver' in window) {
    const seen = new IntersectionObserver((entries) => {
      if (entries.some((e) => e.isIntersecting)) {
        seen.disconnect();
        if ($('[data-panel="discuss"]').hidden === false) startDiscussion();
      }
    }, { rootMargin: '300px 0px' });
    seen.observe(root);
  } else startDiscussion();

  return {
    setLesson(next: Lesson) {
      const changed = lesson?.id !== next.id;
      lesson = next;
      $('[data-compose-lesson]').textContent = next.title;
      if (changed && started && scope === 'lesson') loadThreads(true);
      if (aiStarted && log.childElementCount === 0) renderSuggestions();
    },
  };
}
