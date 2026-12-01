<?php

return [
    // Peticiones por minuto que puede hacer cada token de la API pública (/api/v1).
    'rate_limit' => (int) env('API_RATE_LIMIT', 120),
];
