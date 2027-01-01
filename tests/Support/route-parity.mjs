import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';

const input = JSON.parse(readFileSync(0, 'utf8'));
const output = [];
for (const [index, scenario] of input.entries()) {
    globalThis.document = {body:{dataset:{routeConfig:JSON.stringify(scenario.config), routeBase:scenario.base, cleanRoutes:scenario.clean ? '1' : '0'}}};
    const {routeUrl, pageParams, workspacePanelFromUrl, releaseWorkspaceFromUrl, settingsSectionFromUrl} =
        await import('../../src/Shared/Scripts/routes.js?scenario=' + index);
    output.push(scenario.cases.map(([route, params]) => {
        const url = routeUrl(route, params);
        globalThis.location = new URL(url, 'https://example.test');
        const page = route === 'mail' ? 'mail/' + params.view : route;
        if (Object.hasOwn(scenario.config.pageSegments, page)) {
            const restored = pageParams(page);
            for (const [key,value] of Object.entries(params)) {
                if (route !== 'mail' || key !== 'view') assert.equal(restored.get(key), String(value), url);
            }
        }
        if (params.workspace) assert.equal(releaseWorkspaceFromUrl(), params.workspace, url);
        if (params.panel) assert.equal(workspacePanelFromUrl(), params.panel, url);
        if (params.settings) assert.equal(settingsSectionFromUrl(), params.settings, url);
        return url;
    }));
}
process.stdout.write(JSON.stringify(output));
