import assert from 'node:assert/strict';
import { beforeEach, test } from 'node:test';
import Vue from '@vue/reactivity';
import { liveCall } from '../../resources/js/components/live-call.js';

const track = (kind, name) => ({ kind, name, enabled: true, stopped: false, stop() { this.stopped = true; }, getSettings: () => ({ facingMode: 'user', deviceId: name }) });

class FakeStream {
    constructor(tracks = []) { this.tracks = tracks; }
    getTracks() { return this.tracks; }
    getAudioTracks() { return this.tracks.filter((t) => t.kind === 'audio'); }
    getVideoTracks() { return this.tracks.filter((t) => t.kind === 'video'); }
}

class FakePeer {
    senders = [];
    addTrack(t) { this.senders.push({ track: t, async replaceTrack(next) { this.track = next; } }); }
    getSenders() { return this.senders; }
    async createOffer() { return { type: 'offer', sdp: 'x' }; }
    async setLocalDescription() {}
    close() {}
}

let video;
let drawn;
const listeners = {};

beforeEach(() => {
    drawn = [];
    globalThis.MediaStream = FakeStream;
    globalThis.RTCPeerConnection = FakePeer;
    globalThis.window = {
        addEventListener: (name, fn) => { listeners[name] = fn; },
        removeEventListener: (name) => { delete listeners[name]; },
    };
    globalThis.sessionStorage = { setItem() {}, removeItem() {}, getItem: () => null };
    globalThis.document = {
        createElement: (tag) => tag === 'video'
            ? (video = { videoWidth: 1000, videoHeight: 500, play: async () => {} })
            : { getContext: () => ({ drawImage: (...args) => drawn.push(args) }), captureStream: () => new FakeStream([track('video', 'canvas')]) },
    };
});

const inCall = async () => {
    // Alpine keeps the call in the same kind of wrapper.
    const call = Vue.reactive(liveCall({ url: '/x', labels: {}, connect: () => null }));
    call.$refs = { localVideo: { clientWidth: 500, clientHeight: 250, videoWidth: 1000, videoHeight: 500 }, callWindow: { style: {} } };
    call.post = async () => ({ ok: true });
    call.call = { id: 1, media: 'video', visitor: { id: 1 } };
    call.localStream = new FakeStream([track('audio', 'mic'), track('video', 'camera')]);
    call.cameras = 2;
    await call.connectPeer();
    return call;
};
const sent = (call) => call.pc.getSenders().find((s) => s.track.kind === 'video').track.name;
const zoomTo = (call, value) => {
    call.setZoom(value);
    video.onloadeddata();
};

test('the customer gets the zoomed picture, and the camera again at 1×', async () => {
    const call = await inCall();
    call.setZoom(2);
    assert.equal(sent(call), 'camera');
    video.onloadeddata();
    assert.equal(sent(call), 'canvas');
    assert.deepEqual(drawn[0].slice(1), [250, 125, 500, 250, 0, 0, 1000, 500]);
    assert.equal(call.$refs.localVideo.srcObject.getVideoTracks()[0].name, 'canvas');

    const canvas = call.zoomed.track;
    call.setZoom(1);
    assert.equal(sent(call), 'camera');
    assert.equal(canvas.stopped, true);
    assert.equal(call.localStream.getVideoTracks()[0].stopped, false);
});

test('zoom and movement stay inside the picture', async () => {
    const call = await inCall();
    zoomTo(call, 9);
    assert.equal(call.zoom, 4);
    call.panZoom(5, -5);
    assert.deepEqual([call.panX, call.panY], [0.875, 0.125]);
    call.setZoom(2);
    assert.deepEqual([call.panX, call.panY], [0.75, 0.25]);
    call.setZoom(0);
    assert.deepEqual([call.zoom, call.panX, call.panY], [1, 0.5, 0.5]);
});

test('a drag moves the zoomed picture and two fingers zoom', async () => {
    const call = await inCall();
    zoomTo(call, 2);
    call.zoomGesture({ pointerId: 1, clientX: 100, clientY: 100 });
    listeners.pointermove({ pointerId: 1, clientX: 0, clientY: 100 });
    assert.equal(call.panX, 0.6);
    call.zoomGesture({ pointerId: 2, clientX: 100, clientY: 100 });
    listeners.pointermove({ pointerId: 2, clientX: 150, clientY: 100 });
    assert.equal(call.zoom, 3);
    listeners.pointerup({ pointerId: 1 });
    listeners.pointerup({ pointerId: 2 });
    assert.equal(listeners.pointermove, undefined);
    call.setZoom(1);
});

test('a new connection keeps the zoom', async () => {
    const call = await inCall();
    zoomTo(call, 2);
    await call.connectPeer();
    assert.equal(sent(call), 'canvas');
    assert.equal(call.pc.getSenders().length, 2);
    call.setZoom(1);
});

test('another camera, camera off and hanging up go back to normal', async () => {
    const call = await inCall();
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: { mediaDevices: { enumerateDevices: async () => [], getUserMedia: async () => new FakeStream([track('video', 'back')]) } },
    });
    zoomTo(call, 2);
    await call.switchCamera();
    assert.deepEqual([call.zoom, sent(call)], [1, 'back']);

    call.swapViews();
    zoomTo(call, 2);
    call.toggleCamera();
    assert.deepEqual([call.selfBig, call.zoom, sent(call)], [false, 1, 'back']);

    call.toggleCamera();
    call.swapViews();
    zoomTo(call, 2);
    call.cleanupCall();
    assert.deepEqual([call.selfBig, call.zoom, call.zoomed], [false, 1, null]);
});
