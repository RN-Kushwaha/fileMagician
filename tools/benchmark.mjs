/** Compare trusted local release ZIPs in AB/BA order. No changes to dist or production entry points. */
import {spawnSync} from 'node:child_process';
import {createHash} from 'node:crypto';
import {readFileSync, writeFileSync} from 'node:fs';
import {arch, cpus, release} from 'node:os';
import {resolve} from 'node:path';
import {pathToFileURL} from 'node:url';

const cases = ['folder','search','create','extract'];

export function compare(base, candidate) {
    // Calibrate per workload using this runner's warm median absolute deviation and run-to-run drift.
    const medians = base.map(run => run.warmMedianMs);
    const jitter = Math.max(Math.abs(medians[0] - medians[1]), ...base.map(run =>
        run.samples.slice(1).map(s => Math.abs(s.elapsed - run.warmMedianMs)).sort((a,b) => a-b)[1]));
    const limits = {
        warmMedianMs: Math.max(5, 4 * jitter, 0.25 * Math.max(...medians)),
        peakBytes: Math.max(256 * 1024, 0.15 * Math.max(...base.map(s => s.peakBytes))),
    };
    const regressions = Object.keys(limits).filter(key =>
        candidate.every((row, index) => row[key] - base[index][key] > limits[key]));
    return {limits, regressions};
}

function measure(zip) {
    const run = spawnSync('vendor/php/bin/phpunit', ['--colors=never','tests/Feature/WorkloadBudgetTest.php'], {
        encoding:'utf8', timeout:180000,
        env:{...process.env, FM_TEST_RELEASE:'1', FM_BENCHMARK:'1', FM_BENCHMARK_ZIP:zip},
    });
    if (run.error) throw run.error;
    if (run.status !== 0) throw new Error(run.stdout + run.stderr);
    const results = run.stderr.split('\n').filter(line => line.startsWith('{"case":')).map(line => JSON.parse(line));
    if (results.map(r => r.case).join() !== cases.join()) throw new Error('Incomplete benchmark output');
    return results;
}

function main([base, candidate]) {
    if (!base || !candidate) throw new Error('Specify BASE_ZIP and CANDIDATE_ZIP, both trusted local builds');
    const files = {base:resolve(base), candidate:resolve(candidate)};
    const digest = name => createHash('sha256').update(readFileSync(name)).digest('hex');
    const report = {arch:arch(), os:release(), cpus:cpus().length,
        base:digest(base), candidate:digest(candidate), cases:{}};
    const runs = {base:[], candidate:[]};
    for (const side of ['base','candidate','candidate','base']) {
        if (digest(files[side]) !== report[side]) throw new Error('Release ZIP changed during benchmark');
        runs[side].push(measure(files[side]));
    }
    console.log('Warm medians (ms), two rounds per build');
    for (const [i, name] of cases.entries()) {
        const a = runs.base.map(run => run[i]), b = runs.candidate.map(run => run[i]);
        const result = compare(a,b);
        report.cases[name] = {base:a,candidate:b,...result};
        const times = rows => rows.map(row => row.warmMedianMs.toFixed(1)).join(', ');
        console.log(name, times(a), '→', times(b), result.regressions.join(', '));
        if (result.regressions.length) process.exitCode = 1;
    }
    writeFileSync(process.env.BENCHMARK_REPORT || 'benchmark.json', JSON.stringify(report,null,2) + '\n');
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) main(process.argv.slice(2));
