import { NotSupportedError, PasskeyExistsError, ServerError, UserCancelledError } from '@laravel/passkeys';

/** Mensaje en español para un error de llave de acceso. */
export function passkeyMessage(error, fallback) {
    if (!error) return null;
    if (error instanceof UserCancelledError) return 'Se canceló. Vuelve a intentarlo cuando quieras.';
    if (error instanceof NotSupportedError) return 'Este navegador no admite llaves de acceso.';
    if (error instanceof PasskeyExistsError) return 'Esta llave ya está registrada en tu cuenta.';
    if (error instanceof ServerError && error.status === 422) return error.message;
    return fallback;
}
