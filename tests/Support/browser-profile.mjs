import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {chromium} from 'playwright';

const [url,email,password] = JSON.parse(readFileSync(0,'utf8'));
const browser = await chromium.launch();
try {
    const page = await browser.newPage({viewport:{width:1440,height:900}});
    page.setDefaultTimeout(10000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const cdp = await page.context().newCDPSession(page);
    await page.goto(url);
    await page.fill('#inputEmail',email);
    await page.fill('#inputPassword',password);
    await page.click('[name=signin]');
    await page.locator('#fileLists .itemName[title="scratch"]').waitFor();
    await page.evaluate(() => {
        window.tasks = [];
        new PerformanceObserver(records => {
            for (const entry of records.getEntries()) window.tasks.push(Math.round(entry.duration));
        }).observe({type:'longtask'});
    });
    const samples = [];
    for (let i = 0; i < 5; ++i) {
        await page.click('#fileTree [data-path="scratch"]');
        await page.locator('#fileLists .itemName[title="profile.txt"]').waitFor();
        await page.click('#fileTree [data-path="scratch/profile.txt"]');
        await page.locator('.editor:visible .ace_line').first().waitFor();
        await page.evaluate(() => {
            const editor = ace.edit(document.querySelector('.editor:not([hidden])'));
            editor.insert('edit');
        });
        await page.click('#filesTab .tab .close-tab');
        await page.click('.decision button[aria-label="Discard"]');
        await page.locator('#filesTab .tab').waitFor({state:'detached'});
        await page.click('#sidebarSource');
        await page.click('#sourceChanges button[title="scratch/profile.txt"]');
        await page.locator('.sourceDiffView:visible .added').first().waitFor();
        await page.click('[aria-label="Close comparison scratch/profile.txt"]');
        await page.click('#sidebarExplorer');
        await page.click('#fileTree [data-path="/"]');
        await page.locator('#fileLists .itemName[title="scratch"]').waitFor();
        assert.equal(await page.locator('#filesTab .tab, .sourceDiffView, .editor.ace_editor').count(),0);
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        await cdp.send('HeapProfiler.collectGarbage');
        const {nodes,jsEventListeners} = await cdp.send('Memory.getDOMCounters');
        const {usedSize} = await cdp.send('Runtime.getHeapUsage');
        samples.push({nodes,listeners:jsEventListeners,heap:usedSize,
            longTasksMs:await page.evaluate(() => window.tasks.splice(0))});
    }
    assert.deepEqual(errors,[]);
    console.log(JSON.stringify(samples));
} finally {
    await browser.close();
}
