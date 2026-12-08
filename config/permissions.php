<?php

/*
|--------------------------------------------------------------------------
| Permisos por rol
|--------------------------------------------------------------------------
|
| Cada permiso indica qué roles (por nombre, tabla `roles`) pueden usarlo.
| El rol definido en `super_role` (Superadministrador) tiene acceso total
| sin necesidad de aparecer en la lista. «Administrador» lleva la gestión
| diaria; lo crítico (conexiones, seguridad, datos, sistema) queda solo
| para el Superadministrador. Las rutas usan el middleware `can:<permiso>` y el
| menú del panel recibe la lista de permisos del usuario.
|
*/

return [

    'super_role' => 'Superadministrador',

    // Gestión diaria: no puede crear ni editar administradores (ver User::manageableRoles).
    'admin_role' => 'Administrador',

    'abilities' => [
        // Atención al cliente
        'chat'                 => ['Administrador', 'Supervisor', 'Asesor'],
        'orders'               => ['Administrador', 'Supervisor', 'Asesor'],
        'alerts'               => ['Administrador', 'Supervisor', 'Asesor'],
        'files'                => ['Administrador', 'Supervisor', 'Asesor'],
        'chat.routing'         => ['Administrador', 'Supervisor'],
        // WhatsApp personal por QR: vincular números propios y usar los asignados.
        'personal_whatsapp'    => ['Administrador', 'Supervisor', 'Asesor'],
        // Telefonía (si el módulo está activo): ver el historial de llamadas.
        'calls'                => ['Administrador', 'Supervisor', 'Asesor'],
        // Escuchar las grabaciones de cualquier llamada (sin esto, solo las que uno atendió).
        'calls.recordings'     => ['Administrador', 'Supervisor'],

        // Logística
        'delivery'             => ['Administrador', 'Supervisor', 'Repartidor'],
        'delivery.settle'      => ['Administrador', 'Supervisor'],

        // Catálogo
        'products.manage'      => ['Administrador', 'Supervisor', 'Almacén'],

        // Gestión diaria
        'reports'              => ['Administrador', 'Supervisor'],
        'audit'                => ['Administrador', 'Supervisor'], // resúmenes diarios y desempeño por operador
        'audit.manage'         => [], // activar los resúmenes con IA, modelo y re-ejecutar
        'payments'             => ['Administrador', 'Supervisor'],
        'ai.manage'            => ['Administrador', 'Supervisor'],
        'automations.manage'   => ['Administrador', 'Supervisor'],
        'tags.manage'          => ['Administrador', 'Supervisor'],
        'quick-replies.manage' => ['Administrador', 'Supervisor'],
        'campaigns.manage'     => ['Administrador', 'Supervisor'],
        'alerts.manage'        => ['Administrador'],
        'users.manage'         => ['Administrador'], // equipo: no puede tocar administradores

        // Solo Superadministrador: accesos críticos y configuración global
        'admins.manage'        => [], // crear y editar Administradores y Superadministradores
        'catalog.manage'       => [], // credenciales del catálogo externo y del sistema de pedidos
        'contacts.export'      => [], // sacar datos de clientes del sistema
        'payments.manage'      => [], // llaves de Culqi
        'privacy.manage'       => [],
        'system.manage'        => [],
        'storage.manage'       => [], // conexiones S3 / R2
        'api.manage'           => [], // tokens de la API pública y webhooks salientes
        'whatsapp.manage'      => [],
        'personal_whatsapp.manage' => [], // servidor Evolution (URL y API key)
        'telephony.manage'     => [], // cuenta de Twilio y números conectados
        'google_contacts.manage' => [], // cuenta de Google que recibe los contactos
    ],

];
