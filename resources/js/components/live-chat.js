import Alpine from 'alpinejs';
import { canRecord, recordVoice, shrinkPhoto } from './chat-files.js';
import { jsonHeaders, visitorLive } from './commerce-visitors.js';

// Live Chat: the visitor chat, offers and calls from the live page, as an inbox of customers.
Alpine.data('liveChat', (config) => {
    const base = visitorLive(config.urls.live, config.urls.visitors, 0, config.labels, config.urls.products, config.reverb);
    const text = config.labels;

    return {
        ...base,
        // Which pane a phone shows; wider screens show the list and chat together.
        pane: 'list',
        filter: config.filter || 'all',
        category: '',
        query: '',
        conversations: [],
        counts: { unread: 0, online: 0, follow_up: 0 },
        page: 1,
        hasMore: false,
        listLoaded: false,
        listError: false,
        listRequest: 0,
        loadingMore: false,
        drafts: {},
        offers: {},
        chatError: '',
        assistBusy: false,
        profile: null,
        profileError: '',
        saving: false,
        guest: { name: '', phone: '', email: '' },
        note: '',
        followUp: { title: '', due_at: '' },
        // Files, voice messages, products, quick replies and email.
        tray: false,
        attachment: null,
        recording: null,
        recordSeconds: 0,
        recordTimer: null,
        panel: '',
        panelError: '',
        panelBusy: false,
        picked: [],
        email: { subject: '', message: '' },
        quickReplies: config.quickReplies,
        newReply: { title: '', body: '' },
        offerTemplates: config.offerTemplates,
        newTemplate: { id: null, title: '', body: '' },

        init() {
            'use strict';
            this.loadDrafts();
            this.refresh();
            this.loadConversations().then(() => this.openFromLink());
            this.resumeCall();
            this.timer = setInterval(() => {
                this.refresh();
                if (!this.loadingMore) {
                    this.loadConversations();
                }
            }, 5000);
            this.$watch('draft', (value) => this.saveDraft(this.chat?.key, value));
            this.$watch('counts.unread', (count) => {
                document.title = count > 0 ? `(${count}) ${config.title}` : config.title;
            });
            this.onVisible = () => {
                if (!document.hidden) {
                    this.loadChat();
                }
            };
            document.addEventListener('visibilitychange', this.onVisible);
        },
        destroy() {
            document.removeEventListener('visibilitychange', this.onVisible);
            this.resetTools();
            base.destroy.call(this);
        },

        // Inbox list
        listUrl(params) {
            return `${config.urls.conversations}?${new URLSearchParams(params)}`;
        },
        loadConversations(more = false) {
            this.listRequest += 1;
            this.loadingMore = more;
            const request = this.listRequest;
            const wanted = more ? this.page + 1 : 1;
            const params = { filter: this.filter, page: wanted };
            if (this.query.trim()) {
                params.q = this.query.trim();
            }
            if (this.category) {
                params.category = this.category;
            }
            return fetch(this.listUrl(params), { headers: jsonHeaders })
                .then((res) => (res.ok ? res.json() : Promise.reject(new Error(String(res.status)))))
                .then((data) => {
                    // A newer search, filter or poll has already replaced this one.
                    if (request !== this.listRequest) {
                        return;
                    }
                    const fresh = data.conversations;
                    const keys = new Set(fresh.map((c) => c.key));
                    if (more) {
                        this.conversations = [...this.conversations.filter((c) => !keys.has(c.key)), ...fresh];
                        this.page = wanted;
                        this.hasMore = data.has_more;
                    } else if (this.page > 1) {
                        // Refresh the top of a longer list without dropping the pages already opened.
                        this.conversations = [...fresh, ...this.conversations.filter((c) => !keys.has(c.key))];
                    } else {
                        this.conversations = fresh;
                        this.hasMore = data.has_more;
                    }
                    this.counts = data.counts;
                    this.listLoaded = true;
                    this.listError = false;
                    this.syncOpenChat();
                })
                .catch(() => {
                    if (request === this.listRequest) {
                        this.listError = true;
                    }
                })
                .finally(() => {
                    if (request === this.listRequest) {
                        this.loadingMore = false;
                    }
                });
        },
        resetList() {
            'use strict';
            this.page = 1;
            this.listLoaded = false;
            this.conversations = [];
            this.loadConversations();
        },
        setFilter(filter) {
            this.filter = filter;
            this.resetList();
        },
        fetchRow(visitorId) {
            return fetch(this.listUrl({ visitor: visitorId }), { headers: jsonHeaders })
                .then((res) => (res.ok ? res.json() : null))
                .then((data) => data?.conversations[0] || null)
                .catch(() => null);
        },
        openFromLink() {
            'use strict';
            if (config.openVisitor) {
                this.fetchRow(config.openVisitor).then((row) => {
                    if (row) {
                        this.startChat(row);
                        this.answerFromLink(row);
                    }
                });
            }
        },
        // "Answer" on another owner page opens this one.
        answerFromLink(row) {
            'use strict';
            if (!config.answerCall) {
                return;
            }
            fetch(this.chatUrl(), { headers: jsonHeaders })
                .then((res) => res.json())
                .then(({ call }) => {
                    if (call?.id === config.answerCall && call.status === 'ringing') {
                        this.acceptIncoming({ ...row, incoming_call: call });
                    } else {
                        this.callNote = text.callGone;
                    }
                })
                .catch(() => {});
        },
        openCallChat() {
            'use strict';
            this.fetchRow(this.call.visitor.id).then((row) => row && this.startChat(row));
        },
        // Keeps the open chat pointed at the browser the customer is using now.
        syncOpenChat() {
            'use strict';
            const open = this.chat;
            if (!open) {
                return;
            }
            const listed = this.conversations.find((c) => c.key === open.key || c.id === open.id);
            (listed ? Promise.resolve(listed) : this.fetchRow(open.id)).then((row) => {
                if (!row || this.chat !== open) {
                    return;
                }
                const moved = row.id !== open.id || row.visitor_key !== open.visitor_key;
                const pageChanged = row.current_path !== open.current_path;
                if (row.key !== open.key) {
                    // The guest signed in or was saved as a customer: their draft follows them.
                    this.clearDraft(open.key);
                    this.saveDraft(row.key, this.draft);
                }
                this.chat = row;
                if (moved) {
                    this.listen();
                    this.loadChat();
                }
                if (pageChanged || row.key !== open.key) {
                    this.loadProfile();
                }
            });
        },
        liveVisitor(id) {
            return this.live.visitors.find((v) => v.id === id) || null;
        },
        ringing() {
            return this.live.visitors.find((v) => v.incoming_call && v.id !== this.call?.visitor.id) || null;
        },
        switchList() {
            return this.conversations.filter((c) => c.key !== this.chat?.key).slice(0, 6);
        },

        // Drafts are saved for each customer on this device.
        draftKey(key) {
            return `${config.draftPrefix}${key}`;
        },
        loadDrafts() {
            'use strict';
            try {
                for (let i = 0; i < localStorage.length; i += 1) {
                    const name = localStorage.key(i);
                    if (name.startsWith(config.draftPrefix)) {
                        this.drafts[name.slice(config.draftPrefix.length)] = localStorage.getItem(name);
                    }
                }
            } catch {
                // Private browsing can block storage; drafts then last until the page closes.
            }
        },
        saveDraft(key, value) {
            'use strict';
            if (!key) {
                return;
            }
            if (!value || !value.trim()) {
                this.clearDraft(key);
                return;
            }
            this.drafts[key] = value;
            try {
                localStorage.setItem(this.draftKey(key), value);
            } catch {
                // Kept in memory only.
            }
        },
        clearDraft(key) {
            delete this.drafts[key];
            try {
                localStorage.removeItem(this.draftKey(key));
            } catch {
                // Nothing stored.
            }
        },

        // Conversation
        startChat(row) {
            'use strict';
            if (this.chat && row.key === this.chat.key) {
                this.pane = 'chat';
                return;
            }
            this.stashOffer();
            this.resetTools();
            this.helpError = '';
            this.chatError = '';
            this.profile = null;
            this.profileError = '';
            this.guest = { name: '', phone: '', email: '' };
            this.note = '';
            this.followUp = { title: '', due_at: '' };
            const draft = this.drafts[row.key] || '';
            this.chat = row;
            this.draft = draft;
            base.startChat.call(this, row);
            if (this.offers[row.key]) {
                this.offer = this.offers[row.key];
            }
            this.alerts = this.alerts.filter((a) => a.visitor.id !== row.id);
            this.pane = 'chat';
            this.loadProfile();
        },
        // An offer being built for one customer waits for them while others are answered.
        stashOffer() {
            'use strict';
            if (!this.chat) {
                return;
            }
            if (this.offer.items.length || this.offer.note || this.offer.coupon_code) {
                this.offers[this.chat.key] = this.offer;
            } else {
                delete this.offers[this.chat.key];
            }
        },
        offerSent(chat) {
            delete this.offers[chat.key];
            base.offerSent.call(this, chat);
        },
        closeChat() {
            'use strict';
            this.stashOffer();
            this.resetTools();
            base.closeChat.call(this);
            this.draft = '';
            this.pane = 'list';
            this.loadConversations();
        },
        // Loading a chat marks it as seen, so a hidden tab must not do it.
        loadChat() {
            if (document.hidden) {
                return;
            }
            base.loadChat.call(this);
        },
        sendChat() {
            'use strict';
            const body = this.draft.trim();
            const attachment = this.attachment;
            if (!body && !attachment) {
                return Promise.resolve();
            }
            return this.sendMessage({ body, file: attachment?.file }, (sameChat, chat) => {
                if (!sameChat) {
                    this.clearDraft(chat.key);
                    return;
                }
                if (this.draft.trim() === body) {
                    this.draft = '';
                }
                if (this.attachment === attachment) {
                    this.clearAttachment();
                }
            });
        },
        // Sends one message; done(sameChat, chat) runs once the server has it.
        sendMessage(message, done) {
            'use strict';
            const chat = this.chat;
            if (!chat || this.sending) {
                return Promise.resolve();
            }
            this.sending = true;
            this.chatError = '';
            return this.postMessage(message)
                .then((res) => (res.ok ? res : this.readError(res)))
                .then(() => {
                    const sameChat = this.chat?.id === chat.id;
                    done(sameChat, chat);
                    if (sameChat) {
                        this.loadChat();
                    }
                })
                .catch((e) => {
                    if (this.chat?.id === chat.id) {
                        // A file can be refused for a reason the agent can fix, so say which.
                        this.chatError = message.file && !(e instanceof TypeError) && !(e instanceof SyntaxError) ? e.message : text.sendFailed;
                    }
                })
                .finally(() => {
                    this.sending = false;
                });
        },
        postMessage({ body, file, voice, seconds }) {
            if (!file) {
                return this.post(this.chatUrl(), { body });
            }
            const form = new FormData();
            form.append('file', file, file.name);
            if (body) {
                form.append('body', body);
            }
            if (voice) {
                form.append('voice', '1');
                form.append('seconds', String(seconds));
            }
            return fetch(this.chatUrl(), {
                method: 'POST',
                headers: { ...jsonHeaders, 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
                body: form,
            });
        },

        // Files and voice messages
        async attach(event) {
            'use strict';
            const chosen = event.target.files[0];
            const chat = this.chat;
            event.target.value = '';
            if (!chosen || !chat) {
                return;
            }
            const file = await shrinkPhoto(chosen);
            if (this.chat?.key !== chat.key) {
                return;
            }
            this.tray = false;
            this.clearAttachment();
            this.chatError = '';
            if (file.size > config.maxFileBytes) {
                this.chatError = text.fileTooBig.replace(':size', this.fileSize(config.maxFileBytes));
                return;
            }
            this.attachment = { file, preview: file.type.startsWith('image/') ? URL.createObjectURL(file) : null };
            this.$nextTick(() => this.$refs.chatInput?.focus());
        },
        clearAttachment() {
            if (this.attachment?.preview) {
                URL.revokeObjectURL(this.attachment.preview);
            }
            this.attachment = null;
        },
        async startRecording() {
            'use strict';
            const chat = this.chat;
            if (this.recording || !chat) {
                return;
            }
            this.chatError = '';
            this.tray = false;
            if (!canRecord()) {
                this.chatError = text.noRecorder;
                return;
            }
            try {
                const recording = await recordVoice();
                if (this.chat?.key !== chat.key || this.recording) {
                    recording.cancel();
                    return;
                }
                this.recording = recording;
                this.recordSeconds = 0;
                this.recordTimer = setInterval(() => {
                    this.recordSeconds += 1;
                    if (this.recordSeconds >= 300) {
                        this.sendRecording();
                    }
                }, 1000);
            } catch {
                this.chatError = text.micDenied;
            }
        },
        cancelRecording() {
            clearInterval(this.recordTimer);
            this.recording?.cancel();
            this.recording = null;
        },
        async sendRecording() {
            'use strict';
            const recording = this.recording;
            const chat = this.chat;
            if (!recording) {
                return;
            }
            clearInterval(this.recordTimer);
            const seconds = Math.max(1, this.recordSeconds);
            this.recording = null;
            const file = await recording.stop();
            if (this.chat?.key === chat.key) {
                await this.sendMessage({ body: '', file, voice: true, seconds }, () => {});
            }
        },
        resetTools() {
            'use strict';
            this.cancelRecording();
            this.clearAttachment();
            this.tray = false;
            this.panel = '';
            this.panelError = '';
            this.picked = [];
            this.email = { subject: '', message: '' };
        },

        // Products, quick replies and email
        openPanel(name) {
            'use strict';
            this.panel = name;
            this.panelError = '';
            this.tray = false;
            this.picked = [];
            if (name === 'products' || name === 'email') {
                this.productSearch = '';
                this.searchProducts();
            }
        },
        isPicked(product) {
            return this.picked.some((p) => p.id === product.id);
        },
        togglePick(product) {
            if (this.isPicked(product)) {
                this.picked = this.picked.filter((p) => p.id !== product.id);
            } else if (this.picked.length < 10) {
                this.picked = [...this.picked, product];
            }
        },
        // Runs one panel action. The result is ignored if the agent has moved to another customer.
        panelAction(request, done) {
            'use strict';
            if (this.panelBusy) {
                return;
            }
            const key = this.chat?.key;
            this.panelBusy = true;
            this.panelError = '';
            request()
                .then((res) => (res.ok ? res.json() : this.readError(res)))
                .then((data) => done(data, this.chat?.key === key))
                .catch((e) => {
                    if (this.chat?.key === key) {
                        this.panelError = e instanceof TypeError || e instanceof SyntaxError ? text.sendFailed : e.message;
                    }
                })
                .finally(() => {
                    this.panelBusy = false;
                });
        },
        sentFromPanel(sameChat) {
            if (sameChat) {
                this.panel = '';
                this.loadChat();
            }
        },
        sendProducts() {
            this.panelAction(() => this.post(this.profileUrl('products'), { product_ids: this.picked.map((p) => p.id) }), (data, sameChat) => this.sentFromPanel(sameChat));
        },
        sendEmail() {
            this.panelAction(
                () => this.post(this.profileUrl('email'), { ...this.email, product_ids: this.picked.map((p) => p.id) }),
                (data, sameChat) => {
                    if (sameChat) {
                        this.email = { subject: '', message: '' };
                    }
                    this.sentFromPanel(sameChat);
                },
            );
        },
        // Goes into the message box so it can be changed before it is sent.
        useReply(reply) {
            this.draft = this.draft.trim() ? `${this.draft.trimEnd()}\n${reply.body}` : reply.body;
            this.panel = '';
            this.$nextTick(() => this.$refs.chatInput?.focus());
        },
        saveReply() {
            this.panelAction(() => this.post(config.urls.quickReplies, this.newReply), (data) => {
                this.quickReplies = [...this.quickReplies, data.data].sort((a, b) => a.title.localeCompare(b.title));
                this.newReply = { title: '', body: '' };
            });
        },
        deleteReply(reply) {
            this.panelAction(() => this.post(`${config.urls.quickReplies}/${reply.id}`, { _method: 'DELETE' }), () => {
                this.quickReplies = this.quickReplies.filter((r) => r.id !== reply.id);
            });
        },
        // The message comes with their cart; the agent only sets the discount and time.
        useTemplate(template) {
            'use strict';
            this.resetOffer();
            if (this.chatData.cart && !this.chatData.cart.completed) {
                this.offerFromCart();
            }
            this.offer.discount = 'fixed';
            this.offer.discount_minutes = '1440';
            this.offer.note = template.body;
            this.panel = '';
            this.tab = 'offer';
            this.$nextTick(() => this.$refs.offerAmount?.focus());
        },
        editTemplate(template) {
            this.newTemplate = { ...template };
            this.$nextTick(() => this.$refs.templateTitle?.focus());
        },
        saveTemplate() {
            'use strict';
            const { id, title, body } = this.newTemplate;
            const url = config.urls.offerTemplates;
            this.panelAction(() => (id ? this.post(`${url}/${id}`, { title, body, _method: 'PUT' }) : this.post(url, { title, body })), (data) => {
                const ready = this.offerTemplates.filter((t) => !t.id);
                const own = [...this.offerTemplates.filter((t) => t.id && t.id !== data.data.id), data.data];
                this.offerTemplates = [...ready, ...own.sort((a, b) => a.title.localeCompare(b.title))];
                this.newTemplate = { id: null, title: '', body: '' };
            });
        },
        deleteTemplate(template) {
            this.panelAction(() => this.post(`${config.urls.offerTemplates}/${template.id}`, { _method: 'DELETE' }), () => {
                this.offerTemplates = this.offerTemplates.filter((t) => t.id !== template.id);
                if (this.newTemplate.id === template.id) {
                    this.newTemplate = { id: null, title: '', body: '' };
                }
            });
        },
        assisting() {
            return ['invited', 'active'].includes(this.chatData.assist?.status);
        },
        // Asks an online customer to order together; for anyone else the order is written for them.
        createOrder() {
            'use strict';
            if (!this.chat.online) {
                this.offer.kind = 'order';
                this.tab = 'offer';
                return;
            }
            this.tab = 'cart';
            if (!this.assisting()) {
                this.runAssist('invite');
            }
        },
        runAssist(action) {
            'use strict';
            this.chatError = '';
            this.assistBusy = true;
            this.assist(action)
                .catch((e) => {
                    this.chatError = e.message;
                })
                .finally(() => {
                    this.assistBusy = false;
                });
        },
        // Customer profile
        profileUrl(suffix) {
            return `${config.urls.chat}/${this.chat.id}/${suffix}`;
        },
        loadProfile() {
            'use strict';
            const id = this.chat?.id;
            if (!id) {
                return Promise.resolve();
            }
            return fetch(this.profileUrl('profile'), { headers: jsonHeaders })
                .then((res) => (res.ok ? res.json() : Promise.reject(new Error(text.failed))))
                .then((data) => {
                    if (this.chat?.id === id) {
                        this.profile = data.data;
                    }
                })
                .catch((e) => {
                    if (this.chat?.id === id && !this.profile) {
                        this.profileError = e.message;
                    }
                });
        },
        // Runs one profile change; answers for a customer who is no longer open are dropped.
        change(url, body, done) {
            'use strict';
            if (this.saving || !this.chat) {
                return;
            }
            const id = this.chat.id;
            this.saving = true;
            this.profileError = '';
            this.post(url, body)
                .then((res) => (res.ok ? res.json() : this.readError(res)))
                .then((data) => {
                    if (this.chat?.id === id) {
                        done(data);
                    }
                    this.loadConversations();
                })
                .catch((e) => {
                    if (this.chat?.id === id) {
                        this.profileError = e.message;
                    }
                })
                .finally(() => {
                    this.saving = false;
                });
        },
        saveGuest() {
            this.change(this.profileUrl('contact'), this.guest, (data) => {
                this.profile = data.data;
            });
        },
        hasCategory(name) {
            return (this.profile?.categories || []).some((c) => c.name.toLowerCase() === name.toLowerCase());
        },
        toggleCategory(name) {
            this.change(this.profileUrl('categories'), { name, on: !this.hasCategory(name) }, (data) => {
                this.profile.categories = data.data;
            });
        },
        addNote() {
            'use strict';
            if (!this.note.trim()) {
                return;
            }
            this.change(config.urls.note.replace('__ID__', this.profile.contact_id), { description: this.note.trim() }, () => {
                this.note = '';
                this.loadProfile();
            });
        },
        // Fills the date with a day from now at 10:00 in the agent's own time.
        followUpIn(days) {
            const due = new Date();
            due.setDate(due.getDate() + days);
            const pad = (n) => String(n).padStart(2, '0');
            this.followUp.due_at = `${due.getFullYear()}-${pad(due.getMonth() + 1)}-${pad(due.getDate())}T10:00`;
        },
        addFollowUp() {
            'use strict';
            const due = new Date(this.followUp.due_at);
            if (Number.isNaN(due.getTime())) {
                this.profileError = text.chooseDate;
                return;
            }
            const title = this.followUp.title.trim() || text.followUpTitle.replace(':name', this.profile.name || '');
            this.change(config.urls.task, { contact_id: this.profile.contact_id, title, priority: 'normal', due_at: due.toISOString() }, () => {
                this.followUp = { title: '', due_at: '' };
                this.loadProfile();
            });
        },
        completeFollowUp(task) {
            this.change(config.urls.completeTask.replace('__ID__', task.id), {}, () => this.loadProfile());
        },

        // Display helpers
        nameOf(row) {
            return row?.customer || `${text.guest} #${row?.guest_id || row?.id || ''}`;
        },
        initials(row) {
            const words = (row?.customer || '').trim().split(/\s+/).filter(Boolean);
            return words.length ? words.slice(0, 2).map((w) => [...w][0]).join('').toUpperCase() : 'G';
        },
        tone(row) {
            return [...String(row?.key || '')].reduce((sum, c) => sum + c.charCodeAt(0), 0) % 6;
        },
        preview(row) {
            'use strict';
            const last = row.last_message;
            if (!last) {
                return row.current_path ? `${text.viewing} ${this.pageName(row.current_path)}` : text.noMessages;
            }
            const kind = text.kinds[last.kind];
            const body = kind && last.body && !['proposal', 'help'].includes(last.kind) ? `${kind}: ${last.body}` : last.body || kind || '';
            return last.sender === 'agent' ? `${text.you}: ${body}` : body;
        },
        // "/en/products/tech-fleece?color=red" reads as "Tech fleece".
        pageName(path) {
            'use strict';
            const parts = String(path || '').split(/[?#]/)[0].split('/').filter(Boolean);
            if (!parts.length || (parts.length === 1 && parts[0].length === 2)) {
                return text.home;
            }
            let name = parts[parts.length - 1];
            try {
                name = decodeURIComponent(name);
            } catch {
                // Show a badly encoded path as it is.
            }
            name = name.replace(/[-_]+/g, ' ');
            return name.charAt(0).toUpperCase() + name.slice(1);
        },
        shortTime(iso) {
            'use strict';
            if (!iso) {
                return '';
            }
            const at = new Date(iso);
            return at.toDateString() === new Date().toDateString()
                ? at.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
                : at.toLocaleDateString([], { month: 'short', day: 'numeric' });
        },
        fullTime(iso) {
            return iso ? new Date(iso).toLocaleString([], { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }) : '';
        },
    };
});
