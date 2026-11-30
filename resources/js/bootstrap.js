import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

/**
 * Token CSRF vigente (cookie XSRF-TOKEN que Laravel renueva en cada respuesta).
 * Se usa en las llamadas con fetch; axios ya lo envía solo.
 */
window.xsrfToken = () => {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
};
