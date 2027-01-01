<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\DTOs;

use FileMagician\Core\Configuration\Config;
use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use RuntimeException;

/** Resolve the selected workspace folder once, before touching private mail data. */
final readonly class FormSite
{
    public string $directory;

    public function __construct(public string $path, bool $requireDeployment)
    {
        if (!is_dir($path)) throw new RuntimeException('Choose a folder.', 400);
        $this->directory = self::storage($path);
        if ($requireDeployment && !is_file($this->directory . '/' . SiteDatabase::FILE) && !is_file($path . '/forms.php')) {
            throw new RuntimeException('No forms.php here. Choose the folder where you uploaded your exported site.', 404);
        }
    }

    public static function storage(string $path): string
    {
        return FormStorage::directory($path, Config::get('FM_FORM_ROOT') ?: null);
    }
}
