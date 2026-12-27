<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SiteTest;

final class AssistantBrowserTest extends SiteTest
{
    public static function layouts(): iterable
    {
        yield 'root query routes'=>['', false];
        yield 'clean subfolder'=>['editor/',true];
    }

    #[DataProvider('layouts')]
    public function testPackagedProposalReview(string $prefix, bool $clean): void
    {
        $app = $this->unpack($prefix);
        $live = $this->workspace . '/page.txt';
        file_put_contents($live,'Before');
        file_put_contents($this->home.'/answer.txt',json_encode(['explanation'=>'<b>Review this</b>',
            'edits'=>[['file'=>1,'text'=>'After']]],JSON_THROW_ON_ERROR));
        $site = $this->server(['FM_TEST_ROOT'=>$app,'FM_TEST_PREFIX'=>$prefix ? '/editor' : '',
            'FM_TEST_NO_REWRITE_FLAG'=>$clean ? '0' : '1','FM_AI_DIR'=>$this->home,
            'FILEMAGICIAN_PROJECTS'=>json_encode(['Example'=>$this->workspace])],
            prefix:$prefix,router:realpath(__DIR__.'/../Support/assistant-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('.projectLaunch a:has-text("Staging")');
            $page->click('#planStage');
            $page->locator('#createStage input')->fill('AI test');
            $page->click('#createStage .primary');
            $page->waitForSelector('#stageWorkspace h2:has-text("AI test")');
            $page->click('button:has-text("Check database isolation")');
            $page->waitForSelector('#stageWorkspace p:has-text("No staging database")');
            $assistant = $page->waitForPopup(fn()=>$page->click('#stageWorkspace a:has-text("AI assistant")'));
            $assistant->waitForSelector('#aiConnection');
            $assistant->locator('#aiModelId')->fill('test-model');
            $assistant->locator('#aiKey')->fill('fixture-credential');
            $assistant->click('#aiConnection .primary');
            $assistant->waitForSelector('#aiModel:has-text("test-model")');
            $assistant->locator('#aiMode')->selectOption('propose');
            $assistant->locator('#aiPrompt')->fill('Update the title');
            $assistant->locator('#aiFiles')->selectOption(['label'=>'page.txt']);
            $assistant->click('#aiAdd');
            $assistant->click('#aiPreview');
            $assistant->waitForSelector('#aiReview pre:has-text("Before")');
            self::assertFileDoesNotExist($this->home.'/sent.json');
            $assistant->click('#aiReview button');
            $assistant->waitForSelector('#aiResult .added:has-text("After")');
            self::assertSame(0,$assistant->locator('#aiResult b')->count());
            self::assertSame(0,$assistant->locator('#aiReview button')->count());
            $assistant->waitForSelector('#aiHistory strong:has-text("proposed")');
            self::assertTrue($assistant->locator('#aiResult button.primary')->isDisabled());
            foreach ([320,768,1280] as $width) {
                $assistant->setViewportSize($width,800);
                self::assertTrue($assistant->evaluate('() => document.querySelector(".releaseShell").scrollWidth <= innerWidth && document.body.scrollWidth <= innerWidth'),
                    "Assistant overflowed at $width px");
            }
            $assistant->events()->onDialog(static fn($dialog)=>$dialog->accept());
            $assistant->click('#aiResult input[type=checkbox]');
            $assistant->click('#aiResult button.primary');
            $assistant->waitForSelector('#aiResult a:has-text("View checkpoints")');
            $assistant->waitForSelector('#aiHistory strong:has-text("applied")');
            self::assertSame('Before',file_get_contents($live));
            $page->click('button:has-text("Check database isolation")');
            $page->waitForSelector('.releaseMeta:has-text("No staging database target")');
            $page->click('button:has-text("Compare changes")');
            $page->click('button:has-text("Compare with live")');
            $page->waitForSelector('.releaseDiff .added:has-text("After")');
            self::assertSame([],$assistant->pageErrors());
            self::assertSame([],$page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
