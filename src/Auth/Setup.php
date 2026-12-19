<?php
declare(strict_types=1);

/**
 * Create the first account from a short-lived code stored above the web root. The login
 * handler holds the setup lock across availability checks and publication.
 */
namespace FileMagician\Auth;

use FileMagician\Files\Workspace;
use FileMagician\Storage\State;
use FileMagician\Storage\Database;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class Setup
{
    private const LIFETIME = 1800;

    /** Call with the setup lock held, including the final check before publication. */
    public static function available(): bool
    {
        clearstatcache();
        return !fileMagicianUsesEnvironment() && !file_exists(State::directory() . '/account.json') && !is_link(State::directory() . '/account.json');
    }

    public static function prepare(): string
    {
        $state = State::directory();
        if (!State::canChooseWorkspace()) {
            $workspace = State::workspace();
            if (!is_dir($workspace) && !@mkdir($workspace, 0700, true) && !is_dir($workspace)) {
                throw new RuntimeException('Cannot create the workspace.');
            }
            if (!is_writable(Workspace::configured()->path('/'))) throw new RuntimeException('Cannot write to the workspace.');
        }
        if (!function_exists('link') || !extension_loaded('fileinfo')) {
            throw new RuntimeException('Missing storage or Fileinfo support.');
        }
        $code = $state . '/setup-code.txt';
        if (!is_file($code) || filemtime($code) + self::LIFETIME <= time()) {
            $value = bin2hex(random_bytes(16));
            if (file_put_contents($code, $value) !== strlen($value)) {
                throw new RuntimeException('Cannot create private setup code.');
            }
        }
        $_SESSION['setup'] ??= bin2hex(random_bytes(32));
        return getenv('FILEMAGICIAN_STATE') ? 'FILEMAGICIAN_STATE/setup-code.txt'
            : (defined('FM_PACKAGED') ? State::locationName() : 'storage') . '/state/setup-code.txt';
    }

    /** Authorize setup actions using the same session token and private code. */
    public static function verifyCode(array $form): ?string
    {
        $state = State::directory();
        if (!isset($_SESSION['setup']) || !is_string($form['token'] ?? null)
            || !hash_equals($_SESSION['setup'], $form['token'])) {
            http_response_code(403);
            return 'Refresh the page and try again.';
        }
        $code = $state . '/setup-code.txt';
        $expected = is_file($code) ? file_get_contents($code) : false;
        if (!$expected || strlen($expected) !== 32 || filemtime($code) + self::LIFETIME <= time()
            || !is_string($form['code'] ?? null) || !hash_equals($expected, trim($form['code']))) {
            http_response_code(403);
            return 'Check the setup code in your hosting file manager. Refresh this page if the code expired.';
        }
        return null;
    }

    public static function create(array $form): ?string
    {
        if (($error = self::verifyCode($form)) !== null) return $error;
        $code = State::directory() . '/setup-code.txt';
        $email = $form['email'] ?? null;
        $password = $form['password'] ?? null;
        if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(422);
            return 'Enter a valid email address.';
        }
        if (!is_string($password) || strlen($password) < 15 || strlen($password) > 72
            || str_contains($password, "\0") || $password !== ($form['confirm'] ?? null)) {
            http_response_code(422);
            return 'Use a password of 15–72 bytes and enter it twice.';
        }
        if (State::canChooseWorkspace()) {
            try {
                $workspace = State::chooseWorkspace($form['workspaceMode'] ?? 'site', $form['workspaceFolder'] ?? '');
            } catch (RuntimeException $error) {
                if ($error->getCode() !== 400) throw $error;
                http_response_code(422);
                return $error->getMessage();
            }
            State::saveWorkspace($workspace);
        }
        self::publish($email, password_hash($password, PASSWORD_DEFAULT), false);
        Database::log('setup');
        unlink($code);
        unset($_SESSION['setup']);
        session_regenerate_id(true);
        return null;
    }

    /** Store the recovery code in private state. The browser receives only its location. */
    public static function recovery(array $credentials): string
    {
        $file = State::directory() . '/recovery-code.txt';
        if (is_link($file)) throw new RuntimeException('Invalid recovery file.');
        if (!self::recoveryCode($credentials)) {
            $code = bin2hex(random_bytes(24));
            $content = $code . "\n" . hash_hmac('sha256', $code, $credentials['sessionKey']);
            if (file_put_contents($file, $content) !== strlen($content) || !chmod($file, 0600)) {
                throw new RuntimeException('Cannot write private recovery code.');
            }
        }
        $_SESSION['recovery'] ??= bin2hex(random_bytes(32));
        return getenv('FILEMAGICIAN_STATE') ? 'FILEMAGICIAN_STATE/recovery-code.txt'
            : (defined('FM_PACKAGED') ? State::locationName() : 'storage') . '/state/recovery-code.txt';
    }

    private static function recoveryCode(array $credentials): ?string
    {
        $file = State::directory() . '/recovery-code.txt';
        clearstatcache(true, $file);
        if (is_link($file) || !is_file($file) || filesize($file) !== 113
            || filemtime($file) + self::LIFETIME <= time()) return null;
        $value = file_get_contents($file);
        if ($value === false) return null;
        [$code, $binding] = array_pad(explode("\n", $value, 2), 2, '');
        return strlen($code) === 48 && hash_equals(hash_hmac('sha256', $code, $credentials['sessionKey']), $binding)
            ? $code : null;
    }

    /** Use the same setup lock for recovery and credential publication. */
    public static function reset(array $credentials, array $form): ?string
    {
        $code = self::recoveryCode($credentials);
        if (!isset($_SESSION['recovery']) || !is_string($form['token'] ?? null)
            || !hash_equals($_SESSION['recovery'], $form['token']) || !$code
            || !is_string($form['code'] ?? null) || !hash_equals($code, trim($form['code']))) {
            http_response_code(403);
            return 'Check the recovery code or request a fresh one if it expired.';
        }
        $password = $form['password'] ?? null;
        if (!is_string($password) || strlen($password) < 15 || strlen($password) > 72
            || str_contains($password, "\0") || $password !== ($form['confirm'] ?? null)) {
            http_response_code(422);
            return 'Use a password of 15–72 bytes and enter it twice.';
        }
        self::publish($credentials['email'], password_hash($password, PASSWORD_DEFAULT), true);
        // The old credential binding already invalidates the code and prior sessions.
        @unlink(State::directory() . '/recovery-code.txt');
        unset($_SESSION['recovery']);
        session_regenerate_id(true);
        Database::log('password_reset');
        $_SESSION['passwordReset'] = true;
        return null;
    }

    /** One portable authority for credentials even when PHP extensions change. */
    public static function publish(string $email, string $hash, bool $replace): void
    {
        $state = State::directory();
        $stage = $state . '/setup-' . bin2hex(random_bytes(12));
        $data = json_encode(compact('email','hash'), JSON_THROW_ON_ERROR);
        try {
            if (file_put_contents($stage, $data) !== strlen($data)
                || !($replace ? rename($stage, $state . '/account.json') : @link($stage, $state . '/account.json'))) {
                throw new RuntimeException('Cannot publish private account.');
            }
        } finally {
            if (is_file($stage)) unlink($stage);
        }
    }
}
