import { readFileSync } from 'node:fs';

const input = JSON.parse(readFileSync(0, 'utf8'));
const output = [];
for (const [index, scenario] of input.entries()) {
    globalThis.document = {body:{dataset:{routeConfig:JSON.stringify(scenario.config), routeBase:scenario.base, cleanRoutes:scenario.clean ? '1' : '0'}}};
    const {routeUrl} = await import('../../src/Shared/Scripts/routes.js?scenario=' + index);
    output.push(scenario.cases.map(([route, params]) => routeUrl(route, params)));
}
process.stdout.write(JSON.stringify(output));
