<?php
declare(strict_types=1);

namespace Tests;

use FileMagician\Modules\Server\Services\UpdatePackage;
use FileMagician\Modules\Server\Services\UpdateKeys;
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
        $root = sodium_crypto_sign_keypair();
        $recovery = base64_encode(sodium_crypto_sign_publickey($root));
        $program = file_get_contents($this->root . '/index.php');
        foreach (['FM_VERSION'=>'0.1.9','FM_BUILD_KIND'=>'tag','FM_RELEASE_TAG'=>'v0.1.9','FM_UPDATE_KEY'=>$key,'FM_RECOVERY_KEY'=>$recovery] as $const=>$value) {
            $program = preg_replace("/const $const='[^']*'/", "const $const='$value'", $program, 1);
        }
        $program = preg_replace('/const FM_KEY_GENERATION=\d+;/', 'const FM_KEY_GENERATION=2;', $program, 1);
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
        $generation = match ($scenario) {
            'rotate', 'wrong-root', 'wrong-header' => 4,
            'rollback' => 1,
            default => 2,
        };
        $release = $key;
        if ($generation !== 2 || $scenario === 'substitution') {
            $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
            $release = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
        }
        if ($scenario === 'wrong-root') {
            $root = sodium_crypto_sign_keypair();
            $recovery = base64_encode(sodium_crypto_sign_publickey($root));
        }
        $authorization = base64_encode(sodium_crypto_sign_detached(UpdateKeys::message($generation, $release),
            sodium_crypto_sign_secretkey($root)));
        $keys = compact('recovery', 'release', 'generation', 'authorization');
        $embedded = $scenario === 'wrong-header' ? $key : $release;
        $candidate = preg_replace("/const FM_UPDATE_KEY='[^']*';const FM_RECOVERY_KEY='[^']*';const FM_KEY_GENERATION=2;/",
            "const FM_UPDATE_KEY='$embedded';const FM_RECOVERY_KEY='$recovery';const FM_KEY_GENERATION=$generation;", $candidate, 1);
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
        if ($scenario === 'wrong-header') {
            // A valid new signer cannot silently leave the old key installed.
            $keys['signature'] = base64_encode(sodium_crypto_sign_detached(UpdatePackage::message('v0.2.0', $this->archive),
                sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed))));
            file_put_contents($this->archive . '.sig', json_encode($keys));
        } else {
            $this->signCandidate($seed, $keys);
        }
        $site = $this->server(['FM_TEST_UPDATE_DIR'=>$this->home], router:__DIR__ . '/update-router.php');
        $dir = $this->env['FM_STATE'];
        if (!is_dir($dir)) mkdir($dir, 0700);
        file_put_contents($dir . '/update-check.json', json_encode(['tag'=>'v0.2.0','hasZip'=>true,'hasSignature'=>true,
            'attemptedAt'=>time(),'checkedAt'=>time()]));
        return $site;
    }

    private function signCandidate(string $seed, array $keys): void
    {
        mkdir($this->home . '/tools');
        mkdir($this->home . '/src/Modules/Server/Services', 0700, true);
        foreach (['tools/sign-release.php','tools/update-keys.php','src/Modules/Server/Services/UpdateKeys.php',
            'src/Modules/Server/Services/UpdatePackage.php'] as $file) {
            copy(self::PROJECT . '/' . $file, $this->home . '/' . $file);
        }
        file_put_contents($this->home . '/tools/update-keys.json', json_encode($keys));
        $signer = proc_open([PHP_BINARY, 'tools/sign-release.php','v0.2.0',$this->archive],
            [['file','/dev/null','r'],['pipe','w'],['pipe','w']], $pipes, $this->home,
            ['FM_UPDATE_SIGNING_SEED'=>base64_encode($seed)] + getenv());
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        self::assertSame(0, proc_close($signer), $output);
    }
}
