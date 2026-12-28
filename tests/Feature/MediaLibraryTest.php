<?php
declare(strict_types=1);

use Tests\SiteTest;

/** Exercise the shipped app, private folders, invalid inputs and project boundaries over HTTP. */
final class MediaLibraryTest extends SiteTest
{
    public function testDevelopmentRoutesUseTheSameControllersAndLimitDiscovery(): void
    {
        $library = $this->home . '/state/library';
        mkdir($library, 0700, true);
        for ($i = 0; $i < 501; $i++) {
            copy(self::PROJECT . '/public/favicon-32x32.png', "$library/picture-$i.png");
        }
        $site = $this->server(['FM_FORM_ROOT'=>$this->workspace],
            router:realpath(self::PROJECT . '/tools/dev-router.php'));
        $site->signIn($this->password, path:'login');
        $catalog = json_decode($site->request('api/builder-media'), true, flags:JSON_THROW_ON_ERROR);
        $shared = array_filter($catalog['items'], static fn($item) => $item['source'] === 'shared');
        self::assertCount(500, $shared);
        self::assertContains('studio-reel', array_column($catalog['items'],'id'));
        self::assertStringContainsString('limit', $catalog['notice']);
        self::assertCount(500, array_unique(array_column($shared,'id')));
        self::assertSame(file_get_contents(self::PROJECT . '/public/favicon-32x32.png'),
            $site->request('api/builder-media?source=shared&file=picture-1.png'));
        $mail = json_decode($site->request('api/form-inbox?view=mailboxes'), true, flags:JSON_THROW_ON_ERROR);
        self::assertSame([], $mail['accounts']);
        $site->request('api/form-inbox?view=invalid', status:400);
    }

    public function testDiscoveryRefreshAndSafeStreaming(): void
    {
        $this->unpack();
        $shared = $this->home . '/shared';
        $project = $this->workspace . '/library';
        mkdir("$shared/Brand shots", 0700, true);
        mkdir("$project/Clips", 0700, true);
        $logo = self::PROJECT . '/public/images/logo.png';
        $video = self::PROJECT . '/library/builtin/Videos/studio-reel.webm';
        copy($logo, "$shared/Brand shots/ice & sun.png");
        copy($video, "$project/Clips/reel.webm");
        copy($logo, "$project/.private.png");
        copy($logo, "$project/fake.jpg");
        copy($logo, "$project/script.php");
        file_put_contents("$project/fake.mp4", 'not a video');
        symlink($logo, "$project/link.png");
        symlink($shared, "$project/linked");
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 30"><rect width="10" height="20"/></svg>';
        file_put_contents("$shared/mark.svg", $svg);
        foreach (['<script>alert(1)</script>', '<image href="external"/>','<path onload="alert(1)"/>','<path fill="url(remote)"/>'] as $i=>$bad) {
            file_put_contents("$shared/bad-$i.svg", str_replace('</svg>', $bad . '</svg>', $svg));
        }
        $site = $this->server(['FM_LIBRARY'=>$shared]);
        $url = '?route=builderMedia';
        $asset = $url . '&source=shared&file=' . rawurlencode('Brand shots/ice & sun.png');
        $site->request($url, status:[302,403]);
        $site->request($asset, status:[302,403]);
        $site->login($this->password);
        $list = static function (bool $refresh = false) use ($site,$url) {
            $catalog = json_decode($site->request($url, $refresh ? ['refresh'=>1] : null),true,flags:JSON_THROW_ON_ERROR);
            $catalog['items'] = array_values(array_filter($catalog['items'], static fn($item) => $item['source'] !== 'builtin'));
            return $catalog;
        };
        $catalog = $list();
        self::assertSame('', $catalog['notice']);
        self::assertSame(['Brand shots/ice & sun.png', 'Clips/reel.webm', 'mark.svg'], array_column($catalog['items'],'file'));
        self::assertSame($catalog, $list());
        self::assertSame(['shared','project','shared'], array_column($catalog['items'],'source'));
        self::assertSame(20, $catalog['items'][2]['width']);
        self::assertStringNotContainsString($this->home, json_encode($catalog));
        self::assertSame(file_get_contents($logo), $site->request($asset));
        self::assertStringStartsWith('image/png', $site->headers['content-type']);
        self::assertNotFalse(getimagesizefromstring($site->request($asset . '&thumbnail=1')));
        self::assertArrayHasKey('etag', $site->headers);
        if (function_exists('imagewebp')) {
            $pngTag = $site->headers['etag'];
            $thumbnail = $site->prepare($asset . '&thumbnail=1',null);
            curl_setopt($thumbnail,CURLOPT_HTTPHEADER,['Accept: image/avif,image/webp,*/*','If-None-Match: ' . $pngTag]);
            $webp = curl_exec($thumbnail);
            self::assertSame(200,curl_getinfo($thumbnail,CURLINFO_RESPONSE_CODE));
            self::assertStringStartsWith('image/webp',$site->headers['content-type']);
            self::assertStringContainsString('Accept',$site->headers['vary']);
            self::assertNotSame($pngTag,$site->headers['etag']);
            self::assertSame(80,getimagesizefromstring($webp)[0]);
            curl_setopt($thumbnail,CURLOPT_HTTPHEADER,['Accept: image/webp','If-None-Match: ' . $site->headers['etag']]);
            self::assertSame('',curl_exec($thumbnail));
            self::assertSame(304,curl_getinfo($thumbnail,CURLINFO_RESPONSE_CODE));
        }
        self::assertStringContainsString('<rect', $site->request($url . '&source=shared&file=mark.svg'));
        $range = $site->prepare($url . '&source=project&file=Clips%2Freel.webm',null);
        curl_setopt($range,CURLOPT_RANGE,'0-7');
        self::assertSame(file_get_contents($video,false,null,0,8),curl_exec($range));
        self::assertSame(206,curl_getinfo($range,CURLINFO_RESPONSE_CODE));
        foreach (['../logo.png','.private.png','link.png','linked/mark.svg','fake.jpg','script.php','fake.mp4','Clips/../link.png'] as $file) {
            $site->request($url . '&source=project&file=' . rawurlencode($file),status:404);
        }
        $site->request($url . '&source=shared&file=bad-0.svg',status:404);
        $site->request($url . '&source=unknown&file=mark.svg',status:404);
        $site->request($url . '&source=shared&file[]=mark.svg',status:404);
        copy($logo, "$project/new.png");
        self::assertSame($catalog, $list());
        self::assertCount(4, $list(true)['items']);
        file_put_contents("$project/new.png", 'replaced');
        self::assertCount(3, $list(true)['items']);
        $site->request($url . '&source=project&file=new.png',status:404);
        copy($logo, "$shared/from-ftp.png");
        self::assertNotContains('from-ftp.png', array_column($list()['items'], 'file'));
        self::assertContains('from-ftp.png', array_column($list(true)['items'], 'file'));
        self::assertContains('from-ftp.png', array_column($list()['items'], 'file'));
        $site->request('?route=formInbox&view=../../files', status:400);
        $site->request('?route=formInbox&view[]=templates', status:400);
    }

    public function testInstalledLibraryIsDiscoveredAndRevalidatedAfterExtraction(): void
    {
        $app = $this->unpack('manager/');
        $media = $app . 'library/';
        $site = $this->server(prefix:'manager/');
        $url = '?route=builderMedia';
        $file = $url . '&source=builtin&file=';
        $catalog = static fn(bool $refresh = false) => array_column(json_decode($site->request($url, $refresh ? ['refresh'=>1] : null),true,flags:JSON_THROW_ON_ERROR)['items'], null, 'file');
        $animation = 'Animated graphics/animated-svg-hero-waves.svg';
        $site->request($file . rawurlencode($animation), status:[302,403]);
        $site->login($this->password);
        $initial = $catalog();
        $token = $site->csrf;
        $site->csrf = 'wrong';
        $site->request($url, ['refresh'=>'1'], 403);
        $site->csrf = $token;
        $site->request($url, ['refresh'=>'0'], 400);
        self::assertSame('animated-svg-hero-waves', $initial[$animation]['id']);
        self::assertSame('video/studio-reel.webm', $initial['Videos/studio-reel.webm']['path']);
        self::assertSame(file_get_contents($media . $animation), $site->request($file . rawurlencode($animation)));
        mkdir($media . 'My new category');
        $name = 'My new category/hero-banner-architecture.webp';
        $original = 'Heroes and banners/hero-banner-architecture.webp';
        copy($media . $original, $media . $name);
        copy(self::PROJECT . '/public/images/logo.png', $media . 'Products/New & fresh.PNG');
        symlink($media . $original, $media . 'Products/link.webp');
        file_put_contents($media . 'Products/invalid.png', 'invalid');
        self::assertSame($initial, $catalog());
        $list = $catalog(true);
        self::assertCount(count($initial) + 2, $list);
        self::assertSame($initial[$original]['id'], $list[$original]['id']);
        self::assertNotSame($list[$original]['path'], $list[$name]['path']);
        self::assertSame('My new category', $list[$name]['category']);
        self::assertSame('New & Fresh', $list['Products/New & fresh.PNG']['name']);
        self::assertSame(file_get_contents($media . $name), $site->request($file . rawurlencode($name)));
        // Keep the original signature and byte count but change the signed payload.
        $signed = file_get_contents($media . $animation);
        self::assertStringContainsString('<!-- fm-reviewed:', $signed);
        $edited = str_replace('width="1200"', 'width="1201"', $signed);
        self::assertNotSame($signed, $edited);
        file_put_contents($media . $animation, $edited);
        $site->request($file . rawurlencode($animation), status:404);
        self::assertArrayNotHasKey($animation, $catalog(true));
        file_put_contents($media . $animation, '<svg xmlns="http://www.w3.org/2000/svg" width="6" height="6"><script>alert(1)</script></svg>');
        unlink($media . $name);
        $site->request($file . rawurlencode($animation), status:404);
        $after = $catalog(true);
        self::assertArrayNotHasKey($name, $after);
        self::assertArrayNotHasKey($animation, $after);
        foreach ([$animation, $name, 'Products/link.webp', '../index.php', '.htaccess'] as $path) {
            $site->request($file . rawurlencode($path), status:404);
        }
    }

    public function testCatalogExpiresAndExplorerChangesInvalidateOnlyTheAffectedLibrary(): void
    {
        $app = $this->unpack();
        mkdir($this->workspace . '/library');
        $site = $this->signedIn();
        $catalog = static fn() => array_column(json_decode($site->request('?route=builderMedia'), true, flags:JSON_THROW_ON_ERROR)['items'], 'file');
        $first = $catalog();
        $png = file_get_contents(self::PROJECT . '/public/images/logo.png');
        file_put_contents($app . 'library/external.png', $png);
        self::assertSame($first, $catalog());
        $site->request('?route=uploads&directory=library', ['files[]'=>new CURLStringFile($png, 'added.png')]);
        $items = $catalog();
        self::assertContains('added.png', $items);
        self::assertNotContains('external.png', $items);
        $site->files('rename_node', ['id'=>'library/added.png','text'=>'renamed.png']);
        self::assertContains('renamed.png', $catalog());
        $site->files('move_node', ['id'=>'library/renamed.png','parent'=>'scratch']);
        self::assertNotContains('renamed.png', $catalog());
        $site->files('copy_node', ['id'=>'scratch/renamed.png','parent'=>'library']);
        self::assertContains('renamed.png', $catalog());
        $deleted = $site->files('delete_node', ['id'=>'library/renamed.png']);
        self::assertNotContains('renamed.png', $catalog());
        $site->request('?route=activity', ['action'=>'restore','id'=>$deleted['recovery']]);
        self::assertContains('renamed.png', $catalog());
        $upload = json_decode($site->request('?route=uploads&directory=library', [
            'stage'=>'1','files[]'=>new CURLStringFile($png, 'published.png'),
        ]), true, flags:JSON_THROW_ON_ERROR);
        self::assertNotContains('published.png', $catalog());
        $published = $site->files('publish_batch', ['reviewed'=>$upload['queue'][0]['token']]);
        self::assertContains('published.png', $catalog());
        $site->files('rollback_batch', ['batch'=>$published['batch']]);
        self::assertNotContains('published.png', $catalog());
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="20"><rect width="10" height="20"/></svg>';
        $saved = $site->files('save_content', ['id'=>'library/logo.svg','newfile'=>1,'content'=>base64_encode($svg)]);
        self::assertContains('logo.svg', $catalog());
        $site->files('save_content', ['id'=>'library/logo.svg','revision'=>$saved['revision'],'content'=>base64_encode('bad')]);
        self::assertNotContains('logo.svg', $catalog());
        $this->zip($this->workspace . '/library/photos.zip', ['Trip/sea.png'=>$png]);
        $site->files('extract', ['directory'=>'library','id'=>'photos.zip']);
        self::assertContains('Trip/sea.png', $catalog());
        $caches = glob($this->home . '/state/media-*.json');
        self::assertCount(2, $caches);
        foreach ($caches as $cache) touch($cache, time() - 270);
        self::assertNotContains('external.png', $catalog());
        foreach ($caches as $cache) touch($cache, time() - 300);
        self::assertContains('external.png', $catalog());
        foreach ($caches as $cache) file_put_contents($cache, 'corrupt');
        self::assertContains('external.png', $catalog());
    }

    public function testMovingFilesBetweenWorkspaceAndConfiguredSharedCollection(): void
    {
        $this->unpack();
        mkdir($this->workspace . '/library');
        mkdir($this->workspace . '/brand');
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/brand/logo.png');
        $site = $this->server(['FM_LIBRARY'=>$this->workspace . '/brand']);
        $site->login($this->password);
        $sources = static function () use ($site) {
            $catalog = json_decode($site->request('?route=builderMedia'), true, flags:JSON_THROW_ON_ERROR);
            return array_column(array_filter($catalog['items'], static fn($item) => $item['file'] === 'logo.png'), 'source');
        };
        self::assertSame(['shared'], $sources());
        $site->files('move_node', ['id'=>'brand/logo.png','parent'=>'library']);
        self::assertSame(['project'], $sources());
        $site->files('move_node', ['id'=>'library/logo.png','parent'=>'brand']);
        self::assertSame(['shared'], $sources());
    }

    public function testInstallationAtWorkspaceRootDoesNotDuplicateMedia(): void
    {
        $app = $this->unpack();
        $site = $this->server(['FM_ROOT'=>rtrim($app,'/')]);
        $site->login($this->password);
        $catalog = json_decode($site->request('?route=builderMedia'), true, flags:JSON_THROW_ON_ERROR);
        self::assertSame(['builtin'], array_values(array_unique(array_column($catalog['items'], 'source'))));
        self::assertSame(1, array_count_values(array_column($catalog['items'], 'id'))['studio-reel']);
        $site->files('rename_node', ['id'=>'library/Videos','text'=>'Reels']);
        $changed = json_decode($site->request('?route=builderMedia'), true, flags:JSON_THROW_ON_ERROR);
        self::assertContains('Reels/studio-reel.webm', array_column($changed['items'], 'file'));
    }

    public function testOnlyApprovedProjectCanUseItsLibrary(): void
    {
        $this->unpack();
        $roots = ['Alpha'=>$this->workspace . '/alpha', 'Beta'=>$this->workspace . '/beta'];
        foreach ($roots as $name=>$dir) {
            mkdir($dir . '/library',0700,true);
            copy(self::PROJECT . '/public/images/logo.png', $dir . '/library/' . $name . '.png');
        }
        $site = $this->server(['FM_PROJECTS'=>json_encode($roots)]);
        $site->signIn($this->password);
        $url = '?route=builderMedia';
        $items = static function (string $params) use ($site,$url) {
            $catalog = json_decode($site->request($url . $params),true,flags:JSON_THROW_ON_ERROR);
            self::assertContains('studio-reel', array_column($catalog['items'],'id'));
            return array_column(array_filter($catalog['items'], static fn($item) => $item['source'] !== 'builtin'),'file');
        };
        self::assertSame([], $items(''));
        self::assertSame(['Alpha.png'], $items('&project=alpha'));
        self::assertSame(['Beta.png'], $items('&project=beta'));
        self::assertSame([], $items('&project=alpha&scope=account'));
        $site->request($url . '&project=beta&source=project&file=Alpha.png',status:404);
        $site->request($url . '&source=project&file=Alpha.png',status:404);
        $site->request($url . '&project=alpha&source=project&file=Alpha.png&scope=account',status:404);
    }
}
