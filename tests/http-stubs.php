<?php
/**
 * WordPress HTTP, i18n and transient shims for the test suite.
 *
 * The tests never touch the network: `wp_remote_get()` and `wp_remote_post()`
 * answer from a queue that each test fills with `mcws_test_queue_http()`. A
 * request with an empty queue throws, so a test that forgets to stub its call
 * fails loudly instead of reaching app.multicouriers.cl.
 *
 * Required from `tests/bootstrap.php`, which is what both runners
 * (`php tests/run-all.php` and PHPUnit) load.
 */

declare(strict_types=1);

if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}
if (!defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}
if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}

if (!function_exists('__')) {
    function __($text, $domain = null): string
    {
        return $text;
    }
}
if (!function_exists('esc_html__')) {
    function esc_html__($text, $domain = null): string
    {
        return $text;
    }
}
if (!function_exists('esc_attr__')) {
    function esc_attr__($text, $domain = null): string
    {
        return $text;
    }
}
if (!function_exists('esc_html')) {
    function esc_html($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('esc_attr')) {
    function esc_attr($text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('esc_url')) {
    function esc_url($url): string
    {
        return (string) $url;
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($value): string
    {
        return trim((string) $value);
    }
}
if (!function_exists('wp_unslash')) {
    function wp_unslash($value)
    {
        return $value;
    }
}
if (!function_exists('home_url')) {
    function home_url($path = ''): string
    {
        return 'https://shop.test' . $path;
    }
}
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1)
    {
        return parse_url($url, $component);
    }
}
if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id()
    {
        return 1;
    }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id()
    {
        return 0;
    }
}
if (!function_exists('is_email')) {
    function is_email($email)
    {
        return filter_var((string) $email, FILTER_VALIDATE_EMAIL) !== false ? (string) $email : false;
    }
}
if (!function_exists('current_time')) {
    function current_time($type = 'mysql')
    {
        return $type === 'timestamp' ? time() : gmdate('Y-m-d H:i:s');
    }
}

if (!isset($GLOBALS['wp_test_transients'])) {
    $GLOBALS['wp_test_transients'] = array();
}

if (!function_exists('get_transient')) {
    function get_transient($key)
    {
        return $GLOBALS['wp_test_transients'][$key] ?? false;
    }
}
if (!function_exists('set_transient')) {
    function set_transient($key, $value, $expiration = 0)
    {
        $GLOBALS['wp_test_transients'][$key] = $value;

        return true;
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient($key)
    {
        unset($GLOBALS['wp_test_transients'][$key]);

        return true;
    }
}

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        private string $code;

        private string $message;

        public function __construct(string $code = '', string $message = '')
        {
            $this->code = $code;
            $this->message = $message !== '' ? $message : $code;
        }

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }
    }
}

if (!function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }
}

if (!isset($GLOBALS['mcws_http_queue'])) {
    $GLOBALS['mcws_http_queue'] = array();
}
if (!isset($GLOBALS['mcws_http_log'])) {
    $GLOBALS['mcws_http_log'] = array();
}

/**
 * Encola la respuesta de la próxima llamada HTTP.
 *
 * @param array<string, mixed>|string $body
 * @param array<string, string>       $headers
 */
function mcws_test_queue_http(int $status, $body = '', array $headers = array()): void
{
    $GLOBALS['mcws_http_queue'][] = array(
        'status' => $status,
        'body' => is_string($body) ? $body : (string) wp_json_encode($body),
        'headers' => $headers,
    );
}

/**
 * Encola un error de transporte (`WP_Error`) para la próxima llamada HTTP.
 */
function mcws_test_queue_http_error(string $message): void
{
    $GLOBALS['mcws_http_queue'][] = array(
        'status' => 0,
        'body' => '',
        'headers' => array(),
        'error' => $message,
    );
}

function mcws_test_reset_http(): void
{
    $GLOBALS['mcws_http_queue'] = array();
    $GLOBALS['mcws_http_log'] = array();
    $GLOBALS['wp_test_transients'] = array();
}

/**
 * @return array<int, array{method: string, url: string, args: array<string, mixed>}>
 */
function mcws_test_http_log(): array
{
    return $GLOBALS['mcws_http_log'];
}

/**
 * @param array<string, mixed> $args
 * @return array<string, mixed>|WP_Error
 */
function mcws_test_http_respond(string $method, string $url, array $args)
{
    $GLOBALS['mcws_http_log'][] = array(
        'method' => $method,
        'url' => $url,
        'args' => $args,
    );

    $next = array_shift($GLOBALS['mcws_http_queue']);
    if (!is_array($next)) {
        throw new RuntimeException('Unexpected HTTP request in tests: ' . $method . ' ' . $url);
    }

    if (isset($next['error'])) {
        return new WP_Error('http_request_failed', (string) $next['error']);
    }

    return array(
        'response' => array('code' => (int) $next['status'], 'message' => ''),
        'body' => (string) $next['body'],
        'headers' => is_array($next['headers']) ? $next['headers'] : array(),
        'cookies' => array(),
    );
}

if (!function_exists('wp_remote_get')) {
    function wp_remote_get($url, $args = array())
    {
        return mcws_test_http_respond('GET', (string) $url, is_array($args) ? $args : array());
    }
}
if (!function_exists('wp_remote_post')) {
    function wp_remote_post($url, $args = array())
    {
        return mcws_test_http_respond('POST', (string) $url, is_array($args) ? $args : array());
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($response)
    {
        return is_array($response) && isset($response['response']['code']) ? (int) $response['response']['code'] : 0;
    }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($response)
    {
        return is_array($response) && isset($response['body']) ? (string) $response['body'] : '';
    }
}
if (!function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header($response, $header)
    {
        if (!is_array($response) || !isset($response['headers']) || !is_array($response['headers'])) {
            return '';
        }

        foreach ($response['headers'] as $key => $value) {
            if (strtolower((string) $key) === strtolower((string) $header)) {
                return (string) $value;
            }
        }

        return '';
    }
}
