/** Vector presets share one layout for their thumbnails and editable Fabric layers. */
import { IText, Rect } from 'fabric';
import { groupAsset } from '../project.js';

const width = 120;
const height = 72;
const svgNamespace = 'http://www.w3.org/2000/svg';
const font = 'Arial';
const rect = (x, y, width, height, fill, label, radius = 0) => ({x, y, width, height, fill, label, radius});
const label = (x, y, text, size, fill, bold = false) => ({x, y, text, size, fill, bold});
const card = fill => rect(0, 0, width, height, fill, 'Background', 8);
const white = '#ffffff';
const ink = '#17263f';
const muted = '#51637e';

export const presets = [
    {name:'Event poster', category:'Social', parts:[
        card('#312e81'), rect(80, 0, 40, 72, '#493cc5', 'Color block', 8),
        label(10, 15, 'LIVE EVENT', 8, '#c7d2fe', true),
        label(10, 34, 'Design night', 14, white, true),
        label(10, 56, 'FRI  •  7 PM', 8, white),
    ]},
    {name:'Product launch', category:'Social', parts:[
        card('#103f39'), rect(85, 12, 25, 48, '#167568', 'Color block', 6),
        label(10, 17, 'JUST LAUNCHED', 7, '#a7f3d0', true),
        label(10, 35, 'Meet Nova', 13, white, true),
        label(10, 55, 'Available today', 8, '#a7f3d0'),
    ]},
    {name:'Testimonial', category:'Social', parts:[
        card('#fbecdc'), label(9, 22, '“', 27, '#924225', true),
        label(12, 37, 'Made our day.', 13, ink, true),
        label(12, 57, '— Alex Morgan', 8, muted),
    ]},
    {name:'Photo caption', category:'Layout', parts:[
        card('#162338'), rect(0, 49, 120, 23, '#253955', 'Caption strip', 6),
        label(12, 56, 'FIELD NOTES', 6, '#a5c1ef', true),
        label(12, 65, 'Somewhere north', 9, white, true),
    ]},
    {name:'Section divider', category:'Layout', parts:[
        card('#dcedff'), label(10, 22, '01', 11, '#224c93', true),
        label(10, 41, 'Overview', 15, ink, true),
        rect(10, 56, 100, 2, '#467bd3', 'Rule'),
    ]},
    {name:'Title and subtitle', category:'Layout', parts:[
        card('#fae9ff'), label(10, 29, 'A new chapter', 14, ink, true),
        label(10, 47, 'Add your story here', 9, '#653579'),
        rect(10, 58, 24, 3, '#9447b0', 'Accent', 1),
    ]},
    {name:'Metric card', category:'Reports', parts:[
        card('#e5f5f1'), label(10, 16, 'WEEKLY VISITS', 7, '#22655a', true),
        label(10, 39, '2,480', 21, ink, true),
        label(10, 59, '+12% this week', 8, '#22655a', true),
    ]},
    {name:'Bar chart', category:'Reports', parts:[
        card('#e9efff'), label(10, 13, 'Quarterly sales', 9, ink, true),
        rect(10, 61, 100, 1, '#506c9e', 'Baseline'),
        rect(17, 39, 15, 22, '#416bb6', 'First bar', 2),
        rect(41, 32, 15, 29, '#416bb6', 'Second bar', 2),
        rect(65, 36, 15, 25, '#416bb6', 'Third bar', 2),
        rect(89, 24, 15, 37, '#214889', 'Fourth bar', 2),
    ]},
    {name:'Progress tracker', category:'Reports', parts:[
        card('#182744'), label(10, 19, 'Project progress', 10, white, true),
        rect(10, 34, 100, 8, '#375075', 'Track', 4),
        rect(10, 34, 72, 8, '#a0bef9', 'Progress fill', 4),
        label(10, 56, '72% complete', 9, '#c9dbfa'),
    ]},
    {name:'Checklist', category:'Reports', parts:[
        card('#e5f6e8'), label(10, 14, 'Launch checklist', 9, ink, true),
        rect(10, 27, 8, 8, '#276546', 'Completed box', 2),
        rect(10, 40, 8, 8, '#ffffff', 'Pending box', 2),
        rect(10, 53, 8, 8, '#ffffff', 'Pending box', 2),
        label(24, 31, 'Review draft', 8, ink),
        label(24, 44, 'Check links', 8, ink),
        label(24, 57, 'Publish', 8, ink),
    ]},
    {name:'Search field', category:'Web UI', parts:[
        card('#edf3ff'), label(10, 16, 'SEARCH', 7, muted, true),
        rect(10, 27, 100, 26, white, 'Input field', 5),
        label(19, 40, 'Find an item', 9, '#526784'),
        label(92, 40, '↵', 12, '#2b568d', true),
    ]},
    {name:'Toggle settings', category:'Web UI', parts:[
        card('#eff5f4'), label(10, 17, 'Preferences', 11, ink, true),
        label(10, 45, 'Notifications', 8, muted),
        rect(79, 37, 30, 15, '#21785f', 'Toggle track', 8),
        rect(94, 39, 11, 11, white, 'Toggle thumb', 6),
    ]},
    {name:'Tab navigation', category:'Web UI', parts:[
        card('#e6ebff'), label(10, 20, 'Workspace', 11, ink, true),
        rect(8, 38, 43, 21, '#2f4a9c', 'Selected tab', 4),
        label(13, 49, 'Overview', 8, white, true), label(58, 49, 'Activity', 8, '#354570'),
        label(91, 49, 'Files', 8, '#354570'),
    ]},
    {name:'Pricing card', category:'Web UI', parts:[
        card('#212c48'), label(10, 14, 'STUDIO PLAN', 7, '#cfdbff', true),
        label(10, 34, '$24', 19, white, true), label(50, 37, '/ month', 8, '#cfdbff'),
        rect(10, 50, 100, 15, '#dce6ff', 'Button', 3), label(37, 58, 'Choose plan', 8, '#182d58', true),
    ]},
    {name:'Sign-in mockup', category:'Web UI', parts:[
        card('#e9f0f8'), label(10, 15, 'Welcome back', 12, ink, true),
        rect(10, 27, 100, 17, white, 'Email field', 3), label(17, 35, 'Email address', 8, muted),
        rect(10, 49, 100, 15, '#254b81', 'Continue button', 3), label(43, 57, 'Continue', 8, white, true),
    ]},
    {name:'Info banner', category:'Callouts', parts:[
        card('#dcefff'), rect(0, 0, 6, 72, '#2562ae', 'Accent'),
        label(14, 24, 'Heads up', 13, '#193f75', true),
        label(14, 49, 'Add a useful note', 9, '#193f75'),
    ]},
    {name:'Warning banner', category:'Callouts', parts:[
        card('#fff0cf'), rect(0, 0, 6, 72, '#a85d13', 'Accent'),
        label(14, 24, 'Take note', 13, '#702d0c', true),
        label(14, 49, 'Include an important detail', 8, '#702d0c'),
    ]},
    {name:'Success banner', category:'Callouts', parts:[
        card('#e2faee'), rect(0, 0, 6, 72, '#24714a', 'Accent'),
        label(14, 24, 'Completed', 13, '#11432d', true),
        label(14, 49, 'Add a short update', 9, '#11432d'),
    ]},
    {name:'Limited offer', category:'Social', parts:[
        card('#641838'), label(10, 16, 'THIS WEEK ONLY', 7, '#ffd6e5', true),
        label(10, 36, '30% off', 19, white, true),
        rect(10, 51, 100, 14, '#9b305a', 'Offer band', 3), label(17, 58, 'USE CODE STUDIO', 7, white, true),
    ]},
    {name:'Episode cover', category:'Social', parts:[
        card('#173e46'), rect(88, 14, 22, 22, '#2d7982', 'Episode number background', 11),
        label(92, 25, '05', 12, white, true), label(10, 17, 'PODCAST', 8, '#bceef0', true),
        label(10, 44, 'Creative work', 14, white, true), label(10, 58, 'THE STUDIO SERIES', 7, '#bceef0'),
    ]},
    {name:'Event ticket', category:'Layout', parts:[
        card('#f0ebff'), rect(83, 0, 37, 72, '#ddd1fc', 'Ticket stub', 7),
        label(8, 17, 'ADMIT ONE', 7, '#50327a', true), label(8, 36, 'Open studio', 12, ink, true),
        label(8, 55, 'SAT  •  3 PM', 8, muted), label(90, 36, '012', 13, '#50327a', true),
    ]},
    {name:'Two-column comparison', category:'Layout', parts:[
        card('#eaf2ff'), label(10, 13, 'Compare options', 9, ink, true),
        rect(10, 27, 47, 34, white, 'First column', 4), rect(63, 27, 47, 34, '#d5e5ff', 'Second column', 4),
        label(17, 44, 'Option A', 8, ink, true), label(70, 44, 'Option B', 8, ink, true),
    ]},
    {name:'Milestone timeline', category:'Diagrams', parts:[
        card('#eef1fb'), label(10, 14, 'Project timeline', 10, ink, true),
        rect(18, 37, 84, 2, '#7486ad', 'Timeline'),
        rect(15, 34, 8, 8, '#385d9e', 'First milestone', 4),
        rect(56, 34, 8, 8, '#385d9e', 'Second milestone', 4),
        rect(97, 34, 8, 8, '#385d9e', 'Third milestone', 4),
        label(9, 54, 'Plan', 8, ink), label(49, 54, 'Build', 8, ink), label(87, 54, 'Ship', 8, ink),
    ]},
    {name:'Process flow', category:'Diagrams', parts:[
        card('#f4edff'), label(10, 14, 'Workflow', 10, ink, true),
        rect(8, 29, 42, 25, '#58428d', 'First step', 4), rect(70, 29, 42, 25, '#58428d', 'Second step', 4),
        label(16, 42, 'Input', 9, white, true), label(54, 42, '→', 12, ink), label(76, 42, 'Review', 8, white, true),
    ]},
    {name:'Editorial headline', category:'Typography', parts:[
        card('#f4efe6'), label(10, 18, 'THE WEEKLY EDIT', 7, '#77543a', true),
        label(10, 39, 'A closer look', 15, ink, true),
        label(10, 57, 'Stories worth reading', 8, muted),
    ]},
    {name:'Pull quote', category:'Typography', parts:[
        card('#e8edff'), rect(10, 14, 3, 44, '#4c63b6', 'Quote rule', 1),
        label(19, 30, '“Make it clear.”', 12, ink, true),
        label(19, 51, '— The studio', 8, muted),
    ]},
    {name:'Name and role', category:'Typography', parts:[
        card('#20304b'), label(10, 30, 'Jamie Rivera', 14, white, true),
        label(10, 49, 'CREATIVE LEAD', 8, '#b8cef4', true),
    ]},
    {name:'Title and deck', category:'Typography', parts:[
        card('#e7f3f4'), label(10, 27, 'A wider view', 14, ink, true),
        label(10, 49, 'The story behind the work', 8, '#345b65'),
    ]},
    {name:'Section title and number', category:'Typography', parts:[
        card('#eaf0ff'), label(10, 34, '02', 26, '#365aa4', true),
        label(52, 32, 'Methods', 12, ink, true), label(52, 47, 'SECTION', 7, muted),
    ]},
    {name:'Value and unit', category:'Typography', parts:[
        card('#1a3d36'), label(10, 30, '48', 22, white, true),
        label(42, 34, 'hours', 9, '#bef4e1'), label(10, 54, 'TURNAROUND', 7, '#bef4e1', true),
    ]},
    {name:'Photo caption and credit', category:'Typography', parts:[
        card('#fcf0e3'), label(10, 28, 'At first light', 14, ink, true),
        label(10, 49, 'Photograph by Alex Morgan', 7, '#75533e'),
    ]},
    {name:'Pull number and context', category:'Typography', parts:[
        card('#eee4ff'), label(10, 27, '+36%', 20, '#4d2e83', true),
        label(10, 51, 'Growth over last month', 8, '#503b70'),
    ]},
];

export function presetPreview({parts}) {
    const svg = document.createElementNS(svgNamespace, 'svg');
    svg.setAttribute('viewBox', '0 0 ' + width + ' ' + height);
    svg.setAttribute('width', width);
    svg.setAttribute('height', height);
    for (const part of parts) {
        const element = document.createElementNS(svgNamespace, part.text ? 'text' : 'rect');
        const attributes = part.text
            ? {x:part.x, y:part.y, 'font-family':font, 'font-size':part.size,
                'font-weight':part.bold ? 'bold' : 'normal', 'dominant-baseline':'central'}
            : {x:part.x, y:part.y, width:part.width, height:part.height, rx:part.radius};
        for (const [key, value] of Object.entries({...attributes, fill:part.fill})) element.setAttribute(key, value);
        if (part.text) element.textContent = part.text;
        svg.append(element);
    }
    return svg;
}

export function presetLayer({name, parts}, imageSize) {
    const scale = Math.min(imageSize.width * .78 / width, imageSize.height * .78 / height);
    const layers = parts.map(part => {
        const position = {left:part.x, top:part.y, originX:'left', fill:part.fill};
        if (part.text) return new IText(part.text, {...position, originY:'center', label:part.text,
            fontFamily:font, fontSize:part.size, fontWeight:part.bold ? 'bold' : 'normal'});
        return new Rect({...position, originY:'top', label:part.label, strokeWidth:0,
            width:part.width, height:part.height, rx:part.radius, ry:part.radius});
    });
    const group = groupAsset(layers, name);
    group.set({left:imageSize.width / 2, top:imageSize.height / 2, originX:'center', originY:'center'});
    group.scale(scale);
    group.setCoords();
    return group;
}
