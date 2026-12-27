<?php
declare(strict_types=1);

/**
 * Create the first account locally or with a short-lived hosted setup code.
 * The login handler holds the setup lock across availability checks and publication.
 */
namespace FileMagician\Modules\Auth\Services;

use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\State;
use FileMagician\Modules\Files\Services\Workspace;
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
        return !usesEnvAccount() && !file_exists(State::directory() . '/account.json') && !is_link(State::directory() . '/account.json');
    }

    private static function isLocalDevelopment(): bool
    {
        // The development router also checks the loopback address and Host before dispatch.
        return defined('FM_LOCAL_DEV') && !defined('FM_PACKAGED') && PHP_SAPI === 'cli-server';
    }

    public static function prepare(): ?string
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
        $_SESSION['setup'] ??= bin2hex(random_bytes(32));
        if (self::isLocalDevelopment()) return null;
        if (!self::codeFile('setup')) {
            self::writePrivate($state . '/setup-code-' . bin2hex(random_bytes(16)) . '.txt', bin2hex(random_bytes(16)));
        }
        return $state;
    }

    /** There is at most one active file of each kind while holding setup.lock. */
    private static function codeFile(string $kind): ?string
    {
        $prefix = State::directory() . '/' . $kind . '-code';
        if (is_link($prefix . '.txt') || is_file($prefix . '.txt')) unlink($prefix . '.txt');
        $active = null;
        foreach (new \FilesystemIterator(dirname($prefix)) as $entry) {
            if (!str_starts_with($entry->getFilename(),basename($prefix) . '-')
                || !str_ends_with($entry->getFilename(),'.txt')) continue;
            $path = $entry->getPathname();
            clearstatcache(true,$path);
            $stat = lstat($path);
            if ($active === null && preg_match('/-[a-f0-9]{32}\.txt$/D',$path) && $stat
                && ($stat['mode'] & 0170077) === 0100000 && $stat['nlink'] === 1
                && $stat['mtime'] + self::LIFETIME > time()) {
                $active = $path;
            } elseif (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }
        return $active;
    }

    private static function writePrivate(string $path, #[\SensitiveParameter] string $data): void
    {
        $file = @fopen($path,'xb');
        if (!$file) throw new RuntimeException('Cannot create a private account file.');
        $written = false;
        try {
            $written = chmod($path,0600) && fwrite($file,$data) === strlen($data) && fflush($file);
        } finally {
            fclose($file);
            if (!$written) unlink($path);
        }
        if (!$written) throw new RuntimeException('Cannot write a private account file.');
    }

    /** Require a setup session on every install and proof of server access on hosted installs. */
    public static function authorize(array $form): ?string
    {
        if (!isset($_SESSION['setup']) || !is_string($form['token'] ?? null)
            || !hash_equals($_SESSION['setup'], $form['token'])) {
            http_response_code(403);
            return 'Refresh the page and try again.';
        }
        if (self::isLocalDevelopment()) return null;
        $code = self::codeFile('setup');
        $expected = $code !== null ? file_get_contents($code, false, null, 0, 33) : false;
        if (!$expected || strlen($expected) !== 32
            || !is_string($form['code'] ?? null) || !hash_equals($expected, trim($form['code']))) {
            http_response_code(403);
            return 'Check the setup code in your hosting file manager. Refresh this page if the code expired.';
        }
        return null;
    }

    public static function create(array $form, array &$backupCodes): ?string
    {
        if (($error = self::authorize($form)) !== null) return $error;
        $code = self::isLocalDevelopment() ? null : self::codeFile('setup');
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
        [$backupCodes,$digests] = self::generateBackupCodes();
        self::publish($email, password_hash($password, PASSWORD_DEFAULT), false, $digests);
        Database::log('setup');
        if ($code !== null) @unlink($code);
        unset($_SESSION['setup']);
        session_regenerate_id(true);
        return null;
    }

    private static function generateBackupCodes(): array
    {
        $codes = $digests = [];
        for ($index = 0; $index < 8; $index++) {
            $value = bin2hex(random_bytes(16));
            $codes[] = implode('-', str_split($value,8));
            $digests[] = hash('sha256',$value);
        }
        return [$codes,$digests];
    }

    public static function backupRevision(array $credentials): string
    {
        return hash('sha256',implode(':',$credentials['backupCodes']));
    }

    public static function replaceBackupCodes(string $sessionKey, mixed $revision): array
    {
        $guard = State::lock('account.lock');
        try {
            $account = loginCredentials();
            if (!$account || usesEnvAccount() || !hash_equals($account['sessionKey'],$sessionKey)) {
                throw new RuntimeException('Sign in again before changing your backup codes.',403);
            }
            if (!is_string($revision) || !hash_equals(self::backupRevision($account),$revision)) {
                throw new RuntimeException('The backup codes changed. Reopen this page to review the current set.',409);
            }
            [$codes,$digests] = self::generateBackupCodes();
            self::publish($account['email'],$account['hash'],true,$digests);
        } finally { fclose($guard); }
        Database::log('backup_codes_replaced');
        return $codes;
    }

    /** Store the recovery code in private state. The browser receives only its location. */
    public static function recovery(array $credentials): string
    {
        $file = self::codeFile('recovery');
        if ($file === null || !self::recoveryCode($file, $credentials)) {
            if ($file !== null) unlink($file);
            $code = bin2hex(random_bytes(24));
            $content = $code . "\n" . hash_hmac('sha256', $code, $credentials['sessionKey']);
            self::writePrivate(State::directory() . '/recovery-code-' . bin2hex(random_bytes(16)) . '.txt', $content);
        }
        $_SESSION['recovery'] ??= bin2hex(random_bytes(32));
        return State::directory();
    }

    private static function recoveryCode(string $file, array $credentials): ?string
    {
        $value = file_get_contents($file, false, null, 0, 114);
        if ($value === false || strlen($value) !== 113) return null;
        [$code, $binding] = array_pad(explode("\n", $value, 2), 2, '');
        return strlen($code) === 48 && hash_equals(hash_hmac('sha256', $code, $credentials['sessionKey']), $binding)
            ? $code : null;
    }

    /** Check and consume a backup code in the same atomic write as the password. */
    public static function reset(array $credentials, array $form): ?string
    {
        $guard = State::lock('account.lock');
        try {
            $current = loginCredentials();
            if (!$current || !hash_equals($credentials['sessionKey'],$current['sessionKey'])) {
                http_response_code(409);
                return 'The account changed. Reopen password recovery.';
            }
            return self::resetLocked($current,$form);
        } finally { fclose($guard); }
    }

    private static function resetLocked(array $credentials, array $form): ?string
    {
        $submitted = $form['code'] ?? null;
        if (!isset($_SESSION['recovery']) || !is_string($form['token'] ?? null)
            || !hash_equals($_SESSION['recovery'], $form['token']) || !is_string($submitted) || strlen($submitted) > 128) {
            http_response_code(403);
            return 'Check the recovery code or request a fresh one if it expired.';
        }
        $submitted = trim($submitted);
        if (!self::allowRecoveryAttempt()) return 'Too many recovery attempts. Try again in a few minutes.';
        $file = self::codeFile('recovery');
        $issued = $file !== null ? self::recoveryCode($file,$credentials) : null;
        $unused = $credentials['backupCodes'];
        if ($issued === null || !hash_equals($issued, $submitted)) {
            $normalized = strtolower(str_replace('-', '', $submitted));
            $matched = false;
            if (preg_match('/^[a-f0-9]{32}$/D',$normalized)) {
                $digest = hash('sha256',$normalized);
                foreach ($unused as $index => $code) {
                    if (hash_equals($code,$digest)) { unset($unused[$index]); $matched = true; break; }
                }
            }
            if (!$matched) {
                http_response_code(403);
                return 'Check the recovery code or request a fresh one if it expired.';
            }
        }
        $password = $form['password'] ?? null;
        if (!is_string($password) || strlen($password) < 15 || strlen($password) > 72
            || str_contains($password, "\0") || $password !== ($form['confirm'] ?? null)) {
            http_response_code(422);
            return 'Use a password of 15–72 bytes and enter it twice.';
        }
        self::publish($credentials['email'], password_hash($password, PASSWORD_DEFAULT), true, array_values($unused));
        // The credential binding also invalidates the issued code and all prior sessions.
        if ($file !== null) @unlink($file);
        unset($_SESSION['recovery']);
        session_regenerate_id(true);
        Database::log('password_reset');
        $_SESSION['passwordReset'] = true;
        if (count($unused) < count($credentials['backupCodes'])) $_SESSION['backupCodeUsed'] = true;
        return null;
    }

    private static function allowRecoveryAttempt(): bool
    {
        $file = State::lock('recovery-attempts.json');
        try {
            $now = time();
            $attempts = json_decode(stream_get_contents($file) ?: '[]', true, flags:JSON_THROW_ON_ERROR);
            $attempts = array_values(array_filter($attempts, static fn($at) => $at > $now - 300));
            if (count($attempts) >= 5) {
                header('Retry-After: ' . ($attempts[0] + 300 - $now));
                http_response_code(429);
                return false;
            }
            $attempts[] = $now;
            $data = json_encode($attempts,JSON_THROW_ON_ERROR);
            rewind($file);
            if (!ftruncate($file,0) || fwrite($file,$data) !== strlen($data) || !fflush($file)) {
                throw new RuntimeException('Cannot record recovery attempt.');
            }
            return true;
        } finally { fclose($file); }
    }

    /** One portable authority for credentials even when PHP extensions change. */
    public static function publish(string $email, string $hash, bool $replace, ?array $backupCodes = null): void
    {
        $state = State::directory();
        $stage = $state . '/setup-' . bin2hex(random_bytes(12));
        $backupCodes ??= $replace ? (loginCredentials()['backupCodes'] ?? []) : [];
        $data = json_encode(compact('email','hash','backupCodes'), JSON_THROW_ON_ERROR);
        try {
            self::writePrivate($stage,$data);
            if (!($replace ? rename($stage, $state . '/account.json') : @link($stage, $state . '/account.json'))) {
                throw new RuntimeException('Cannot publish private account.');
            }
        } finally {
            if (is_file($stage)) unlink($stage);
        }
    }
}
