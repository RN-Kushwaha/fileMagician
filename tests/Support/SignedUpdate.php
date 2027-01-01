<?php
declare(strict_types=1);

namespace Tests;

use FileMagician\Modules\Server\Services\UpdatePackage;
use ZipArchive;

trait SignedUpdate
{
    private const EXTRA = 'assets/js/fm-new.0123456789abcdef.js';
    private string $initial;
    private string $candidate;
    private string $archive;

    private function signedSite(string $scenario = ''): Client
    {
        $this->unpack();
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $key = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
        $program = file_get_contents($this->root . '/index.php');
        foreach (['FM_VERSION'=>'0.1.9','FM_BUILD_KIND'=>'tag','FM_RELEASE_TAG'=>'v0.1.9','FM_UPDATE_KEY'=>$key] as $const=>$value) {
            $program = preg_replace("/const $const='[^']*'/", "const $const='$value'", $program, 1);
        }
        $this->initial = UpdatePackage::seal($program);
        file_put_contents($this->root . '/index.php', $this->initial);

        $this->archive = $this->home . '/fileMagician.zip';
        copy(self::ZIP, $this->archive);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->archive));
        $zip->addFromString(self::EXTRA, 'new script');
        $assets = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = $zip->getNameIndex($i);
            if (preg_match('~^assets/(js|css|img)/~', $name)) {
                $assets[$name] = hash('sha256', $name === self::EXTRA ? 'new script' : $zip->getFromIndex($i));
            }
        }
        $candidate = preg_replace("/const FM_UPDATE_INVENTORY='[^']*'/", "const FM_UPDATE_INVENTORY='" . UpdatePackage::inventory($assets) . "'", $program, 1);
        $candidate = str_replace(["FM_VERSION='0.1.9'", "FM_RELEASE_TAG='v0.1.9'"], ["FM_VERSION='0.2.0'", "FM_RELEASE_TAG='v0.2.0'"], $candidate);
        if ($scenario === 'fail-live') {
            $candidate = str_replace('const FM_PUBLIC=__DIR__;', "const FM_PUBLIC=__DIR__;if(PHP_SAPI==='cli' && basename(__DIR__)==='public_html')exit(2);", $candidate);
        }
        if ($scenario === 'traversal') $zip->addFromString('../outside', 'unsafe');
        if ($scenario === 'extra-file') $zip->addFromString('client.sqlite', 'unexpected');
        if ($scenario === 'missing') $zip->deleteName(self::EXTRA);
        if ($scenario === 'link') $zip->setExternalAttributesName(self::EXTRA, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $this->candidate = UpdatePackage::seal($candidate);
        $zip->addFromString('index.php', $this->candidate);
        self::assertTrue($zip->close());
        $signer = proc_open([PHP_BINARY, 'tools/sign-release.php','v0.2.0',$this->archive],
            [['file','/dev/null','r'],['pipe','w'],['pipe','w']], $pipes, self::PROJECT,
            ['FM_UPDATE_SIGNING_SEED'=>base64_encode($seed)] + getenv());
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        self::assertSame(0, proc_close($signer), $output);
        $site = $this->server(['FM_TEST_UPDATE_DIR'=>$this->home], router:__DIR__ . '/update-router.php');
        $dir = $this->env['FM_STATE'];
        if (!is_dir($dir)) mkdir($dir, 0700);
        file_put_contents($dir . '/update-check.json', json_encode(['tag'=>'v0.2.0','hasZip'=>true,'hasSignature'=>true,
            'attemptedAt'=>time(),'checkedAt'=>time()]));
        return $site;
    }
}
