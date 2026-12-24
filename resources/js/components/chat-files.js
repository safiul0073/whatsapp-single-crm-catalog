// Getting photos and voice messages ready to send in a chat.

const PHOTO_EDGE = 1920;
const PHOTO_BYTES = 1500000;

// Phone photos are often over the upload limit, so large ones are resized first. Anything the
// browser cannot read as a picture is sent as it is, and the server decides.
export async function shrinkPhoto(file) {
    'use strict';
    if (!file.type.startsWith('image/') || file.type === 'image/gif' || typeof createImageBitmap === 'undefined') {
        return file;
    }
    try {
        const picture = await createImageBitmap(file);
        const scale = Math.min(1, PHOTO_EDGE / Math.max(picture.width, picture.height));
        if (scale === 1 && file.size <= PHOTO_BYTES && /^image\/(jpeg|png|webp)$/.test(file.type)) {
            picture.close();
            return file;
        }
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(picture.width * scale);
        canvas.height = Math.round(picture.height * scale);
        const context = canvas.getContext('2d');
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(picture, 0, 0, canvas.width, canvas.height);
        picture.close();
        const blob = await new Promise((resolve) => {
            canvas.toBlob(resolve, 'image/jpeg', 0.85);
        });
        return blob ? new File([blob], `${file.name.replace(/\.[^.]+$/, '') || 'photo'}.jpg`, { type: 'image/jpeg' }) : file;
    } catch {
        return file;
    }
}

export const canRecord = () => Boolean(navigator.mediaDevices?.getUserMedia) && typeof MediaRecorder !== 'undefined';

// Starts recording and returns stop(), which gives the finished file, and cancel().
export async function recordVoice() {
    'use strict';
    const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    const type = ['audio/webm;codecs=opus', 'audio/mp4'].find((t) => MediaRecorder.isTypeSupported(t));
    const recorder = new MediaRecorder(stream, type ? { mimeType: type } : undefined);
    const parts = [];
    recorder.ondataavailable = (event) => event.data.size && parts.push(event.data);
    const finished = new Promise((resolve) => {
        recorder.onstop = () => {
            stream.getTracks().forEach((track) => track.stop());
            const mime = (recorder.mimeType || type || 'audio/webm').split(';')[0];
            resolve(new File(parts, `voice.${mime === 'audio/mp4' ? 'm4a' : 'webm'}`, { type: mime }));
        };
    });
    recorder.start();
    const stop = () => {
        if (recorder.state !== 'inactive') {
            recorder.stop();
        }
        return finished;
    };
    return { stop, cancel: stop };
}
