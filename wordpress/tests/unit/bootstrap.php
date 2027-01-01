<?php
// Unit tests load no WordPress: only code that needs none is tested here.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('ABSPATH', __DIR__ . '/');
define('PROSPER202_OA_DIR', dirname(__DIR__, 2) . '/prosper202-order-attribution');
foreach (array('__', 'esc_html__') as $name) {
    if (!function_exists($name)) {
        eval("function $name(\$text, \$domain = null) { return \$text; }");
    }
}
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value)
    {
        return $value;
    }
}
spl_autoload_register(static function ($class) {
    foreach (array('Prosper202\\OrderAttributionPro\\' => dirname(__DIR__, 2) . '/prosper202-order-attribution-pro', 'Prosper202\\OrderAttribution\\' => PROSPER202_OA_DIR) as $prefix => $dir) {
        if (strncmp($class, $prefix, strlen($prefix)) === 0) {
            $file = $dir . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
