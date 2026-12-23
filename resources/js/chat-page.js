/**
 * The Chat page (livewire/chat/chat-page; docs/design/staff-chat-plan.md
 * 6, 8.1, 10.1): the chat list and the open chat, kept up to date by
 * polling GET /chat/poll - every 3 seconds while the tab is in front, every
 * 15 behind another tab. The live server has no WebSocket (plan 8).
 *
 * Actions go to the Livewire component ($wire.send, $wire.markRead, ...),
 * which calls ChatService and hands back plain data; nothing here decides a
 * rule. Sending shows the message at once with a clock, then the tick when
 * the server has it; the uuid made here for the send means a retry never
 * saves it twice.
 *
 * Ticks (plan 6.1): the server says, per chat, how far every other person
 * has received (`delivered`) and read (`read`). One grey tick: saved. Two
 * grey: received. Two brand-coloured (theme dark brown): read. In a group "every other person" is
 * everybody in it now, so coloured means all of them have read it (plan 6.2).
 *
 * Groups (plan 7): changes are made in the Group info drawer (Livewire);
 * each one is a grey line (`system` message) that arrives by the poll like
 * any message. Files (plan 9): the attach button sends up to 10 files in one
 * multipart POST (ChatController::sendFiles), each its own message, with a
 * progress bar while it goes up.
 */
const FRONT_MS = 3000;
const BEHIND_MS = 15000;
const TYPING_EVERY_MS = 3000;
const NEAR_BOTTOM_PX = 80;

const ICONS = {
    pending:
        '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5 text-ink-muted"><circle cx="8" cy="8" r="6"/><path d="M8 4.5V8l2.5 1.5"/></svg>',
    sent: '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-4 text-ink-muted"><path d="m3 8.5 3 3L13 4.5"/></svg>',
    delivered:
        '<svg viewBox="0 0 20 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-5 text-ink-muted"><path d="m1.5 8.5 3 3L11.5 4.5"/><path d="m8 11.5 7-7"/><path d="m6.5 10 1.5 1.5"/></svg>',
    read: '<svg viewBox="0 0 20 16" fill="none" stroke="currentColor" stroke-width="1.75" class="h-4 w-5 text-tick-read"><path d="m1.5 8.5 3 3L11.5 4.5"/><path d="m8 11.5 7-7"/><path d="m6.5 10 1.5 1.5"/></svg>',
};

/** A v4 uuid, also on a plain-http site where crypto.randomUUID is missing. */
function uuid() {
    if (window.crypto?.randomUUID) {
        try {
            return window.crypto.randomUUID();
        } catch {
            // Not a secure context: fall through.
        }
    }

    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

const toast = (message, variant = 'success') => window.dispatchEvent(new CustomEvent('toast', { detail: { message, variant } }));

const isMobile = () => window.matchMedia('(max-width: 767px)').matches;

/** "48 KB", "1.2 MB" - the same words as the server's ChatFiles::sizeLabel. */
function sizeLabel(bytes) {
    if (bytes >= 1048576) return `${(bytes / 1048576).toFixed(1).replace(/\.0$/, '')} MB`;
    if (bytes >= 1024) return `${Math.ceil(bytes / 1024).toLocaleString('en-IN')} KB`;
    return `${bytes} bytes`;
}

/** The extension as the server reads it (ChatFiles::extension): lower case, "jpeg" as "jpg". */
function fileExtension(name) {
    if (!name.includes('.')) return '';
    const ext = name.split('.').pop().trim().toLowerCase();
    return ext === 'jpeg' || ext === 'jpe' ? 'jpg' : ext;
}

export default function chatPage(boot, t) {
    return {
        boot,
        t,
        convs: boot.conversations ?? [],
        cursor: { ...boot.cursor },
        badge: boot.badge ?? 0,
        filter: 'all',
        search: '',

        openId: null,
        conv: null,
        messages: [],
        hasMore: false,
        loadingChat: false,
        loadingOlder: false,
        ticks: { delivered: 0, read: 0 },
        typingNames: [],

        draft: '',
        drafts: {},
        attachments: [],
        uploading: false,
        viewer: null,
        replyTo: null,
        editing: null,

        menuFor: null,
        menuUp: false,
        menuSide: 'left',
        chatMenu: false,
        atBottom: true,
        newBelow: 0,
        lastReadSent: 0,

        timer: null,
        polling: false,
        stopped: false,
        typingSentAt: 0,
        typingUntil: 0,
        onVisibility: null,

        init() {
            document.documentElement.classList.add('u-chat-page');
            this.publishBadge();

            this.onVisibility = () => {
                if (document.visibilityState === 'visible') {
                    this.pollSoon();
                    this.markReadIfSeen();
                } else {
                    this.schedule();
                }
            };
            document.addEventListener('visibilitychange', this.onVisibility);

            if (boot.open) {
                this.openChat(boot.open);
            }

            this.schedule();
        },

        destroy() {
            clearTimeout(this.timer);
            this.stopped = true;
            document.removeEventListener('visibilitychange', this.onVisibility);
            document.documentElement.classList.remove('u-chat-page', 'u-chat-thread-open');
        },

        // ------------------------------------------------------------ list

        get shown() {
            const term = this.search.trim().toLowerCase();

            return this.convs
                .filter((c) => {
                    if (this.filter === 'unread' && !this.isUnread(c)) return false;
                    if (this.filter === 'groups' && c.type !== 'group') return false;
                    return term === '' || String(c.title).toLowerCase().includes(term);
                })
                .sort((a, b) => {
                    if (a.pinned !== b.pinned) return a.pinned ? -1 : 1;
                    if (a.pinned && b.pinned && a.pinned_at !== b.pinned_at) return a.pinned_at < b.pinned_at ? 1 : -1;
                    return a.sort_at < b.sort_at ? 1 : a.sort_at > b.sort_at ? -1 : b.id - a.id;
                });
        },

        isUnread(c) {
            return c.unread > 0 || c.marked;
        },

        preview(c) {
            if (!c.last) return '';
            if (c.last.deleted) return c.last.mine ? this.t.youDeleted : this.t.deleted;
            if (c.last.type === 'system') return c.last.text ?? '';
            const who = c.type === 'group' && !c.last.mine && c.last.sender_name ? `${c.last.sender_name}: ` : '';
            return who + (c.last.text ?? this.t.sentFile);
        },

        upsert(summary) {
            if (!summary) return;
            const at = this.convs.findIndex((c) => c.id === summary.id);
            if (at === -1) this.convs.push(summary);
            else this.convs.splice(at, 1, summary);
            if (this.openId === summary.id) this.conv = summary;
        },

        publishBadge() {
            window.dispatchEvent(new CustomEvent('chat-unread', { detail: { count: this.badge } }));
        },

        // ------------------------------------------------------- open chat

        async openChat(id) {
            if (this.openId && this.openId !== id) this.drafts[this.openId] = this.draft;

            this.openId = id;
            this.conv = this.convs.find((c) => c.id === id) ?? null;
            this.messages = [];
            this.hasMore = false;
            this.ticks = { delivered: 0, read: 0 };
            this.typingNames = [];
            this.replyTo = null;
            this.editing = null;
            this.menuFor = null;
            this.chatMenu = false;
            this.newBelow = 0;
            this.clearAttachments();
            this.draft = this.drafts[id] ?? '';
            this.loadingChat = true;
            this.mobileOpen(true);

            const seen = document.visibilityState === 'visible';
            let answer;
            try {
                answer = await this.$wire.openChat(id, seen);
            } catch {
                answer = null;
            }

            if (this.openId !== id) return;

            // Refused (no longer in the chat) or offline: back to the list, not a grey box for ever.
            if (!answer) {
                this.loadingChat = false;
                this.back();
                return;
            }

            this.loadingChat = false;
            // Anything sent while the chat was loading is still going up: keep it below.
            const pending = this.messages.filter((m) => !m.id && m.conversation_id === id);
            this.messages = [...(answer.messages ?? []), ...pending];
            this.hasMore = answer.has_more ?? false;
            this.ticks = answer.ticks ?? this.ticks;
            this.upsert(answer.conversation);
            this.badge = answer.badge ?? this.badge;
            this.publishBadge();

            const last = this.lastId();
            if (seen) {
                this.lastReadSent = last;
                if (this.conv) {
                    this.conv.unread = 0;
                    this.conv.marked = false;
                }
            }

            this.$nextTick(() => {
                this.toBottom(false);
                if (!isMobile()) this.$refs.composer?.focus();
            });
        },

        /** "+ New" picked somebody: their chat opens (and joins the list). */
        async started(id) {
            await this.openChat(id);
        },

        back() {
            if (this.openId) this.drafts[this.openId] = this.draft;
            this.clearAttachments();
            this.openId = null;
            this.conv = null;
            this.messages = [];
            this.mobileOpen(false);
            this.$wire.closeChat();
        },

        /** Below md the open chat covers the screen; the floating help button steps aside. */
        mobileOpen(on) {
            document.documentElement.classList.toggle('u-chat-thread-open', on && isMobile());
        },

        get rows() {
            const rows = [];
            let day = null;

            for (const m of this.messages) {
                if (m.day !== day) {
                    day = m.day;
                    rows.push({ kind: 'day', key: `d-${m.day}`, label: m.day_label });
                }
                rows.push({ kind: m.type === 'system' ? 'line' : 'msg', key: m.id ? `m-${m.id}` : `u-${m.client_uuid}`, m });
            }

            return rows;
        },

        lastId() {
            for (let i = this.messages.length - 1; i >= 0; i--) {
                if (this.messages[i].id) return this.messages[i].id;
            }
            return 0;
        },

        firstId() {
            return this.messages.find((m) => m.id)?.id ?? 0;
        },

        tickOf(id, ticks, m = null) {
            if (m && (m.pending || m.failed)) return 'pending';
            if (!id) return 'pending';
            if (id <= (ticks?.read ?? 0)) return 'read';
            if (id <= (ticks?.delivered ?? 0)) return 'delivered';
            return 'sent';
        },

        tickIcon(state) {
            return `<span class="inline-flex align-middle" title="${this.t[state]}">${ICONS[state]}<span class="sr-only">${this.t[state]}</span></span>`;
        },

        typingLabel() {
            if (this.typingNames.length === 0) return '';
            if (this.conv?.type !== 'group') return this.t.typing;
            return this.typingNames.length === 1
                ? `${this.typingNames[0]} ${this.t.typing}`
                : this.t.typingMany.replace(':names', this.typingNames.join(', '));
        },

        // ---------------------------------------------------------- scroll

        scrolled() {
            const el = this.$refs.scroller;
            if (!el) return;

            this.atBottom = el.scrollHeight - el.scrollTop - el.clientHeight < NEAR_BOTTOM_PX;
            if (this.atBottom) {
                this.newBelow = 0;
                this.markReadIfSeen();
            }
            if (el.scrollTop < 60 && this.hasMore && !this.loadingOlder) this.loadOlder();
            if (this.menuFor) this.menuFor = null;
        },

        toBottom(smooth) {
            const el = this.$refs.scroller;
            if (!el) return;
            el.scrollTo({ top: el.scrollHeight, behavior: smooth ? 'smooth' : 'auto' });
            this.atBottom = true;
            this.newBelow = 0;
            this.markReadIfSeen();
        },

        /** Fifty more above, without the page jumping: the same message stays under the eye. */
        async loadOlder() {
            const id = this.openId;
            const before = this.firstId();
            if (!id || !before || this.loadingOlder) return;

            this.loadingOlder = true;
            const el = this.$refs.scroller;
            const fromBottom = el ? el.scrollHeight - el.scrollTop : 0;

            try {
                const answer = await this.$wire.older(id, before);
                if (this.openId !== id) return;

                const known = new Set(this.messages.map((m) => m.id));
                this.messages = [...(answer.messages ?? []).filter((m) => !known.has(m.id)), ...this.messages];
                this.hasMore = answer.has_more ?? false;

                await this.$nextTick();
                if (el) el.scrollTop = el.scrollHeight - fromBottom;
            } finally {
                this.loadingOlder = false;
            }
        },

        jumpTo(id) {
            const el = this.$refs.scroller?.querySelector(`[data-message-id="${id}"]`);
            if (el) el.scrollIntoView({ block: 'center', behavior: 'smooth' });
        },

        // ------------------------------------------------------------ read

        /** The chat is on screen, in front, scrolled to the end: what is there is read. */
        markReadIfSeen() {
            if (!this.openId || this.loadingChat || document.visibilityState !== 'visible' || !this.atBottom) return;

            const last = this.lastId();
            if (last <= this.lastReadSent) return;

            this.lastReadSent = last;
            if (this.conv) {
                this.conv.unread = 0;
                this.conv.marked = false;
            }

            this.$wire.markRead(this.openId, last).then((answer) => {
                if (answer?.badge !== undefined) {
                    this.badge = answer.badge;
                    this.publishBadge();
                }
            });
        },

        // ------------------------------------------------------------ send

        typed() {
            if (!this.openId || this.editing) return;
            const now = Date.now();
            this.typingUntil = now + 4000;
            if (now - this.typingSentAt > TYPING_EVERY_MS) {
                this.typingSentAt = now;
                this.pollSoon();
            }
        },

        async submit() {
            if (this.editing) return this.saveEdit();

            const body = this.draft.trim();
            if (!this.openId || (!body && this.attachments.length === 0)) return;
            if (body.length > this.boot.maxLength) return toast(this.t.tooLong, 'error');

            // Files first, each its own message; the text follows them.
            if (this.attachments.length > 0) {
                const files = this.attachments.splice(0);
                const replyId = this.replyTo?.id ?? null;
                this.replyTo = null;
                const sent = this.sendFiles(files, replyId);
                if (!body) return;
                this.draft = '';
                this.drafts[this.openId] = '';
                await sent;
            }

            if (!body || !this.openId) return;

            const now = new Date();
            const message = {
                id: null,
                client_uuid: uuid(),
                conversation_id: this.openId,
                mine: true,
                type: 'text',
                body,
                deleted: false,
                edited: false,
                reply: this.replyTo ? { id: this.replyTo.id, sender_name: this.replyTo.sender_name, body: this.replyTo.body, deleted: false } : null,
                replyId: this.replyTo?.id ?? null,
                time: now.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true }).toUpperCase(),
                day: this.todayKey(),
                day_label: this.t.today,
                pending: true,
                failed: false,
            };

            this.messages.push(message);
            this.draft = '';
            this.replyTo = null;
            this.typingUntil = 0;
            this.drafts[this.openId] = '';
            this.$nextTick(() => {
                this.toBottom(true);
                this.$refs.composer?.focus();
            });

            this.deliver(message);
        },

        todayKey() {
            const d = new Date();
            return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
        },

        async deliver(message) {
            message.pending = true;
            message.failed = false;
            message.error = null;

            let answer = null;
            try {
                answer = await this.$wire.send(message.conversation_id, message.body, message.client_uuid, message.replyId);
            } catch {
                answer = null;
            }

            const at = this.messages.findIndex((m) => m.client_uuid === message.client_uuid && !m.id);

            if (answer?.message) {
                if (at !== -1) {
                    // The poll may have brought it in already.
                    if (this.messages.some((m) => m.id === answer.message.id)) this.messages.splice(at, 1);
                    else this.messages.splice(at, 1, answer.message);
                }
                const c = this.convs.find((x) => x.id === message.conversation_id);
                if (c) {
                    c.last = { id: answer.message.id, mine: true, sender_name: '', text: answer.message.body, deleted: false };
                    c.sort_at = answer.message.at;
                    c.time = answer.message.time;
                }
                return;
            }

            if (at !== -1) {
                const m = this.messages[at];
                m.pending = false;
                m.failed = true;
                // A rule said no (too long, nobody to send to): trying again will not help.
                m.retry = !answer?.error;
                m.error = answer?.error ?? null;
            }
        },

        retry(message) {
            if (message._file) return this.uploadFiles([message]);
            this.deliver(message);
        },

        // ----------------------------------------------------------- files

        /** Files chosen with the attach button: checked here first, then again by the server. */
        pickFiles(event) {
            const limits = this.boot.files;
            const chosen = [...(event.target.files ?? [])];
            event.target.value = '';

            for (const file of chosen) {
                if (this.attachments.length >= limits.max_per_send) {
                    toast(this.t.tooManyFiles.replace(':max', limits.max_per_send), 'error');
                    break;
                }
                const ext = fileExtension(file.name);
                if (!ext || !limits.extensions.includes(ext)) {
                    toast(this.t.fileType.replace(':name', file.name).replace(':types', limits.extensions.join(', ')), 'error');
                    continue;
                }
                if (file.size > limits.max_bytes) {
                    toast(this.t.fileSize.replace(':name', file.name).replace(':max', limits.max_label), 'error');
                    continue;
                }
                if (file.size === 0) {
                    toast(this.t.fileEmpty.replace(':name', file.name), 'error');
                    continue;
                }
                const isImage = ['jpg', 'png', 'webp', 'gif'].includes(ext);
                this.attachments.push({
                    key: uuid(),
                    file,
                    name: file.name,
                    ext,
                    sizeLabel: sizeLabel(file.size),
                    isImage,
                    preview: isImage ? URL.createObjectURL(file) : null,
                });
            }

            this.$nextTick(() => this.$refs.composer?.focus());
        },

        removeAttachment(key) {
            const at = this.attachments.findIndex((a) => a.key === key);
            if (at === -1) return;
            const [gone] = this.attachments.splice(at, 1);
            if (gone.preview) URL.revokeObjectURL(gone.preview);
        },

        clearAttachments() {
            this.attachments.forEach((a) => a.preview && URL.revokeObjectURL(a.preview));
            this.attachments = [];
        },

        /** Each file shows at once as a message with a progress bar, then the real one. */
        sendFiles(files, replyId) {
            const messages = files.map((a, i) => ({
                id: null,
                client_uuid: uuid(),
                conversation_id: this.openId,
                mine: true,
                type: a.isImage ? 'image' : 'file',
                body: null,
                deleted: false,
                edited: false,
                reply: null,
                file: { name: a.name, size_label: a.sizeLabel, extension: a.ext, is_image: a.isImage, thumb_url: a.preview, url: null },
                replyId: i === 0 ? replyId : null,
                time: new Date().toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit', hour12: true }).toUpperCase(),
                day: this.todayKey(),
                day_label: this.t.today,
                pending: true,
                failed: false,
                progress: 0,
                _file: a.file,
            }));

            this.messages.push(...messages);
            this.$nextTick(() => this.toBottom(true));

            return this.uploadFiles(messages);
        },

        uploadFiles(messages) {
            const conversationId = messages[0].conversation_id;
            const live = (m) => this.messages.find((x) => x.client_uuid === m.client_uuid && !x.id);
            const form = new FormData();
            messages.forEach((m) => {
                const row = live(m) ?? m;
                row.pending = true;
                row.failed = false;
                row.error = null;
                row.progress = 0;
                form.append('files[]', m._file, m._file.name);
                form.append('client_uuids[]', m.client_uuid);
            });
            if (messages[0].replyId) form.append('reply_to_id', String(messages[0].replyId));

            const url = this.boot.files.url.replace(/\/0\/files$/, `/${conversationId}/files`);
            const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';

            this.uploading = true;

            return new Promise((resolve) => {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', url);
                xhr.setRequestHeader('Accept', 'application/json');
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                xhr.setRequestHeader('X-CSRF-TOKEN', token);

                xhr.upload.onprogress = (e) => {
                    if (!e.lengthComputable) return;
                    const done = Math.round((e.loaded / e.total) * 100);
                    messages.forEach((m) => {
                        const row = live(m);
                        if (row) row.progress = done;
                    });
                };

                const finish = (answer, status) => {
                    this.uploading = false;
                    if (status === 200 && Array.isArray(answer?.messages)) {
                        for (const saved of answer.messages) {
                            const at = this.messages.findIndex((x) => x.client_uuid === saved.client_uuid && !x.id);
                            if (at === -1) continue;
                            const blob = this.messages[at].file?.thumb_url;
                            if (blob && blob.startsWith('blob:')) URL.revokeObjectURL(blob);
                            if (this.messages.some((x) => x.id === saved.id)) this.messages.splice(at, 1);
                            else this.messages.splice(at, 1, saved);
                        }
                        const last = answer.messages[answer.messages.length - 1];
                        const c = this.convs.find((x) => x.id === conversationId);
                        if (c && last) {
                            c.last = { id: last.id, mine: true, type: last.type, sender_name: '', text: last.type === 'image' ? this.t.photo : last.file?.name, deleted: false };
                            c.sort_at = last.at;
                            c.time = last.time;
                        }
                    } else {
                        // 422 / 403: a rule said no - trying again will not help. Anything else: offline, try again.
                        const error = status === 403 ? this.t.noFiles : (answer?.message ?? null);
                        messages.forEach((m) => {
                            const row = live(m);
                            if (!row) return;
                            row.pending = false;
                            row.failed = true;
                            row.retry = status !== 422 && status !== 403;
                            row.error = error;
                        });
                        if (error && (status === 422 || status === 403)) toast(error, 'error');
                    }
                    resolve();
                };

                xhr.onload = () => {
                    let answer = null;
                    try {
                        answer = JSON.parse(xhr.responseText);
                    } catch {
                        answer = null;
                    }
                    finish(answer, xhr.status);
                };
                xhr.onerror = () => finish(null, 0);
                xhr.send(form);
            });
        },

        /** A photo's box before it loads, so the chat does not jump: at most 18rem either way. */
        photoStyle(file) {
            const { width: w, height: h } = file ?? {};
            if (!w || !h) return '';
            const scale = Math.min(288 / w, 288 / h, 1);
            return `width: ${Math.round(w * scale)}px; aspect-ratio: ${w} / ${h};`;
        },

        /** A photo, full size, over the page. */
        view(m) {
            if (!m.file?.url) return;
            this.viewer = { url: m.file.url, name: m.file.name, download: `${m.file.url}?download=1` };
        },

        // ----------------------------------------------------------- groups

        groupInfo() {
            this.chatMenu = false;
            if (this.openId && this.conv?.type === 'group') this.$wire.showGroup(this.openId);
        },

        async leaveGroup() {
            this.chatMenu = false;
            const id = this.openId;
            if (!id) return;
            const message = this.conv?.admin ? `${this.t.leaveBody} ${this.t.leaveAdmin}` : this.t.leaveBody;
            const ok = await window.appConfirm({ title: this.t.leaveTitle, message, confirmLabel: this.t.leaveLabel, danger: true });
            if (ok) this.$wire.leaveGroup(id);
        },

        /** A group changed (Group info, + New): ask the server at once. */
        changed() {
            this.pollSoon();
        },

        discard(message) {
            this.messages = this.messages.filter((m) => m !== message);
        },

        // ------------------------------------------------------ message menu

        openMenu(m, event) {
            if (this.menuFor === m.id) {
                this.menuFor = null;
                return;
            }
            const scroller = this.$refs.scroller?.getBoundingClientRect();
            const at = event.currentTarget.getBoundingClientRect();
            this.menuUp = scroller ? at.top > scroller.top + scroller.height / 2 : false;
            // The menu (w-52, 208px) opens away from the bubble; at a phone's
            // width it turns back when that side has no room.
            const width = 216;
            let side = m.mine ? 'right' : 'left';
            if (scroller && side === 'left' && at.left + width > scroller.right) side = 'right';
            else if (scroller && side === 'right' && at.right - width < scroller.left) side = 'left';
            this.menuSide = side;
            this.menuFor = m.id;
        },

        canEdit(m) {
            return m.mine && !m.deleted && m.type === 'text' && m.edit_until && Date.parse(m.edit_until) > Date.now() && this.conv?.can_send;
        },

        canDelete(m) {
            return m.mine && !m.deleted && m.delete_until && Date.parse(m.delete_until) > Date.now() && this.conv?.can_send;
        },

        reply(m) {
            this.menuFor = null;
            this.editing = null;
            this.replyTo = { id: m.id, sender_name: m.mine ? this.t.you : m.sender_name, body: m.body };
            this.$nextTick(() => this.$refs.composer?.focus());
        },

        async copy(m) {
            this.menuFor = null;
            if (!m.body) return;
            try {
                await navigator.clipboard.writeText(m.body ?? '');
                toast(this.t.copied);
            } catch {
                toast(this.t.copyFailed, 'error');
            }
        },

        info(m) {
            this.menuFor = null;
            this.$wire.showInfo(m.id);
        },

        /** Somebody else's message in a group, and they can still use chat. */
        canMessagePrivately(m) {
            return this.conv?.type === 'group' && !m.mine && m.type !== 'system' && !!m.sender_id && !!m.sender_can_chat;
        },

        /** Their one-to-one chat opens (made if there is none); a refusal is a toast. */
        messagePrivately(m) {
            this.menuFor = null;
            this.$wire.startChat(m.sender_id);
        },

        startEdit(m) {
            this.menuFor = null;
            this.replyTo = null;
            this.editing = { id: m.id, original: m.body };
            this.draft = m.body;
            this.$nextTick(() => this.$refs.composer?.focus());
        },

        cancelCompose() {
            if (this.editing) this.draft = '';
            this.editing = null;
            this.replyTo = null;
        },

        async saveEdit() {
            const { id } = this.editing;
            const body = this.draft.trim();
            if (!body) return;

            const answer = await this.$wire.edit(id, body);
            if (answer?.message) {
                this.replace(answer.message);
                this.editing = null;
                this.draft = '';
            }
        },

        replace(message) {
            const at = this.messages.findIndex((m) => m.id === message.id);
            if (at !== -1) this.messages.splice(at, 1, message);
        },

        async deleteForMe(m) {
            this.menuFor = null;
            const ok = await window.appConfirm({ title: this.t.deleteMeTitle, message: this.t.deleteMeBody, confirmLabel: this.t.deleteMeLabel, danger: true });
            if (!ok) return;

            const answer = await this.$wire.deleteForMe(m.id);
            if (answer?.ok) this.messages = this.messages.filter((x) => x.id !== m.id);
        },

        async deleteForEveryone(m) {
            this.menuFor = null;
            const ok = await window.appConfirm({ title: this.t.deleteAllTitle, message: this.t.deleteAllBody, confirmLabel: this.t.deleteAllLabel, danger: true });
            if (!ok) return;

            const answer = await this.$wire.deleteForEveryone(m.id);
            if (answer?.message) this.replace(answer.message);
        },

        // --------------------------------------------------------- chat menu

        async own(call) {
            this.chatMenu = false;
            const answer = await call();
            if (answer?.conversation) this.upsert(answer.conversation);
            if (answer?.badge !== undefined) {
                this.badge = answer.badge;
                this.publishBadge();
            }
            return answer;
        },

        toggleMute() {
            const id = this.openId;
            return this.own(() => this.$wire.mute(id, !this.conv?.muted));
        },

        togglePin() {
            const id = this.openId;
            return this.own(() => this.$wire.pin(id, !this.conv?.pinned));
        },

        /** Stays bold until opened again - so it closes. */
        async markUnread() {
            const id = this.openId;
            await this.own(() => this.$wire.markUnread(id));
            this.back();
        },

        async clearChat() {
            this.chatMenu = false;
            const ok = await window.appConfirm({ title: this.t.clearTitle, message: this.t.clearBody, confirmLabel: this.t.clearLabel, danger: true });
            if (!ok) return;

            const id = this.openId;
            const answer = await this.own(() => this.$wire.clear(id));
            if (answer?.conversation && this.openId === id) {
                this.messages = [];
                this.hasMore = false;
                this.lastReadSent = Math.max(this.lastReadSent, answer.conversation.last?.id ?? 0);
            }
        },

        // ------------------------------------------------------------- poll

        schedule() {
            clearTimeout(this.timer);
            if (this.stopped) return;

            const wait = document.visibilityState === 'visible' ? FRONT_MS : BEHIND_MS;
            this.timer = setTimeout(async () => {
                await this.poll();
                this.schedule();
            }, wait);
        },

        pollSoon() {
            clearTimeout(this.timer);
            if (this.stopped) return;
            this.timer = setTimeout(async () => {
                await this.poll();
                this.schedule();
            }, 150);
        },

        async poll() {
            if (this.polling || this.stopped) return;
            this.polling = true;

            const open = this.openId;
            const params = new URLSearchParams({
                after: String(this.cursor.after ?? 0),
                since: this.cursor.since ?? '',
                ev: String(this.cursor.ev ?? 0),
            });
            if (open) params.set('open', String(open));
            if (open && this.typingUntil > Date.now()) params.set('typing', String(open));

            try {
                const response = await fetch(`${this.boot.pollUrl}?${params}`, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });

                // Signed out, or chat taken away: stop asking.
                if ([401, 403, 419].includes(response.status)) {
                    this.stopped = true;
                    return;
                }
                if (!response.ok) return;

                this.apply(await response.json(), open);
            } catch {
                // Offline for a moment: the next poll catches up from the same cursor.
            } finally {
                this.polling = false;
            }
        },

        apply(data, open) {
            this.cursor = { after: data.after, ev: data.ev, since: data.now };

            (data.conversations ?? []).forEach((c) => this.upsert(c));

            for (const c of this.convs) {
                const count = data.unread?.[c.id] ?? 0;
                // The chat on screen is being read as it arrives.
                c.unread = c.id === this.openId && this.atBottom && document.visibilityState === 'visible' ? 0 : count;
            }

            if (open && open === this.openId && !this.loadingChat) {
                let fromOthers = false;
                for (const m of data.messages ?? []) {
                    // A grey line counts even when it is about me: it follows to the end too.
                    if (this.add(m) && (!m.mine || m.type === 'system')) fromOthers = true;
                }
                (data.updated ?? []).forEach((m) => this.replace(m));
                if (data.ticks?.[open]) this.ticks = data.ticks[open];
                this.typingNames = data.typing ?? [];

                if (fromOthers) {
                    if (this.atBottom) this.$nextTick(() => this.toBottom(true));
                    this.markReadIfSeen();
                }
            }

            // The chat on screen is being read as its messages arrive: its count
            // leaves the top bar now, not when markRead's answer comes back.
            let badge = data.badge ?? this.badge;
            if (this.openId && this.conv && !this.conv.muted && this.atBottom && document.visibilityState === 'visible') {
                badge -= data.unread?.[this.openId] ?? 0;
            }
            this.badge = Math.max(0, badge);
            this.publishBadge();

            if (data.more) this.pollSoon();
        },

        /** A message from the poll: new, or the one this page just sent (by its uuid). */
        add(m) {
            if (this.messages.some((x) => x.id === m.id)) return false;

            if (m.client_uuid) {
                const at = this.messages.findIndex((x) => !x.id && x.client_uuid === m.client_uuid);
                if (at !== -1) {
                    this.messages.splice(at, 1, m);
                    return false;
                }
            }

            this.messages.push(m);
            if (!this.atBottom) this.newBelow++;
            return true;
        },
    };
}
