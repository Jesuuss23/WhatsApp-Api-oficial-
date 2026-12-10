<?php

namespace App\Support\Showcase;

/**
 * Nombres, direcciones y frases para llenar el CRM con datos que se ven reales
 * (Lima, clientes de delivery por WhatsApp).
 */
final class ShowcaseText
{
    public const FIRST_F = ['María', 'Rosa', 'Carmen', 'Lucía', 'Ana', 'Patricia', 'Milagros', 'Giovanna', 'Karina', 'Elizabeth', 'Fiorella', 'Diana', 'Claudia', 'Jessica', 'Silvia', 'Mónica', 'Gabriela', 'Pamela', 'Yessenia', 'Lourdes', 'Flor', 'Maribel', 'Roxana', 'Katherine', 'Sandra', 'Liliana', 'Vanessa', 'Gladys', 'Teresa', 'Mercedes', 'Natalia', 'Angie', 'Sofía', 'Camila', 'Daniela', 'Paola', 'Verónica', 'Susana', 'Nelly', 'Erika'];

    public const FIRST_M = ['José', 'Luis', 'Carlos', 'Juan', 'Jorge', 'Miguel', 'César', 'Víctor', 'Ricardo', 'Fernando', 'Raúl', 'Manuel', 'Alberto', 'Óscar', 'Eduardo', 'Hugo', 'Pedro', 'Renzo', 'Christian', 'Giancarlo', 'Martín', 'Diego', 'Julio', 'Walter', 'Edwin', 'Franco', 'Gustavo', 'Iván', 'Rodrigo', 'Álvaro', 'Kevin', 'Brayan', 'Jhon', 'Wilmer', 'Percy', 'Alonso', 'Sebastián', 'Mario', 'Henry', 'Elmer'];

    public const LAST = ['Quispe', 'Flores', 'Sánchez', 'Rodríguez', 'García', 'Rojas', 'Mamani', 'Huamán', 'Chávez', 'Torres', 'Ramírez', 'Mendoza', 'Vásquez', 'Castillo', 'Espinoza', 'Díaz', 'Gutiérrez', 'Ramos', 'Pérez', 'López', 'Cruz', 'Salazar', 'Vargas', 'Romero', 'Cárdenas', 'Paredes', 'Ccori', 'Condori', 'Villanueva', 'Alvarado', 'Aguilar', 'Herrera', 'Medina', 'Silva', 'Córdova', 'Zapata', 'Gonzales', 'Cáceres', 'Palomino', 'Tello', 'Valverde', 'Bustamante', 'Ríos', 'Campos', 'Delgado', 'Navarro', 'Benites', 'Ruiz', 'Lozano', 'Pacheco'];

    public const BUSINESSES = ['Restaurante El Sabor Norteño', 'Pollería Don Lucho', 'Bodega Santa Rosa', 'Cevichería Mar Azul', 'Minimarket La Esquina', 'Chifa Hong Kong', 'Picantería Doña Juana', 'Menú Casero Mamá Lucha', 'Cafetería Dulce Aroma', 'Juguería Los Andes', 'Restaurante Sabores del Perú', 'Bodega Don Pepe', 'Sanguchería La Lucha Criolla', 'Market Express', 'Catering Delicias'];

    /** Distritos de Lima con su centro aproximado. */
    public const DISTRICTS = [
        'Miraflores' => [-12.1211, -77.0297], 'San Isidro' => [-12.0977, -77.0365], 'Santiago de Surco' => [-12.1459, -76.9915],
        'La Molina' => [-12.0833, -76.9366], 'San Borja' => [-12.1078, -77.0003], 'Barranco' => [-12.1494, -77.0218],
        'Jesús María' => [-12.0766, -77.0480], 'Lince' => [-12.0857, -77.0367], 'Magdalena del Mar' => [-12.0911, -77.0700],
        'Pueblo Libre' => [-12.0750, -77.0628], 'San Miguel' => [-12.0772, -77.0897], 'Los Olivos' => [-11.9925, -77.0700],
        'San Juan de Lurigancho' => [-11.9811, -77.0060], 'Ate' => [-12.0256, -76.9180], 'Chorrillos' => [-12.1694, -77.0189],
        'Surquillo' => [-12.1125, -77.0189], 'Breña' => [-12.0592, -77.0500], 'Cercado de Lima' => [-12.0464, -77.0428],
        'La Victoria' => [-12.0683, -77.0300], 'San Martín de Porres' => [-12.0280, -77.0870], 'Callao' => [-12.0566, -77.1181],
        'Rímac' => [-12.0333, -77.0333], 'Independencia' => [-11.9900, -77.0500], 'Comas' => [-11.9447, -77.0511],
    ];

    /** Zonas de reparto (si el negocio todavía no tiene). */
    public const ZONES = [
        ['Zona 1 · Lima Moderna', ['Miraflores', 'San Isidro', 'Surquillo', 'Barranco', 'Lince', 'San Borja'], 8, 150, '30 a 60 min'],
        ['Zona 2 · Lima Centro y Sur', ['Santiago de Surco', 'La Molina', 'Jesús María', 'Magdalena del Mar', 'Pueblo Libre', 'San Miguel', 'Cercado de Lima', 'Breña', 'La Victoria'], 12, 200, '45 a 90 min'],
        ['Zona 3 · Lima Norte, Este y Callao', ['Los Olivos', 'San Martín de Porres', 'San Juan de Lurigancho', 'Ate', 'Chorrillos', 'Comas', 'Callao', 'Independencia', 'Rímac'], 15, 250, '60 a 120 min'],
    ];

    public const STREETS = ['Av. Benavides', 'Av. Larco', 'Calle Los Pinos', 'Av. Javier Prado Este', 'Jr. Huiracocha', 'Av. Brasil', 'Calle Las Begonias', 'Av. Arequipa', 'Jr. Cusco', 'Av. Primavera', 'Calle Los Cedros', 'Av. La Marina', 'Av. Universitaria', 'Jr. Ica', 'Av. Angamos Este', 'Calle Schell', 'Av. Salaverry', 'Av. Próceres de la Independencia', 'Av. Tomás Marsano', 'Calle Las Gardenias', 'Av. Los Precursores', 'Jr. Moquegua', 'Av. El Sol', 'Av. Naranjal', 'Calle Alcanfores', 'Av. San Felipe', 'Av. Faucett', 'Av. Túpac Amaru', 'Av. Grau', 'Calle Bolognesi'];

    public const REFERENCES = ['Frente al parque', 'Al costado de la farmacia Inkafarma', 'Edificio de rejas negras, dpto. 302', 'Casa de dos pisos color crema', 'A media cuadra del mercado', 'Frente al colegio', 'Al lado de la bodega', 'Portón verde', 'Cerca al grifo Primax', 'Condominio, torre B', 'Esquina con la panadería', 'Frente a la comisaría', 'Tocar el timbre del 2do piso', 'Al costado del Tambo', 'Detrás de la iglesia'];

    public const QUICK_REPLIES = [
        ['Bienvenida', 'saludo', '¡Hola! Gracias por escribirnos 😊 ¿En qué te podemos ayudar hoy?'],
        ['Bienvenida', 'horario', 'Atendemos de lunes a sábado de 8:00 a.m. a 9:00 p.m. y domingos de 9:00 a.m. a 3:00 p.m.'],
        ['Pedidos', 'datos', 'Para registrar tu pedido necesito: nombre completo, dirección con referencia y distrito. 📍'],
        ['Pedidos', 'confirmado', '¡Listo! Tu pedido quedó registrado. Te avisaremos cuando el repartidor esté en camino 🛵'],
        ['Pagos', 'pago', 'Puedes pagar por Yape, Plin, transferencia o en efectivo al recibir. Envíanos la captura del pago, por favor.'],
        ['Delivery', 'salidas', 'Tenemos dos salidas de reparto: 10:00 a.m. (pedidos hasta 9:30) y 3:00 p.m. (pedidos hasta 1:30).'],
        ['Delivery', 'enruta', 'Tu pedido ya está en ruta 🛵 Te escribiremos cuando el repartidor esté cerca.'],
        ['Postventa', 'gracias', '¡Gracias por tu compra! Si tienes un momento, cuéntanos cómo te fue con el pedido ⭐'],
    ];

    public const TAGS = [
        ['Cliente frecuente', '#16a34a'], ['Mayorista', '#2563eb'], ['Restaurante', '#9333ea'], ['Nuevo', '#0891b2'],
        ['Reclamo', '#dc2626'], ['Pide factura', '#ca8a04'], ['VIP', '#db2777'],
    ];

    public const NOTES = [
        'Prefiere que lo llamen antes de llegar.', 'Pide boleta a nombre de la empresa.', 'Compra cada viernes para su negocio.',
        'El portero recibe los pedidos si no está.', 'Tuvo un reclamo por demora; atender con prioridad.', 'Pago siempre con Yape.',
        'Pide los productos bien empacados, viaja a provincia.', 'Cliente referido por campaña de Facebook.', 'No llamar después de las 8 p.m.',
    ];

    public const INTERNAL = [
        ['Buen día equipo 👋 hoy tenemos campaña activa, atentos a los chats de la mañana.', 'Recibido 👍'],
        ['¿Alguien puede tomar el chat de la señora del pedido de Surco? Estoy con una llamada.', 'Yo lo tomo.'],
        ['Recuerden registrar la dirección con referencia, ayer el repartidor tuvo que llamar a dos clientes.', 'Ok, entendido.'],
        ['La ruta de la tarde ya está completa, los nuevos pedidos van para mañana a las 10.', 'Perfecto, les aviso a los clientes.'],
        ['Kevin ya salió con la ruta de la mañana, son 12 paradas.', '👍'],
        ['Hoy cierre de caja a las 7 p.m., por favor dejen los pedidos contra entrega confirmados.', 'Listo.'],
    ];

    public const CALL_SUMMARIES = [
        'El cliente llamó para hacer un pedido para hoy; se tomaron los datos y se envió el resumen por WhatsApp.',
        'Consulta por el estado de su pedido; se le confirmó que está en la ruta de la tarde.',
        'Preguntó por precios por mayor para su restaurante; quedó en recibir la cotización por WhatsApp.',
        'Reclamo porque el pedido llegó tarde; se ofreció descuento en la próxima compra y quedó conforme.',
        'Consultó si hacemos delivery a su distrito y el costo de envío.',
        'Cambió la dirección de entrega de su pedido de mañana.',
        'Pidió agregar un producto a su pedido antes de la salida de la ruta.',
        'Llamó para confirmar el pago por Yape de su pedido.',
    ];
}
