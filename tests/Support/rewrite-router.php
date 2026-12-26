<?php
// Simulate a host rewriting extensionless routes to the packaged entry point.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (getenv('FM_TEST_REJECT_ENCODED_SLASH') && preg_match('/%2f/i', $path)) { http_response_code(404); exit; }
if (getenv('FM_TEST_FAKE_ENCODED_SLASH') && preg_match('/%2f/i', $path)) { echo 'Host error page'; exit; }
$prefix = getenv('FM_TEST_PREFIX') ?: '';
$root = getenv('FM_TEST_ROOT');
if ($prefix !== '' && rawurldecode(substr($path, 0, strlen($prefix) + 1)) !== rawurldecode($prefix . '/')) { http_response_code(404); exit; }
$relative = substr($path, strlen($prefix));
if ($relative !== '/' && is_file($root . $relative)) return false;
$_SERVER['SCRIPT_NAME'] = rawurldecode($prefix) . '/index.php';
if (!getenv('FM_TEST_NO_REWRITE_FLAG')) $_SERVER['FM_CLEAN_ROUTES'] = '1';
unset($_SERVER['PATH_INFO']);
require $root . '/index.php';
