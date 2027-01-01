import assert from 'node:assert/strict';
import {compare} from '../../tools/benchmark.mjs';

const row = (warmMedianMs, peakBytes = 1000000, noise = 1) => ({
    warmMedianMs, peakBytes,
    samples:[500,-noise,0,noise].map(delta => ({elapsed:warmMedianMs + delta})),
});
const baseline = [row(40),row(41)];
assert.deepEqual(compare(baseline,[row(80),row(40)]).regressions, []);
assert.deepEqual(compare(baseline,[row(50),row(51)]).regressions, []);
assert.deepEqual(compare(baseline,[row(60,1500000),row(66,1500000)]).regressions, ['warmMedianMs','peakBytes']);
assert.deepEqual(compare([row(40,1000000,10),row(41)],[row(60),row(66)]).regressions, []);
