import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/**
 * Sistema de diseño: todos los colores salen de variables CSS (resources/css/app.css)
 * para que el modo claro y el oscuro usen exactamente las mismas clases.
 */
const token = (name) => `rgb(var(--c-${name}) / <alpha-value>)`;
const tone = (name) => ({
    DEFAULT: token(name),
    soft: token(`${name}-soft`),
    fg: token(`${name}-fg`),
});

/** @type {import('tailwindcss').Config} */
export default {
    darkMode: 'class',

    content: [
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.vue',
        './resources/js/**/*.js',
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ['Inter', ...defaultTheme.fontFamily.sans],
                mono: ['"JetBrains Mono"', ...defaultTheme.fontFamily.mono],
            },
            colors: {
                canvas: token('canvas'),
                surface: token('surface'),
                subtle: token('subtle'),
                line: { DEFAULT: token('line'), strong: token('line-strong') },
                fg: { DEFAULT: token('fg'), muted: token('fg-muted'), subtle: token('fg-subtle') },
                primary: { ...tone('primary'), hover: token('primary-hover') },
                success: tone('success'),
                warning: tone('warning'),
                danger: tone('danger'),
                info: tone('info'),
                accent: tone('accent'),
                sidebar: { DEFAULT: token('sidebar'), fg: token('sidebar-fg'), muted: token('sidebar-muted'), active: token('sidebar-active') },
                bubble: { in: token('bubble-in'), out: token('bubble-out'), chat: token('chat-bg') },
                overlay: token('overlay'),
            },
            borderRadius: {
                DEFAULT: '0.5rem',
            },
            fontSize: {
                '2xs': ['0.6875rem', { lineHeight: '1rem' }],
            },
            boxShadow: {
                card: '0 1px 2px 0 rgb(0 0 0 / 0.04), 0 1px 3px 0 rgb(0 0 0 / 0.04)',
                pop: '0 10px 30px -10px rgb(0 0 0 / 0.25), 0 4px 10px -4px rgb(0 0 0 / 0.1)',
            },
            ringColor: {
                DEFAULT: token('primary'),
            },
        },
    },

    plugins: [forms],
};
