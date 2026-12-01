<?php

namespace App\Services\Flows;

use App\Models\Tag;

/**
 * Revisa un grafo antes de publicarlo. Devuelve errores (impiden publicar)
 * y advertencias.
 */
class FlowValidator
{
    /**
     * @return array{errors: list<array{node: ?string, message: string}>, warnings: list<array{node: ?string, message: string}>}
     */
    public function validate(array $graph): array
    {
        $errors = [];
        $warnings = [];
        $err = function (?string $node, string $msg) use (&$errors) { $errors[] = ['node' => $node, 'message' => $msg]; };
        $warn = function (?string $node, string $msg) use (&$warnings) { $warnings[] = ['node' => $node, 'message' => $msg]; };

        $nodes = array_values(array_filter($graph['nodes'] ?? [], 'is_array'));
        $edges = array_values(array_filter($graph['edges'] ?? [], 'is_array'));

        if (count($nodes) > config('flows.limits.max_nodes')) {
            $err(null, 'El flujo tiene demasiados nodos (máximo '.config('flows.limits.max_nodes').').');
        }

        $byId = [];
        foreach ($nodes as $node) {
            $id = (string) ($node['id'] ?? '');
            if ($id === '' || isset($byId[$id])) {
                $err($id ?: null, 'Hay nodos sin identificador o repetidos.');
                continue;
            }
            if (! NodeCatalog::exists((string) ($node['type'] ?? ''))) {
                $err($id, 'Tipo de nodo desconocido: '.($node['type'] ?? ''));
                continue;
            }
            $byId[$id] = $node;
        }

        $triggers = array_filter($byId, fn ($n) => $n['type'] === 'trigger');
        if (count($triggers) !== 1) {
            $err(null, count($triggers) ? 'Solo puede haber un disparador.' : 'Agrega un disparador: indica cuándo empieza el flujo.');
        }

        // Conexiones
        $outgoing = [];
        $usedHandles = [];
        foreach ($edges as $edge) {
            $source = (string) ($edge['source'] ?? '');
            $target = (string) ($edge['target'] ?? '');
            $handle = (string) ($edge['sourceHandle'] ?? 'next') ?: 'next';

            if (! isset($byId[$source], $byId[$target])) {
                $err(null, 'Hay una conexión hacia un nodo que ya no existe.');
                continue;
            }
            if ($byId[$target]['type'] === 'trigger') {
                $err($target, 'Nada puede conectarse hacia el disparador.');
            }
            if ($source === $target) {
                $err($source, 'Un nodo no puede conectarse consigo mismo.');
            }
            if (! in_array($handle, NodeCatalog::outputs($byId[$source]), true)) {
                $err($source, 'Una conexión sale de una opción que ya no existe en «'.NodeCatalog::label($byId[$source]).'».');
            }
            if (isset($usedHandles["{$source}:{$handle}"])) {
                $err($source, 'Cada salida de «'.NodeCatalog::label($byId[$source]).'» puede ir a un solo nodo.');
            }
            $usedHandles["{$source}:{$handle}"] = true;
            $outgoing[$source][] = $target;
        }

        foreach ($byId as $id => $node) {
            foreach ($this->nodeErrors($node) as $message) {
                $err($id, '«'.NodeCatalog::label($node).'»: '.$message);
            }
        }

        if ($trigger = reset($triggers)) {
            if (empty($outgoing[$trigger['id']])) {
                $err($trigger['id'], 'Conecta el disparador con el primer paso.');
            }

            // Nodos a los que nunca se llega.
            $reached = [];
            $stack = [$trigger['id']];
            while ($stack) {
                $id = array_pop($stack);
                if (isset($reached[$id])) {
                    continue;
                }
                $reached[$id] = true;
                array_push($stack, ...($outgoing[$id] ?? []));
            }
            foreach ($byId as $id => $node) {
                if (! isset($reached[$id])) {
                    $warn($id, '«'.NodeCatalog::label($node).'» no está conectado y nunca se ejecutará.');
                }
            }
        }

        if ($cycle = $this->cycleWithoutWait($byId, $outgoing)) {
            $err($cycle, 'Hay un bucle sin espera: el flujo se repetiría sin parar. Agrega un nodo «Esperar» o botones dentro del bucle.');
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /** Busca un ciclo que no pase por ningún nodo que espere. */
    private function cycleWithoutWait(array $byId, array $outgoing): ?string
    {
        $state = [];
        $found = null;

        $visit = function (string $id) use (&$visit, &$state, &$found, $byId, $outgoing) {
            if ($found) {
                return;
            }
            $state[$id] = 1;
            foreach ($outgoing[$id] ?? [] as $next) {
                if (in_array($byId[$next]['type'] ?? '', NodeCatalog::WAITING, true)) {
                    continue;
                }
                if (($state[$next] ?? 0) === 1) {
                    $found = $next;

                    return;
                }
                if (! isset($state[$next])) {
                    $visit($next);
                }
            }
            $state[$id] = 2;
        };

        foreach ($byId as $id => $node) {
            if (! isset($state[$id]) && ! in_array($node['type'], NodeCatalog::WAITING, true)) {
                $visit($id);
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function nodeErrors(array $node): array
    {
        $d = $node['data'] ?? [];
        $blank = fn ($key) => trim((string) ($d[$key] ?? '')) === '';
        $e = [];

        switch ($node['type']) {
            case 'trigger':
                $event = $d['event'] ?? null;
                if (! isset(NodeCatalog::TRIGGERS[$event])) {
                    $e[] = 'elige qué inicia el flujo.';
                    break;
                }
                if ($event === 'keyword' && ! array_filter((array) ($d['keywords'] ?? []), fn ($k) => trim((string) $k) !== '')) {
                    $e[] = 'escribe al menos una palabra clave.';
                }
                if ($event === 'tag_added' && empty($d['tag_ids'])) {
                    $e[] = 'elige al menos una etiqueta.';
                }
                if ($event === 'inactivity' && (int) ($d['hours'] ?? 0) < 1) {
                    $e[] = 'indica las horas de inactividad (mínimo 1).';
                }
                if ($event === 'order_status' && empty($d['statuses'])) {
                    $e[] = 'elige al menos un estado de pedido.';
                }
                if ($event === 'scheduled') {
                    $mode = $d['mode'] ?? 'once';
                    if ($mode === 'once' && empty($d['at'])) {
                        $e[] = 'indica la fecha y hora del envío.';
                    }
                    if ($mode !== 'once' && ! preg_match('/^\d{2}:\d{2}$/', (string) ($d['time'] ?? ''))) {
                        $e[] = 'indica la hora del envío.';
                    }
                    if ($mode === 'weekly' && empty($d['days'])) {
                        $e[] = 'elige los días de la semana.';
                    }
                    if (empty($d['tag_ids'])) {
                        $e[] = 'elige las etiquetas de los contactos que recibirán el envío.';
                    }
                }
                break;

            case 'send_text':
                if ($blank('text')) {
                    $e[] = 'escribe el mensaje.';
                }
                if (mb_strlen((string) ($d['text'] ?? '')) > 4096) {
                    $e[] = 'el mensaje supera 4096 caracteres.';
                }
                break;

            case 'send_template':
                if ($blank('name')) {
                    $e[] = 'elige la plantilla.';
                }
                break;

            case 'send_media':
                if ($blank('path') && $blank('url')) {
                    $e[] = 'sube el archivo.';
                }
                break;

            case 'send_buttons':
                $buttons = (array) ($d['buttons'] ?? []);
                if ($blank('text')) {
                    $e[] = 'escribe el mensaje que acompaña a los botones.';
                }
                if (count($buttons) < 1 || count($buttons) > 3) {
                    $e[] = 'WhatsApp permite de 1 a 3 botones.';
                }
                foreach ($buttons as $b) {
                    $title = trim((string) ($b['title'] ?? ''));
                    if ($title === '' || mb_strlen($title) > 20) {
                        $e[] = 'cada botón necesita un texto de hasta 20 caracteres.';
                        break;
                    }
                }
                break;

            case 'send_list':
                $rows = (array) ($d['rows'] ?? []);
                if ($blank('text')) {
                    $e[] = 'escribe el mensaje de la lista.';
                }
                if (count($rows) < 1 || count($rows) > 10) {
                    $e[] = 'la lista debe tener de 1 a 10 opciones.';
                }
                foreach ($rows as $r) {
                    $title = trim((string) ($r['title'] ?? ''));
                    if ($title === '' || mb_strlen($title) > 24) {
                        $e[] = 'cada opción necesita un texto de hasta 24 caracteres.';
                        break;
                    }
                }
                if (mb_strlen((string) ($d['button'] ?? '')) > 20) {
                    $e[] = 'el texto del botón de la lista admite hasta 20 caracteres.';
                }
                break;

            case 'wait':
                if ((int) ($d['amount'] ?? 0) < 1) {
                    $e[] = 'indica cuánto esperar.';
                }
                break;

            case 'add_tag':
            case 'remove_tag':
                if (empty($d['tag_id']) || ! Tag::whereKey($d['tag_id'])->exists()) {
                    $e[] = 'elige una etiqueta existente.';
                }
                break;

            case 'assign_agent':
                if (($d['mode'] ?? 'user') === 'user' && empty($d['user_id'])) {
                    $e[] = 'elige el asesor.';
                }
                break;

            case 'set_status':
                $target = $d['target'] ?? 'conversation';
                $allowed = array_keys(config($target === 'order' ? 'flows.order_statuses' : 'flows.conversation_statuses'));
                if (! in_array($d['value'] ?? null, $allowed, true)) {
                    $e[] = 'elige el nuevo estado.';
                }
                break;

            case 'create_alert':
                if ($blank('title')) {
                    $e[] = 'escribe el título de la alerta.';
                }
                break;

            case 'http_request':
                if (! preg_match('#^https?://#i', (string) ($d['url'] ?? ''))) {
                    $e[] = 'escribe una URL que empiece con https://.';
                }
                break;

            case 'condition':
                if (empty($d['rules'])) {
                    $e[] = 'agrega al menos una regla.';
                }
                break;

            case 'switch':
                if ($blank('field') || empty($d['cases'])) {
                    $e[] = 'elige el dato a comparar y agrega al menos una ruta.';
                }
                break;

            case 'set_variable':
                if (! preg_match('/^[a-z_][a-z0-9_]{0,30}$/i', (string) ($d['name'] ?? ''))) {
                    $e[] = 'el nombre de la variable solo puede tener letras, números y guiones bajos.';
                }
                break;
        }

        return $e;
    }
}
