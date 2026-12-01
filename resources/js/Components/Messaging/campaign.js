export const statusTone = {
    draft: 'neutral',
    scheduled: 'info',
    sending: 'primary',
    paused: 'warning',
    completed: 'success',
    cancelled: 'danger',
};

export const pct = (part, total) => (total ? Math.round((part / total) * 100) : 0);
