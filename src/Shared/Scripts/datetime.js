import { preference } from './preferences.js';

const formatters = new Map();
const join = (keys, separator) => parts => keys.map(key => parts[key]).join(separator);
export const datePresets = [
    {value:'ymd', label:'YYYY-MM-DD', render:join(['year','month','day'], '-')},
    {value:'ymd-slash', label:'YYYY/MM/DD', render:join(['year','month','day'], '/')},
    {value:'dmy', label:'DD/MM/YYYY', render:join(['day','month','year'], '/')},
    {value:'dmy-dash', label:'DD-MM-YYYY', render:join(['day','month','year'], '-')},
    {value:'dmy-dot', label:'DD.MM.YYYY', render:join(['day','month','year'], '.')},
    {value:'mdy', label:'MM/DD/YYYY', render:join(['month','day','year'], '/')},
    {value:'mdy-dash', label:'MM-DD-YYYY', render:join(['month','day','year'], '-')},
    {value:'dmy-short', label:'DD MMM YYYY', month:'short', render:join(['day','month','year'], ' ')},
    {value:'mdy-short', label:'MMM DD, YYYY', month:'short', render:p => p.month + ' ' + p.day + ', ' + p.year},
    {value:'dmy-long', label:'DD MMMM YYYY', month:'long', render:join(['day','month','year'], ' ')},
    {value:'mdy-long', label:'MMMM DD, YYYY', month:'long', render:p => p.month + ' ' + p.day + ', ' + p.year},
    {value:'locale', label:'Browser locale'},
];
const presetsByValue = new Map(datePresets.map(preset => [preset.value, preset]));

/** Format Unix seconds in the browser's time zone unless one is specified. */
export function formatDateTime(seconds, timeZone, overrides = {}) {
    if (seconds === null || seconds === undefined || seconds === '' || !Number.isFinite(Number(seconds))) return '—';
    const date = new Date(Number(seconds) * 1000);
    if (Number.isNaN(date.getTime())) return '—';
    const requested = overrides.dateFormat ?? preference('datetime.dateFormat', 'ymd');
    const preset = presetsByValue.get(requested) ?? presetsByValue.get('ymd');
    const hourCycle = (overrides.timeFormat ?? preference('datetime.timeFormat', '24')) === '12' ? 'h12' : 'h23';
    const options = {year:'numeric', month:preset.month ?? '2-digit', day:'2-digit', hour:'2-digit', minute:'2-digit', second:'2-digit', hourCycle};
    if (timeZone) options.timeZone = timeZone;
    const key = [preset.value, hourCycle, timeZone || 'local'].join('|');
    let formatter = formatters.get(key);
    if (!formatter) {
        try { formatter = new Intl.DateTimeFormat(preset.value === 'locale' ? undefined : 'en-GB', options); }
        catch { delete options.timeZone; formatter = new Intl.DateTimeFormat(preset.value === 'locale' ? undefined : 'en-GB', options); }
        formatters.set(key, formatter);
    }
    if (preset.value === 'locale') return formatter.format(date);
    const parts = Object.fromEntries(formatter.formatToParts(date).map(part => [part.type, part.value]));
    return preset.render(parts) + ' ' + [parts.hour, parts.minute, parts.second].join(':') + (parts.dayPeriod ? ' ' + parts.dayPeriod : '');
}

/** Keep rendered timestamps in sync when settings change in another tab. */
export function dateTimeLabel(node, seconds, prefix = '', suffix = '', timeZone = '') {
    node.dataset.dateTime = String(seconds);
    node.dataset.datePrefix = prefix;
    node.dataset.dateSuffix = suffix;
    if (timeZone) node.dataset.dateZone = timeZone;
    updateDateTimeLabel(node);
    return node;
}
function updateDateTimeLabel(node) {
    node.textContent = (node.dataset.datePrefix || '') + formatDateTime(node.dataset.dateTime, node.dataset.dateZone) + (node.dataset.dateSuffix || '');
    node.title = node.textContent;
}
window.addEventListener('storage', event => {
    if (event.key !== null && !event.key.startsWith('fileMagician.datetime.')) return;
    for (const node of document.querySelectorAll('[data-date-time]')) updateDateTimeLabel(node);
    window.dispatchEvent(new Event('datetimechange'));
});
