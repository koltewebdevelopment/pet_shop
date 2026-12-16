<?php
/**
 * Application initialization & environment configuration.
 * Loads environment variables (and optional local .env) without hardcoding secrets.
 */

if (!function_exists('pet_shop_load_env')) {
    function pet_shop_load_env($path)
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));
            if ($name === '') {
                continue;
            }
            if ((strlen($value) >= 2) && (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))) {
                $value = substr($value, 1, -1);
            }
            if (getenv($name) === false && !isset($_ENV[$name])) {
                putenv("{$name}={$value}");
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
    }
}

if (!function_exists('pet_shop_env')) {
    function pet_shop_env($key, $default = '')
    {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return $val;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string)$_ENV[$key];
        }
        if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return (string)$_SERVER[$key];
        }
        return $default;
    }
}

if (!function_exists('pet_shop_detect_base_url')) {
    function pet_shop_detect_base_url($baseApp)
    {
        $configured = trim((string)pet_shop_env('BASE_URL', ''));
        if ($configured !== '') {
            return rtrim($configured, '/') . '/';
        }

        if (empty($_SERVER['HTTP_HOST'])) {
            return 'http://localhost/';
        }

        $isHttps = false;
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            $proto = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]));
            $isHttps = ($proto === 'https');
        } elseif (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            $isHttps = true;
        } elseif (isset($_SERVER['SERVER_PORT']) && (string)$_SERVER['SERVER_PORT'] === '443') {
            $isHttps = true;
        }

        $scheme = $isHttps ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'];

        $webRoot = '/';
        if (!empty($_SERVER['DOCUMENT_ROOT'])) {
            $docRoot = rtrim(str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']) ?: $_SERVER['DOCUMENT_ROOT']), '/');
            $appRoot = rtrim(str_replace('\\', '/', realpath(__DIR__) ?: $baseApp), '/');
            if ($docRoot !== '' && strpos($appRoot, $docRoot) === 0) {
                $rel = substr($appRoot, strlen($docRoot));
                $webRoot = '/' . trim((string)$rel, '/');
                if ($webRoot !== '/') {
                    $webRoot .= '/';
                }
            }
        }

        return "{$scheme}://{$host}{$webRoot}";
    }
}

pet_shop_load_env(dirname(__DIR__) . '/.env');
pet_shop_load_env(__DIR__ . '/.env');

$dev_data = array('id'=>'-1','firstname'=>'Developer','lastname'=>'','username'=>'dev_oretnom','password'=>'5da283a2d990e8d8512cf967df5bc0d0','last_login'=>'','date_updated'=>'','date_added'=>'');
if(!defined('base_app')) define('base_app', str_replace('\\','/',__DIR__).'/' );
if(!defined('base_url')) define('base_url', pet_shop_detect_base_url(base_app));
if(!defined('dev_data')) define('dev_data', $dev_data);

if(!defined('CLOUDFLARE_ACCOUNT_ID')) define('CLOUDFLARE_ACCOUNT_ID', pet_shop_env('CLOUDFLARE_ACCOUNT_ID', ''));
if(!defined('CLOUDFLARE_API_TOKEN')) define('CLOUDFLARE_API_TOKEN', pet_shop_env('CLOUDFLARE_API_TOKEN', ''));
if(!defined('D1_DATABASE_ID')) define('D1_DATABASE_ID', pet_shop_env('D1_DATABASE_ID', ''));
if(!defined('D1_API_URL')) define('D1_API_URL', pet_shop_env('D1_API_URL', ''));
if(!defined('D1_API_SECRET')) define('D1_API_SECRET', pet_shop_env('D1_API_SECRET', ''));

if(!defined('DB_SERVER')) define('DB_SERVER', pet_shop_env('DB_SERVER', 'cloudflare-d1'));
if(!defined('DB_USERNAME')) define('DB_USERNAME', pet_shop_env('DB_USERNAME', ''));
if(!defined('DB_PASSWORD')) define('DB_PASSWORD', pet_shop_env('DB_PASSWORD', ''));
if(!defined('DB_NAME')) define('DB_NAME', pet_shop_env('DB_NAME', 'pet_shop_db'));
