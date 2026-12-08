import { TelnyxRTC } from '@telnyx/webrtc';

/**
 * Teléfono web con el SDK WebRTC de Telnyx. El agente se registra con el token
 * de su credencial SIP; el audio del cliente sale por un <audio> propio.
 */
export async function start({ token, onIncoming, onError }) {
    const audio = document.createElement('audio');
    audio.autoplay = true;
    audio.id = 'telnyx-remote-audio';
    document.body.appendChild(audio);

    const client = new TelnyxRTC({ login_token: token });
    client.remoteElement = audio;
    const known = new Map();

    client.on('telnyx.notification', (n) => {
        if (n?.type !== 'callUpdate' || !n.call) return;
        const call = n.call;
        let w = known.get(call.id);
        if (!w && call.direction === 'inbound' && call.state === 'ringing') {
            w = wrap(call);
            known.set(call.id, w);
            onIncoming(w);
        }
        if (w && ['hangup', 'destroy', 'purge'].includes(call.state)) {
            known.delete(call.id);
            w.end();
        }
    });

    const unload = (e) => {
        if (known.size) {
            e.preventDefault();
            e.returnValue = '';
        }
    };
    window.addEventListener('beforeunload', unload);

    await new Promise((resolve, reject) => {
        client.on('telnyx.ready', resolve);
        client.on('telnyx.error', (e) => {
            reject(e);
            onError(e?.error?.message || e?.message || 'Error del teléfono');
        });
        client.connect();
    });

    return {
        destroy: () => {
            window.removeEventListener('beforeunload', unload);
            client.disconnect();
            audio.remove();
        },
    };
}

function wrap(call) {
    const ends = [];
    let done = false;

    return {
        from: call.options?.remoteCallerNumber || '',
        accept: () => call.answer(),
        reject: () => call.hangup(),
        hangup: () => call.hangup(),
        mute: (on) => (on ? call.muteAudio() : call.unmuteAudio()),
        digits: (d) => call.dtmf(d),
        onEnd: (f) => ends.push(f),
        end() {
            if (done) return;
            done = true;
            ends.forEach((f) => f());
        },
    };
}
