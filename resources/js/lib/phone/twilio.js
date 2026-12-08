import { Device } from '@twilio/voice-sdk';

/**
 * Teléfono web con el Voice SDK de Twilio. Se registra con el token del agente
 * y entrega cada llamada entrante con la interfaz común del teléfono.
 */
export async function start({ token, onIncoming, onError, refreshToken }) {
    const device = new Device(token, {
        closeProtection: 'Tienes una llamada en curso. Si sales, se cortará.',
        allowIncomingWhileBusy: true,
    });

    device.on('error', (e) => onError(e?.message || 'Error del teléfono'));
    device.on('incoming', (call) => onIncoming(wrap(call)));
    device.on('tokenWillExpire', async () => {
        try {
            device.updateToken(await refreshToken());
        } catch {
            onError('No se pudo renovar la conexión del teléfono.');
        }
    });

    await device.register();

    return { destroy: () => device.destroy() };
}

function wrap(call) {
    const ends = [];
    let done = false;
    const end = () => {
        if (done) return;
        done = true;
        ends.forEach((f) => f());
    };
    ['disconnect', 'cancel', 'reject', 'error'].forEach((ev) => call.on(ev, end));

    return {
        from: call.parameters?.From || '',
        accept: () => call.accept(),
        reject: () => call.reject(),
        hangup: () => call.disconnect(),
        mute: (on) => call.mute(on),
        digits: (d) => call.sendDigits(d),
        onEnd: (f) => ends.push(f),
    };
}
