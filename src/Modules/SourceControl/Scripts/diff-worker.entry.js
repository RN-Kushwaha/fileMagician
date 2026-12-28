import { diffPages, lineDiff } from './diffModel.js';

self.onmessage = ({data:{before, after, prefix = 0, paginate}}) => {
    const groups = lineDiff(before, prefix ? before.slice(0, prefix) + after : after, prefix);
    let left = 0, right = 0;
    const ranges = groups.map(({type, text}) => {
        const start = type === '+' ? right : left;
        if (type !== '+') left += text.length;
        if (type !== '-') right += text.length;
        return {type, start, end:start + text.length};
    });
    if (!paginate) return self.postMessage(ranges);
    const result = diffPages(groups);
    let group = -1;
    for (const page of result.pages) {
        for (const part of page) {
            if (!part.start) group++;
            part.group = group;
            delete part.text;
        }
    }
    self.postMessage({...result, ranges});
};
