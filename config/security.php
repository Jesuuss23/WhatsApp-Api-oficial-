<?php

return [
    // Roles que deben usar el segundo factor (código del celular) para entrar.
    // Los demás pueden activarlo desde Mi perfil si quieren.
    'two_factor_roles' => array_filter(explode(',', (string) env('TWO_FACTOR_ROLES', 'Superadministrador,Administrador,Supervisor'))),

    // Nombre que aparece en la app de autenticación (Google Authenticator, etc.).
    'two_factor_issuer' => env('TWO_FACTOR_ISSUER', env('APP_NAME', 'WhatsApp CRM')),

    // Días que un dispositivo marcado «de confianza» entra sin pedir el código
    // del celular. 0 = siempre se pide.
    'trusted_device_days' => (int) env('TRUSTED_DEVICE_DAYS', 30),
];
