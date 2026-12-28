import assert from 'node:assert/strict';
import { diffPages, lineDiff } from '../../src/Modules/SourceControl/Scripts/diffModel.js';

let reply;
globalThis.self = {postMessage: result => { reply = structuredClone(result); }};
await import('../../src/Modules/SourceControl/Scripts/diff-worker.entry.js');

const prefix = 'same line\n'.repeat(12000);
for (const [before,after] of [
    ['', ''], ['', 'new'], ['removed', ''], ['abc', 'abc'],
    ['a\nb\nc\n', 'a\nx\nc\ny\n'], ['1\n2\n3', '1\n2'],
    [prefix + 'old\n', prefix + 'new\n'],
    ['z'.repeat(65535) + '🗂️'.repeat(40000), 'other'.repeat(50000)],
]) {
    const expected = lineDiff(before, after);
    const text = ({type,start,end}) => (type === '+' ? after : before).slice(start, end);
    self.onmessage({data:{before, after, paginate:false}});
    assert.deepEqual(reply.map(range => ({type:range.type, text:text(range)})), expected);
    const prefixLength = before.startsWith(prefix) && after.startsWith(prefix) ? 98304 : 0;
    self.onmessage({data:{before, after:after.slice(prefixLength), prefix:prefixLength, paginate:true}});
    assert.ok(JSON.stringify(reply).length < 10000, 'Return offsets instead of large strings');
    const {ranges, pages, firstChange} = reply;
    const rebuilt = pages.map(page => page.map(({group, ...part}) => ({...part, text:text(ranges[group])})));
    assert.deepEqual({pages:rebuilt, firstChange}, diffPages(expected));
}
