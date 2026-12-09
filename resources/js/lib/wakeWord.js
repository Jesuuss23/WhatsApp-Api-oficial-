/**
 * Detección de la palabra clave «Oye <nombre>» sobre el texto que devuelve el
 * reconocimiento de voz del navegador. El reconocedor escribe el nombre de
 * muchas formas (Jesy, Jessi, Yesi, Chesi…), así que se compara por cómo suena.
 */

const TRIGGERS = new Set(['oye', 'oie', 'olle', 'hoye', 'oi', 'hey', 'ey', 'ei', 'hei', 'hola', 'ok', 'okey', 'okay']);

const strip = (s) => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

/** Clave fonética simple del español: Jesy, Jessie, Yessi y Chesi dan «yesi». */
export function phoneticKey(word) {
    return strip(word)
        .replace(/[^a-zñ]/g, '')
        .replace(/ll/g, 'y')
        .replace(/ch/g, 'y')
        .replace(/g(?=[ei])/g, 'y')
        .replace(/j/g, 'y')
        .replace(/h/g, '')
        .replace(/qu/g, 'k')
        .replace(/c(?=[ei])/g, 's')
        .replace(/z/g, 's')
        .replace(/c/g, 'k')
        .replace(/v/g, 'b')
        .replace(/ie$/, 'i')
        .replace(/y$/, 'i')
        .replace(/(.)\1+/g, '$1');
}

function distance(a, b) {
    const d = Array.from({ length: a.length + 1 }, (_, i) => [i, ...Array(b.length).fill(0)]);
    for (let j = 1; j <= b.length; j++) d[0][j] = j;
    for (let i = 1; i <= a.length; i++) {
        for (let j = 1; j <= b.length; j++) {
            d[i][j] = Math.min(d[i - 1][j] + 1, d[i][j - 1] + 1, d[i - 1][j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
        }
    }
    return d[a.length][b.length];
}

function sameName(word, key) {
    const k = phoneticKey(word);
    if (!k) return false;
    return k === key || (key.length >= 4 && distance(k, key) <= 1);
}

/**
 * Busca «oye <nombre>» en el texto. Devuelve null si no está, o
 * { rest } con lo que se dijo después (la pregunta, si vino en la misma frase).
 */
export function matchWake(text, name) {
    const keys = String(name ?? '').split(/\s+/).map(phoneticKey).filter(Boolean);
    if (!keys.length) return null;
    const words = String(text ?? '').trim().split(/\s+/).filter(Boolean);

    for (let i = 0; i + keys.length < words.length; i++) {
        if (!TRIGGERS.has(strip(words[i]).replace(/[^a-z]/g, ''))) continue;
        if (keys.every((key, n) => sameName(words[i + 1 + n], key))) {
            const rest = words.slice(i + 1 + keys.length).join(' ').replace(/^[\s,.:;!¡?¿-]+/, '').trim();
            return { rest };
        }
    }
    return null;
}

/** Cuenta palabras con letras: sirve para saber si la pregunta vino completa. */
export const wordCount = (text) => String(text ?? '').split(/\s+/).filter((w) => /[a-záéíóúñü0-9]/i.test(w)).length;
