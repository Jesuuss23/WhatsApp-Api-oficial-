<?php

return [
    // Disco de Laravel donde se guardan las copias. Para que sirvan ante la
    // pérdida del VPS, usa uno fuera del servidor ("s3" con cualquier
    // almacenamiento compatible: AWS, Backblaze B2, Wasabi, DigitalOcean Spaces).
    'disk' => env('BACKUP_DISK', 'backups'),

    // Carpeta dentro del disco.
    'folder' => env('BACKUP_FOLDER', 'whatsapp-crm'),

    // Días que se conservan las copias. Las más antiguas se borran solas.
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),

    // Carpetas de archivos que entran en la copia (relativas a storage/app).
    'paths' => ['public', 'private'],

    // Carpetas que nunca entran (temporales y las propias copias locales).
    'exclude' => ['private/backups', 'private/livewire-tmp', 'private/tmp'],

    // Programas externos (en Ubuntu vienen con mysql-client y tar).
    'mysqldump' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
    'mysql' => env('BACKUP_MYSQL', 'mysql'),
    'tar' => env('BACKUP_TAR', 'tar'),

    // Base vacía para la prueba mensual de restauración. Vacío = solo se
    // revisa que el archivo esté completo, sin restaurarlo.
    'verify_database' => env('BACKUP_VERIFY_DATABASE'),

    'timeout' => (int) env('BACKUP_TIMEOUT', 1800),
];
