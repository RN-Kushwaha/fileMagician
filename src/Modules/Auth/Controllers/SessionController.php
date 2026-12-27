<?php
declare(strict_types=1);

namespace FileMagician\Modules\Auth\Controllers;

final class SessionController
{
    public static function dispatch(): never
    {
        $credentials = requireSignIn(sessionStatus:true);
        respond(static fn() => fileMagicianSessionWindow() + [
            'serverTime'=>time(), 'scope'=>fileMagicianSessionScope($credentials), 'csrf'=>csrfToken(),
        ]);
    }
}
