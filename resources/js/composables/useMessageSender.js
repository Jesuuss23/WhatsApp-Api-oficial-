import axios from 'axios';

/**
 * Envío de mensajes del chat con respuesta inmediata y sin duplicados.
 *
 * - Cada mensaje lleva un client_id único: si el usuario pulsa dos veces o la red
 *   reintenta, el servidor devuelve el mismo mensaje en vez de crear otro.
 * - El mensaje aparece al instante como "pendiente" y luego se actualiza con el
 *   estado real (enviado, entregado, leído o "No se envió").
 */
export function useMessageSender(conversationId, messages) {
    const uuid = () =>
        window.crypto?.randomUUID?.() ??
        'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
            const r = (Math.random() * 16) | 0;
            return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16);
        });

    const now = () => {
        const d = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        return {
            time: `${pad(d.getHours())}:${pad(d.getMinutes())}`,
            date: `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`,
            date_label: `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}`,
        };
    };

    function findIndex(data) {
        return messages.value.findIndex(
            (m) => (data.id && m.id === data.id) || (data.client_id && m.client_id === data.client_id),
        );
    }

    /** Inserta o actualiza un mensaje (por id o client_id). */
    function upsert(data) {
        const index = findIndex(data);
        if (index === -1) {
            messages.value.push({ ...data });
            return;
        }
        const current = messages.value[index];
        // Un evento atrasado nunca debe hacer retroceder el estado.
        const rank = { pending: 0, failed: 1, sent: 1, delivered: 2, read: 3 };
        const status =
            data.status && current.status && rank[data.status] < rank[current.status] && data.status !== 'failed'
                ? current.status
                : data.status ?? current.status;
        messages.value[index] = {
            ...current,
            ...data,
            status,
            // Mantener la vista previa local hasta que el servidor dé la URL definitiva.
            attachment: data.attachment ?? current.attachment,
        };
    }

    function applyStatus(data) {
        const index = findIndex(data);
        if (index === -1) return;
        upsert({ ...messages.value[index], ...data });
    }

    async function post(optimistic, formData) {
        try {
            const { data } = await axios.post(route('chat.send', { id: conversationId }), formData);
            upsert({ ...data.message, _local: undefined });
        } catch (error) {
            const status = error.response?.status;
            const serverMessage = error.response?.data?.message;
            upsert({
                client_id: optimistic.client_id,
                status: 'failed',
                error:
                    status === 422
                        ? serverMessage || 'El mensaje no es válido.'
                        : status === 403
                          ? 'No tienes permiso para enviar mensajes.'
                          : 'No se pudo conectar con el servidor. Pulsa reintentar.',
                // Sin respuesta del servidor se reintenta con el mismo client_id (no duplica).
                can_retry: status !== 422 && status !== 403,
                _local: { formData },
            });
        }
    }

    function sendText(text, replyTo = null) {
        const body = (text ?? '').trim();
        if (!body) return;

        const clientId = uuid();
        const optimistic = {
            id: null,
            client_id: clientId,
            body,
            tipo: 'text',
            from: 'agent',
            status: 'pending',
            urls: [],
            attachment: null,
            location: null,
            reply_to: replyTo ? { id: replyTo.id, body: replyTo.body ?? 'Archivo', from: replyTo.from } : null,
            ...now(),
        };
        messages.value.push(optimistic);

        const formData = new FormData();
        formData.append('client_id', clientId);
        formData.append('tipo', 'text');
        formData.append('message', body);
        if (replyTo?.id) formData.append('reply_to', replyTo.id);

        return post(optimistic, formData);
    }

    function sendFile({ file = null, fileUrl = null, tipo, caption = '', replyTo = null }) {
        if (!file && !fileUrl) return;

        const clientId = uuid();
        const previewUrl = file ? URL.createObjectURL(file) : fileUrl;
        const optimistic = {
            id: null,
            client_id: clientId,
            body: caption || null,
            tipo,
            from: 'agent',
            status: 'pending',
            urls: [],
            location: null,
            reply_to: replyTo ? { id: replyTo.id, body: replyTo.body ?? 'Archivo', from: replyTo.from } : null,
            attachment: {
                tipo_archivo: tipo,
                url: previewUrl,
                mime_type: file?.type ?? null,
                filename: file?.name ?? fileUrl?.split('/').pop(),
            },
            ...now(),
        };
        messages.value.push(optimistic);

        const formData = new FormData();
        formData.append('client_id', clientId);
        formData.append('tipo', tipo);
        if (caption) formData.append('message', caption);
        if (file) formData.append('file', file);
        if (fileUrl) formData.append('file_url', fileUrl);
        if (replyTo?.id) formData.append('reply_to', replyTo.id);

        return post(optimistic, formData);
    }

    async function retry(message) {
        if (message.status === 'pending') return;

        upsert({ client_id: message.client_id, id: message.id, status: 'pending', error: null, can_retry: false });

        // Falló antes de llegar al servidor: se reenvía la misma petición (mismo client_id).
        if (!message.id && message._local?.formData) {
            return post(message, message._local.formData);
        }

        try {
            const { data } = await axios.post(route('chat.messages.retry', { message: message.id }));
            upsert(data.message);
        } catch (error) {
            upsert({
                id: message.id,
                client_id: message.client_id,
                status: 'failed',
                error: error.response?.data?.message || 'No se pudo reintentar.',
                can_retry: true,
            });
        }
    }

    return { sendText, sendFile, retry, upsert, applyStatus };
}
