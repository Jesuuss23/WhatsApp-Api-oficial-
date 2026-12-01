<?php

namespace App\Services\Orders;

use RuntimeException;

/** No alcanza el stock para el pedido. El mensaje es legible para la IA y el panel. */
class InsufficientStock extends RuntimeException {}
