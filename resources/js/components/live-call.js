const MARKER = 'live-call';
const GIVE_UP_MS = 60000;
const MAX_ZOOM = 4;
// Enough detail to stay sharp when the agent zooms in.
const SHARP = { width: { ideal: 1280 }, height: { ideal: 720 } };
const fingers = new Map();

// The call this tab was in, so another page or a reload can go back to it.
export const savedCall = () => {
    try {
        return JSON.parse(sessionStorage.getItem(MARKER) || 'null');
    } catch {
        return null;
    }
};

export const saveCall = (call) => {
    try {
        if (call) {
            sessionStorage.setItem(MARKER, JSON.stringify(call));
        } else {
            sessionStorage.removeItem(MARKER);
        }
    } catch {
        // Private browsing can block storage; the call then ends with the page.
    }
};

// Rings until the returned function is called. Browsers keep it silent until the page has been clicked once.
export function ringTone() {
    const Audio = window.AudioContext || window.webkitAudioContext;
    if (!Audio) {
        return () => {};
    }
    const context = new Audio();
    const beep = () => {
        [0, 0.4].forEach((delay) => {
            const tone = context.createOscillator();
            const volume = context.createGain();
            tone.frequency.value = 440;
            volume.gain.value = 0.08;
            tone.connect(volume).connect(context.destination);
            tone.start(context.currentTime + delay);
            tone.stop(context.currentTime + delay + 0.25);
        });
    };
    beep();
    const timer = setInterval(beep, 2500);
    return () => {
        clearInterval(timer);
        context.close().catch(() => {});
    };
}

// Voice / video call with one customer (WebRTC; the agent always sends the offer). The call keeps its
// own customer, web address and socket, so the agent can open other chats while they talk.
export const liveCall = ({ url, reverb, labels, connect }) => ({
    call: null,
    callNote: '',
    callPending: false,
    callSeconds: 0,
    callSize: 'open',
    callTimer: null,
    callSocket: null,
    reconnecting: false,
    needsTap: false,
    muted: false,
    cameraOff: false,
    mirrored: true,
    cameras: 0,
    speakers: [],
    speaker: '',
    switching: false,
    selfBig: false,
    zoom: 1,
    panX: 0.5,
    panY: 0.5,
    zoomed: null,
    pc: null,
    localStream: null,
    pendingCandidates: [],
    connectedAt: 0,
    lostAt: 0,
    offeredAt: 0,
    restartAsked: false,
    heard: 0,
    fetching: false,
    fetchAgain: false,

    callUrl(suffix = '') {
        return `${url}/${this.call.visitor.id}/calls/${this.call.id}${suffix}`;
    },
    callName() {
        const visitor = this.call?.visitor;
        return visitor?.customer || visitor?.name || `${labels.guest || 'Guest'} #${visitor?.id || ''}`;
    },
    async startCall(media) {
        'use strict';
        const visitor = this.chat;
        if (!visitor || this.call || this.callPending) {
            return;
        }
        this.callPending = true;
        this.callNote = '';
        try {
            // Microphone first: the customer is only rung once the agent can actually talk.
            await this.openMedia(media);
            const res = await this.post(`${url}/${visitor.id}/calls`, { media });
            if (!res.ok) {
                await this.readError(res);
            }
            const { data } = await res.json();
            this.beginCall({ ...data, outgoing: true, visitor });
            setTimeout(() => {
                if (this.call?.id === data.id && this.call.status === 'ringing') {
                    this.hangUp();
                    this.callNote = labels.call_missed || 'No answer.';
                }
            }, (data.ring_seconds || 45) * 1000);
        } catch (e) {
            this.callNote = this.mediaError(e);
            this.cleanupCall();
        } finally {
            this.callPending = false;
        }
    },
    async acceptIncoming(visitor) {
        'use strict';
        const incoming = visitor.incoming_call;
        if (!incoming || this.call || this.callPending) {
            return;
        }
        if (this.chat?.id !== visitor.id) {
            this.startChat(visitor);
        }
        this.callPending = true;
        this.callNote = '';
        try {
            await this.openMedia(incoming.media);
            const res = await this.post(`${url}/${visitor.id}/calls/${incoming.id}/accept`, {});
            if (!res.ok) {
                await this.readError(res);
            }
            const { data } = await res.json();
            this.beginCall({ ...incoming, ...data, outgoing: false, visitor });
            await this.connectPeer();
        } catch (e) {
            this.callNote = this.mediaError(e);
            this.cleanupCall();
        } finally {
            this.callPending = false;
        }
    },
    declineIncoming(visitor) {
        'use strict';
        this.post(`${url}/${visitor.id}/calls/${visitor.incoming_call.id}/decline`, {})
            .then(() => this.refresh())
            .catch(() => {});
    },
    openCallChat() {
        this.startChat(this.call.visitor);
    },
    // The page was reloaded, or the agent looked at another page, in the middle of a call.
    async resumeCall() {
        'use strict';
        const saved = savedCall();
        if (!saved || this.call || this.callPending) {
            return;
        }
        this.callPending = true;
        try {
            const res = await this.post(`${url}/${saved.visitor.id}/calls/${saved.id}/rejoin`, {});
            if (!res.ok) {
                saveCall(null);
                this.callNote = labels.call_ended || 'Call ended.';
                return;
            }
            const { data } = await res.json();
            await this.openMedia(data.media);
            this.beginCall({ ...data, outgoing: false, visitor: saved.visitor });
            this.connectedAt = Date.parse(data.answered_at) || 0;
            await this.connectPeer();
        } catch (e) {
            this.callNote = this.mediaError(e);
            this.cleanupCall();
        } finally {
            this.callPending = false;
        }
    },
    beginCall(call) {
        'use strict';
        this.call = call;
        this.callSize = 'open';
        this.lostAt = 0;
        this.heard = call.after || 0;
        const { id, key, customer, visitor_key: visitorKey } = call.visitor;
        saveCall({ id: call.id, visitor: { id, key, name: this.callName(), customer, visitor_key: visitorKey } });
        this.callSocket = visitorKey ? connect(reverb, `sales-visitor.${visitorKey}`, (event, data) => this.onCallEvent(event, data)) : null;
        this.callTimer = setInterval(() => this.callTick(), 1000);
        this.leaving = (event) => event.preventDefault();
        window.addEventListener('beforeunload', this.leaving);
        this.$nextTick(() => this.showLocal());
    },
    onCallEvent(event, data) {
        'use strict';
        if (event === 'sales.call' && data.call?.id === this.call?.id) {
            this.onCallState(data.call);
        } else if (event === 'sales.signal' && data.from === 'customer' && data.call_id === this.call?.id) {
            this.pingCall();
        }
    },
    // Once a second: count the call, notice a lost connection and set it up again.
    callTick() {
        'use strict';
        this.ticks = (this.ticks || 0) + 1;
        const now = Date.now();
        if (this.ticks % 5 === 0 || (this.lostAt && this.ticks % 2 === 0)) {
            this.pingCall();
        }
        if (this.call?.status !== 'accepted' || !this.pc) {
            return;
        }
        const state = this.pc.connectionState;
        if (state === 'connected') {
            this.connectedAt ||= now;
            this.lostAt = 0;
            this.reconnecting = false;
        } else {
            this.lostAt ||= now;
            this.reconnecting = this.connectedAt > 0;
        }
        if (this.connectedAt) {
            this.callSeconds = Math.max(0, Math.floor((now - this.connectedAt) / 1000));
        }
        if (this.lostAt && now - this.lostAt > GIVE_UP_MS) {
            this.hangUp();
            this.callNote = labels.callFailed || 'The connection failed.';
            return;
        }
        const lost = this.lostAt && (state === 'failed' || now - this.lostAt > 4000);
        if ((this.restartAsked && now - this.offeredAt > 3000) || (lost && now - this.offeredAt > 10000)) {
            this.connectPeer().catch(() => {});
        }
    },
    // Keeps the call open on the server and fetches the call's state and the customer's signals, in order.
    pingCall() {
        'use strict';
        const id = this.call?.id;
        if (!id) {
            return;
        }
        if (this.fetching) {
            this.fetchAgain = true;
            return;
        }
        this.fetching = true;
        this.post(this.callUrl('/ping'), { after: this.heard })
            .then((res) => (res.ok ? res.json() : null))
            .then(async (body) => {
                if (!body || this.call?.id !== id) {
                    return;
                }
                const { signals, ...state } = body.data;
                if (state.status !== this.call.status) {
                    await this.onCallState(state);
                }
                for (const signal of signals) {
                    this.heard = signal.n;
                    await this.onSignal(signal.type, signal.payload);
                }
            })
            .catch(() => {})
            .finally(() => {
                this.fetching = false;
                if (this.fetchAgain) {
                    this.fetchAgain = false;
                    this.pingCall();
                }
            });
    },
    mediaError(e) {
        if (e?.name === 'NotAllowedError' || e?.name === 'SecurityError') {
            return labels.mediaDenied || 'Allow microphone access in the browser to call.';
        }
        if (e?.name === 'NotFoundError') {
            return labels.mediaMissing || 'No microphone or camera was found.';
        }
        return e?.message || String(e);
    },
    async openMedia(media) {
        'use strict';
        if (!navigator.mediaDevices?.getUserMedia) {
            throw new Error(labels.noMedia || 'This browser cannot make calls.');
        }
        try {
            this.localStream = await navigator.mediaDevices.getUserMedia({ audio: true, video: media === 'video' ? { facingMode: 'user', ...SHARP } : false });
        } catch (e) {
            if (media !== 'video') {
                throw e;
            }
            // Without a camera the agent can still see the customer and talk.
            this.localStream = await navigator.mediaDevices.getUserMedia({ audio: true });
        }
        this.cameraOff = false;
        this.mirrored = true;
        this.showLocal();
        await this.countDevices();
    },
    async countDevices() {
        'use strict';
        const devices = await navigator.mediaDevices.enumerateDevices().catch(() => []);
        this.cameras = this.localStream?.getVideoTracks().length ? devices.filter((d) => d.kind === 'videoinput').length : 0;
        this.speakers = 'setSinkId' in HTMLMediaElement.prototype ? devices.filter((d) => d.kind === 'audiooutput').map((d) => ({ id: d.deviceId, label: d.label })) : [];
    },
    showLocal() {
        if (this.$refs.localVideo) {
            const track = this.zoomed?.track;
            this.$refs.localVideo.srcObject = track ? new MediaStream([track]) : this.localStream;
        }
    },
    // The agent's own picture big and the customer's small, or back. Only this screen changes.
    swapViews() {
        'use strict';
        this.selfBig = !this.selfBig;
        this.$refs.callWindow.style.translate = '';
    },
    // What the customer receives: the camera, or the zoomed part of it.
    outgoingVideo() {
        return this.zoomed?.track || this.localStream?.getVideoTracks()[0];
    },
    async sendVideo() {
        'use strict';
        this.showLocal();
        await this.pc?.getSenders().find((s) => s.track?.kind === 'video')?.replaceTrack(this.outgoingVideo());
    },
    setZoom(value) {
        'use strict';
        this.zoom = Math.round(Math.min(Math.max(value, 1), MAX_ZOOM) * 100) / 100;
        this.panZoom(0, 0);
        if (this.zoom > 1 && !this.zoomed) {
            this.startZoom();
        } else if (this.zoom === 1 && this.zoomed) {
            this.stopZoom();
            this.sendVideo().catch(() => {});
        }
    },
    // Moves the zoomed part by a share of the whole picture, never past its edge.
    panZoom(x, y) {
        'use strict';
        const edge = 0.5 / this.zoom;
        this.panX = Math.min(Math.max(this.panX + x, edge), 1 - edge);
        this.panY = Math.min(Math.max(this.panY + y, edge), 1 - edge);
    },
    // Not every camera can zoom, so the chosen part is drawn on a canvas and that is sent.
    startZoom() {
        'use strict';
        const camera = this.localStream?.getVideoTracks()[0];
        if (!camera) {
            this.zoom = 1;
            return;
        }
        const video = document.createElement('video');
        const canvas = document.createElement('canvas');
        const pen = canvas.getContext('2d');
        this.zoomed = { video, track: null, timer: null };
        // Read back: Alpine hands out its own wrapper, and only that one compares equal later.
        const job = this.zoomed;
        const draw = () => {
            const { videoWidth: width, videoHeight: height } = video;
            if (!width) {
                return;
            }
            // A phone that is turned changes the size of its picture.
            if (canvas.width !== width || canvas.height !== height) {
                canvas.width = width;
                canvas.height = height;
            }
            const w = width / this.zoom;
            const h = height / this.zoom;
            pen.drawImage(video, this.panX * width - w / 2, this.panY * height - h / 2, w, h, 0, 0, width, height);
        };
        video.muted = true;
        video.playsInline = true;
        // The customer keeps the camera until the first zoomed picture is ready.
        video.onloadeddata = () => {
            if (this.zoomed !== job || job.track) {
                return;
            }
            draw();
            job.track = canvas.captureStream(30).getVideoTracks()[0];
            job.timer = setInterval(draw, 33);
            this.sendVideo().catch(() => {});
        };
        video.srcObject = new MediaStream([camera]);
        video.play().catch(() => {});
    },
    stopZoom() {
        'use strict';
        const job = this.zoomed;
        this.zoomed = null;
        this.zoom = 1;
        this.panX = 0.5;
        this.panY = 0.5;
        if (job) {
            clearInterval(job.timer);
            job.track?.stop();
            job.video.srcObject = null;
        }
    },
    wheelZoom(event) {
        'use strict';
        if (this.selfBig && this.callSize === 'open' && !this.switching) {
            event.preventDefault();
            this.setZoom(this.zoom * Math.exp(-event.deltaY / 300));
        }
    },
    // One finger or the mouse moves the zoomed picture; two fingers zoom it.
    zoomGesture(event) {
        'use strict';
        fingers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        if (fingers.size > 1) {
            return;
        }
        const spread = () => {
            const [a, b] = [...fingers.values()];
            return Math.hypot(a.x - b.x, a.y - b.y) || 1;
        };
        const move = (e) => {
            const last = fingers.get(e.pointerId);
            if (!last) {
                return;
            }
            const before = fingers.size === 2 ? spread() : 0;
            fingers.set(e.pointerId, { x: e.clientX, y: e.clientY });
            if (before) {
                if (!this.switching) {
                    this.setZoom(this.zoom * (spread() / before));
                }
                return;
            }
            const { clientWidth, clientHeight, videoWidth, videoHeight } = this.$refs.localVideo;
            if (videoWidth) {
                const scale = Math.min(clientWidth / videoWidth, clientHeight / videoHeight) * this.zoom;
                this.panZoom((last.x - e.clientX) / (videoWidth * scale), (last.y - e.clientY) / (videoHeight * scale));
            }
        };
        const stop = (e) => {
            fingers.delete(e.pointerId);
            if (!fingers.size) {
                window.removeEventListener('pointermove', move);
                window.removeEventListener('pointerup', stop);
                window.removeEventListener('pointercancel', stop);
            }
        };
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', stop);
        window.addEventListener('pointercancel', stop);
    },
    playRemote() {
        'use strict';
        this.$refs.remoteVideo?.play().then(() => {
            this.needsTap = false;
        }).catch((e) => {
            this.needsTap = e?.name === 'NotAllowedError';
        });
    },
    signal(type, payload) {
        return this.call ? this.post(this.callUrl('/signal'), { type, payload }) : Promise.resolve();
    },
    // Every connection is new, also after a break: whichever side reloaded, both start clean.
    async connectPeer() {
        'use strict';
        this.pc?.close();
        const pc = new RTCPeerConnection({ iceServers: this.call.ice_servers || [] });
        this.pc = pc;
        this.pendingCandidates = [];
        this.offeredAt = Date.now();
        this.restartAsked = false;
        [...(this.localStream?.getAudioTracks() || []), this.outgoingVideo()].filter(Boolean).forEach((track) => pc.addTrack(track, this.localStream));
        if (this.call.media === 'video' && !this.localStream?.getVideoTracks().length) {
            pc.addTransceiver('video', { direction: 'recvonly' });
        }
        pc.ontrack = (event) => {
            const el = this.$refs.remoteVideo;
            if (this.pc === pc && el && el.srcObject !== event.streams[0]) {
                el.srcObject = event.streams[0];
                this.playRemote();
            }
        };
        // The customer's browser can only use an address after it has the offer.
        let announce;
        const offered = new Promise((resolve) => {
            announce = resolve;
        });
        pc.onicecandidate = (event) => {
            if (event.candidate) {
                offered.then(() => this.pc === pc && this.signal('candidate', event.candidate.toJSON())).catch(() => {});
            }
        };
        const offer = await pc.createOffer();
        await pc.setLocalDescription(offer);
        if (this.pc !== pc) {
            return;
        }
        await this.signal('offer', { type: offer.type, sdp: offer.sdp });
        announce();
    },
    async onCallState(state) {
        'use strict';
        if (this.call.status === 'accepted' && state.status === 'ringing') {
            return;
        }
        this.call = { ...this.call, ...state };
        if (state.status === 'accepted' && this.call.outgoing && !this.pc) {
            await this.connectPeer().catch((e) => {
                this.callNote = e.message || String(e);
            });
        } else if (['declined', 'missed', 'ended'].includes(state.status)) {
            this.callNote = labels[`call_${state.status}`] || state.status;
            this.cleanupCall();
            this.loadChat();
        }
    },
    async onSignal(type, payload) {
        'use strict';
        const pc = this.pc;
        if (type === 'restart') {
            this.restartAsked = true;
            return;
        }
        if (!pc) {
            return;
        }
        try {
            if (type === 'answer' && pc.signalingState === 'have-local-offer') {
                await pc.setRemoteDescription(payload);
                for (const candidate of this.pendingCandidates.splice(0)) {
                    await pc.addIceCandidate(candidate).catch(() => {});
                }
            } else if (type === 'candidate') {
                if (pc.remoteDescription) {
                    await pc.addIceCandidate(payload);
                } else {
                    this.pendingCandidates.push(payload);
                }
            }
        } catch {
            // A bad candidate must not end the call.
        }
    },
    hangUp() {
        'use strict';
        if (this.call) {
            this.post(this.callUrl('/end'), {}).catch(() => {});
        }
        this.cleanupCall();
    },
    toggleMute() {
        this.muted = !this.muted;
        this.localStream?.getAudioTracks().forEach((t) => {
            t.enabled = !this.muted;
        });
    },
    toggleCamera() {
        this.cameraOff = !this.cameraOff;
        this.localStream?.getVideoTracks().forEach((t) => {
            t.enabled = !this.cameraOff;
        });
        if (this.cameraOff) {
            this.selfBig = false;
            this.setZoom(1);
        }
    },
    // Front to back on a phone; the next camera on a computer.
    async switchCamera() {
        'use strict';
        const old = this.localStream?.getVideoTracks()[0];
        if (!old || this.switching) {
            return;
        }
        this.switching = true;
        this.setZoom(1);
        const { facingMode, deviceId } = old.getSettings();
        try {
            const devices = (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'videoinput');
            const next = devices[(devices.findIndex((d) => d.deviceId === deviceId) + 1) % devices.length];
            // Most phones allow one open camera at a time.
            old.stop();
            const wanted = facingMode ? { facingMode: facingMode === 'user' ? 'environment' : 'user' } : { deviceId: { exact: next.deviceId } };
            const stream = await navigator.mediaDevices.getUserMedia({ video: { ...wanted, ...SHARP } })
                .catch(() => navigator.mediaDevices.getUserMedia({ video: { deviceId } }));
            const track = stream.getVideoTracks()[0];
            if (!this.localStream) {
                track.stop();
                return;
            }
            track.enabled = !this.cameraOff;
            this.localStream = new MediaStream([...this.localStream.getAudioTracks(), track]);
            this.mirrored = track.getSettings().facingMode !== 'environment';
            await this.sendVideo();
        } catch (e) {
            this.callNote = this.mediaError(e);
        } finally {
            this.switching = false;
        }
    },
    async switchSpeaker() {
        'use strict';
        const next = this.speakers[(this.speakers.findIndex((s) => s.id === this.speaker) + 1) % this.speakers.length];
        try {
            await this.$refs.remoteVideo.setSinkId(next.id);
            this.speaker = next.id;
            this.callNote = next.label;
        } catch {
            // The device was unplugged; the sound stays where it was.
        }
    },
    resizeCall(size) {
        'use strict';
        this.callSize = size;
        this.$refs.callWindow.style.translate = '';
    },
    // The floating window follows the finger or mouse and stays on the screen.
    dragCall(event) {
        'use strict';
        const box = this.$refs.callWindow;
        if (this.selfBig && this.callSize === 'open' && event.currentTarget.contains(this.$refs.localVideo)) {
            if (!event.target.closest('button')) {
                this.zoomGesture(event);
            }
            return;
        }
        if (event.target.closest('button') || (this.callSize === 'open' && this.call.media === 'video' && window.innerWidth < 640)) {
            return;
        }
        const [left = 0, top = 0] = (box.style.translate || '0 0').split(' ').map(parseFloat);
        const start = box.getBoundingClientRect();
        const move = (e) => {
            const x = Math.min(Math.max(e.clientX - event.clientX, -start.left), window.innerWidth - start.right);
            const y = Math.min(Math.max(e.clientY - event.clientY, -start.top), window.innerHeight - start.bottom);
            box.style.translate = `${left + x}px ${top + y}px`;
        };
        const stop = () => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', stop);
            window.removeEventListener('pointercancel', stop);
        };
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', stop);
        window.addEventListener('pointercancel', stop);
    },
    cleanupCall() {
        'use strict';
        this.pc?.close();
        this.pc = null;
        this.stopZoom();
        this.selfBig = false;
        this.localStream?.getTracks().forEach((t) => t.stop());
        this.localStream = null;
        this.pendingCandidates = [];
        clearInterval(this.callTimer);
        this.callTimer = null;
        this.callSocket?.();
        this.callSocket = null;
        window.removeEventListener('beforeunload', this.leaving);
        if (this.call) {
            saveCall(null);
        }
        this.call = null;
        this.callSeconds = 0;
        this.connectedAt = 0;
        this.lostAt = 0;
        this.reconnecting = false;
        this.needsTap = false;
        this.muted = false;
        this.cameraOff = false;
    },
});
