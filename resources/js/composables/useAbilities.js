import { usePage } from '@inertiajs/vue3';

/**
 * Permisos del usuario actual, compartidos por el servidor (config/permissions.php).
 * Solo controla qué se muestra: el servidor vuelve a comprobar cada acción.
 */
export function useAbilities() {
    const page = usePage();
    const abilities = () => page.props.auth?.abilities ?? [];

    const can = (ability) => abilities().includes(ability);
    const hasAny = (list) => list.some((ability) => can(ability));

    return { can, hasAny };
}
