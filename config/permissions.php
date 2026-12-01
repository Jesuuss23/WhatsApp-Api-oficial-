<?php

/*
|--------------------------------------------------------------------------
| Permisos por rol
|--------------------------------------------------------------------------
|
| Cada permiso indica qué roles (por nombre, tabla `roles`) pueden usarlo.
| El rol definido en `super_role` tiene acceso total sin necesidad de
| aparecer en la lista. Las rutas usan el middleware `can:<permiso>` y el
| menú del panel recibe la lista de permisos del usuario.
|
*/

return [

    'super_role' => 'Administrador',

    'abilities' => [
        // Atención al cliente
        'chat'                 => ['Supervisor', 'Asesor'],
        'orders'               => ['Supervisor', 'Asesor'],
        'alerts'               => ['Supervisor', 'Asesor'],
        'files'                => ['Supervisor', 'Asesor'],
        'chat.routing'         => ['Supervisor'],
        // WhatsApp personal por QR: vincular números propios y usar los asignados.
        'personal_whatsapp'    => ['Supervisor', 'Asesor'],

        // Logística
        'delivery'             => ['Supervisor', 'Repartidor'],
        'delivery.settle'      => ['Supervisor'],

        // Catálogo
        'products.manage'      => ['Supervisor', 'Almacén'],

        // Configuración y gestión
        'reports'              => ['Supervisor'],
        'payments'             => ['Supervisor'],
        'ai.manage'            => ['Supervisor'],
        'automations.manage'   => ['Supervisor'],
        'tags.manage'          => ['Supervisor'],
        'quick-replies.manage' => ['Supervisor'],
        'campaigns.manage'     => ['Supervisor'],

        // Solo administrador
        'alerts.manage'        => [],
        'catalog.manage'       => [],
        'contacts.export'      => [],
        'payments.manage'      => [],
        'privacy.manage'       => [],
        'system.manage'        => [],
        'storage.manage'       => [], // conexiones S3 / R2
        'users.manage'         => [],
        'whatsapp.manage'      => [],
        'personal_whatsapp.manage' => [], // servidor Evolution (URL y API key)
    ],

];
