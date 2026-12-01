import { ref } from 'vue';

/** Tema del panel: 'light', 'dark' o 'system' (sigue al sistema operativo). */
const theme = ref(read());
const media = typeof window !== 'undefined' ? window.matchMedia('(prefers-color-scheme: dark)') : null;

function read() {
    try {
        return localStorage.getItem('theme') || 'system';
    } catch {
        return 'system';
    }
}

function apply() {
    const dark = theme.value === 'dark' || (theme.value === 'system' && media?.matches);
    document.documentElement.classList.toggle('dark', !!dark);
}

media?.addEventListener('change', () => theme.value === 'system' && apply());

export function useTheme() {
    function setTheme(value) {
        theme.value = value;
        try {
            localStorage.setItem('theme', value);
        } catch {
            /* modo privado */
        }
        apply();
    }

    function cycle() {
        setTheme({ light: 'dark', dark: 'system', system: 'light' }[theme.value] || 'light');
    }

    return { theme, setTheme, cycle };
}
