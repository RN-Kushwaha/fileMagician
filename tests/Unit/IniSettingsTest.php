<?php
declare(strict_types=1);

use FileMagician\Modules\Server\Services\IniSettings;
use PHPUnit\Framework\TestCase;

final class IniSettingsTest extends TestCase
{
    public function testPreservesHostSettingsAndRejectsInjection(): void
    {
        $dir = sys_get_temp_dir() . '/filemagician-ini-' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $file = $dir . '/.user.ini';
        try {
            file_put_contents($file, "; Existing ; BEGIN fileMagician settings documentation\nupload_max_filesize = 5M\n");
            chmod($file, 0640);
            $settings = ['upload_max_filesize'=>['access'=>INI_PERDIR], 'memory_limit'=>['access'=>INI_USER]];
            self::assertNull(IniSettings::availability('fpm-fcgi', '.user.ini', $dir));
            self::assertNotNull(IniSettings::availability('cli-server', '.user.ini', $dir));
            IniSettings::update($file, 'upload_max_filesize', '12M', $settings);
            IniSettings::update($file, 'memory_limit', '128M', $settings);
            self::assertSame(['memory_limit'=>'128M','upload_max_filesize'=>'12M'], IniSettings::read($file));
            self::assertStringContainsString("; Existing ; BEGIN fileMagician settings documentation\nupload_max_filesize = 5M", file_get_contents($file));
            self::assertSame(0640, fileperms($file) & 0777);
            IniSettings::update($file, 'upload_max_filesize', null, $settings);
            self::assertSame(['memory_limit'=>'128M'], IniSettings::read($file));
            $before = file_get_contents($file);
            foreach ([['memory_limit', "1M\nauto_prepend_file=x"], ['unknown', '1']] as [$name, $value]) {
                try {
                    IniSettings::update($file, $name, $value, $settings);
                    self::fail('Invalid directive accepted');
                } catch (RuntimeException) {
                    self::assertSame($before, file_get_contents($file));
                }
            }
            foreach (["[PATH=/example]\nmemory_limit=128M\n", "; BEGIN fileMagician settings\n"] as $content) {
                file_put_contents($file, $content);
                try {
                    IniSettings::update($file, 'memory_limit', '256M', $settings);
                    self::fail('Unsafe file accepted');
                } catch (RuntimeException) {
                    self::assertSame($content, file_get_contents($file));
                }
            }
        } finally {
            if (is_file($file)) unlink($file);
            rmdir($dir);
        }
    }
}
