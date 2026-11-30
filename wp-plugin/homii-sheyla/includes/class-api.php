<?php
defined('ABSPATH') || exit;

/**
 * Cliente de Sheyla API (https://api.mysheyla.com/docs/).
 * Devuelve el JSON decodificado o WP_Error con code = código de error de Sheyla y
 * data = ['status' => http, 'campo' => ..., 'reintentar' => bool].
 */
final class Homii_Sheyla_Api
{
    const BASE = 'https://api.mysheyla.com';

    /** Errores que se resuelven reintentando con la misma referencia_externa. */
    const REINTENTABLES = ['ocupado', 'cliente_desconectado', 'demasiadas_peticiones', 'error_interno', 'pendiente', 'red'];

    public static function key()
    {
        if (defined('HOMII_SHEYLA_API_KEY') && HOMII_SHEYLA_API_KEY) {
            return (string) HOMII_SHEYLA_API_KEY;
        }
        return trim((string) homii_sheyla_opt('api_key'));
    }

    public static function es_prueba()
    {
        return strpos(self::key(), 'shy_test_') === 0;
    }

    public static function get($path, array $query = [])
    {
        if ($query) {
            $path .= '?' . http_build_query($query);
        }
        return self::request('GET', $path);
    }

    public static function post($path, array $body)
    {
        return self::request('POST', $path, $body);
    }

    public static function put($path, array $body)
    {
        return self::request('PUT', $path, $body);
    }

    /**
     * @param int $espera_max segundos que se espera un trabajo lento (202) antes de devolver 'pendiente'.
     */
    public static function request($method, $path, $body = null, $espera_max = 60)
    {
        $key = self::key();
        if ($key === '') {
            return new WP_Error('sin_clave', 'Falta la clave de Sheyla API en WooCommerce → Sheyla.', ['status' => 0, 'reintentar' => false]);
        }

        $args = [
            'method'  => $method,
            'timeout' => 45,
            'headers' => [
                'Authorization' => 'Bearer ' . $key,
                'Accept'        => 'application/json',
            ],
        ];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json; charset=utf-8';
            $args['body'] = wp_json_encode($body, JSON_UNESCAPED_UNICODE);
        }

        $res = self::send(self::BASE . $path, $args);
        if (is_wp_error($res)) {
            return $res;
        }

        // Operación lenta: se consulta el trabajo hasta $espera_max segundos.
        if ($res['status'] === 202 && !empty($res['data']['trabajo'])) {
            $trabajo = rawurlencode((string) $res['data']['trabajo']);
            $hasta   = time() + $espera_max;
            while (time() < $hasta) {
                sleep(3);
                $res = self::send(self::BASE . '/v1/trabajos/' . $trabajo, [
                    'method'  => 'GET',
                    'timeout' => 30,
                    'headers' => $args['headers'],
                ]);
                if (is_wp_error($res) || $res['status'] !== 202) {
                    break;
                }
            }
            if (!is_wp_error($res) && $res['status'] === 202) {
                return new WP_Error('pendiente', 'Sheyla sigue procesando la operación.', ['status' => 202, 'reintentar' => true]);
            }
            if (is_wp_error($res)) {
                return $res;
            }
        }

        $data = $res['data'];
        if ($res['status'] >= 200 && $res['status'] < 300 && !empty($data['ok'])) {
            return $data;
        }

        $code = is_array($data) && !empty($data['error']) ? (string) $data['error'] : 'http_' . $res['status'];
        $msg  = is_array($data) && !empty($data['mensaje']) ? (string) $data['mensaje'] : 'Respuesta inesperada de Sheyla (HTTP ' . $res['status'] . ').';
        return new WP_Error($code, $msg, [
            'status'     => $res['status'],
            'campo'      => $data['campo'] ?? null,
            'respuesta'  => $data,
            'reintentar' => in_array($code, self::REINTENTABLES, true) || $res['status'] >= 500 || $res['status'] === 429,
        ]);
    }

    private static function send($url, array $args)
    {
        $r = wp_remote_request($url, $args);
        if (is_wp_error($r)) {
            return new WP_Error('red', 'No se pudo conectar con Sheyla API: ' . $r->get_error_message(), ['status' => 0, 'reintentar' => true]);
        }
        $status = (int) wp_remote_retrieve_response_code($r);
        $data   = json_decode(wp_remote_retrieve_body($r), true);
        return ['status' => $status, 'data' => is_array($data) ? $data : null];
    }

    /** Recorre una lista paginada (desde/siguiente) y llama $fn por cada elemento. */
    public static function each($path, $clave_lista, callable $fn, array $query = [])
    {
        $desde = null;
        $n = 0;
        do {
            $q = $query + ['limite' => 200];
            if ($desde !== null) {
                $q['desde'] = $desde;
            }
            $res = self::get($path, $q);
            if (is_wp_error($res)) {
                return $res;
            }
            foreach ((array) ($res[$clave_lista] ?? []) as $item) {
                $fn($item);
                $n++;
            }
            $desde = $res['siguiente'] ?? null;
        } while ($desde !== null && $desde !== '');
        return $n;
    }

    /** Catálogo de formas de pago, en caché un día. */
    public static function formas_pago($refrescar = false)
    {
        $cache_key = 'homii_sheyla_formas_' . md5(self::key());
        $formas = $refrescar ? false : get_transient($cache_key);
        if ($formas === false) {
            $res = self::get('/v1/catalogos/formas_pago');
            if (is_wp_error($res)) {
                return $res;
            }
            $formas = [];
            foreach ((array) ($res['formas_pago'] ?? []) as $f) {
                $formas[(int) $f['id']] = $f;
            }
            set_transient($cache_key, $formas, DAY_IN_SECONDS);
        }
        return $formas;
    }
}
