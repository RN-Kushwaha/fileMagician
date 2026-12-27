export const themeColors = {
    accent:'Accent', background:'Page background', ink:'Text', border:'Border color',
    link:'Link', linkHover:'Link hover', button:'Button background', buttonInk:'Button text', buttonHover:'Button hover',
    card:'Card background', cardHover:'Card hover', form:'Form background', input:'Field background',
};
export const themeSizes = {
    cardRadius:['Card radius', 48], buttonRadius:['Button radius', 48], formRadius:['Form and field radius', 48],
    cardBorder:['Card border width', 4], buttonBorder:['Button border width', 4], formBorder:['Form and field border width', 4],
};
export const paddingLimit = 96;
export const buttonSizes = {
    small:{label:'Small',block:6,inline:12,font:'.875em'},
    normal:{label:'Normal',block:9,inline:16,font:'1em'},
    large:{label:'Large',block:12,inline:22,font:'1.125em'},
};
export const themeGradients = {
    sectionGradient:'Sections', cardGradient:'Cards', buttonGradient:'Buttons', textGradient:'Headings',
};

export const typefaces = {
    system:{label:'System sans', stack:'system-ui,sans-serif'},
    humanist:{label:'Humanist sans', stack:'"Trebuchet MS",system-ui,sans-serif'},
    serif:{label:'Editorial serif', stack:'Georgia,"Times New Roman",serif'},
    mono:{label:'Monospace', stack:'ui-monospace,Menlo,Consolas,monospace'},
};

export const defaultTheme = {
    accent:'#415ac9', background:'#f8fafc', ink:'#18243a', border:'#cbd5e1', link:'#334ab3', linkHover:'#20348c',
    button:'#415ac9', buttonInk:'#ffffff', buttonHover:'#3045a8', card:'#eef2f7', cardHover:'#e4eaf3',
    form:'#eef2f7', input:'#ffffff', cardRadius:12, buttonRadius:8, formRadius:8, cardBorder:0, buttonBorder:0, formBorder:1,
    cardPaddingBlock:null, cardPaddingInline:null, buttonSize:'normal', buttonPadding:{},
    sectionGradient:null, cardGradient:null, buttonGradient:null, textGradient:null,
    bodyTypeface:'system', headingTypeface:'',
};
export const skins = {
    classic:{label:'Classic',cardPaddingBlock:20,cardPaddingInline:22},
    editorial:{label:'Editorial',cardPaddingBlock:24,cardPaddingInline:20, accent:'#885d36', background:'#fffaf0', ink:'#342717', border:'#cdb99d',
        link:'#78502d', linkHover:'#563720', button:'#78502d', buttonHover:'#563720', card:'#f4e9d6', cardHover:'#ebe0cc',
        form:'#f4e9d6', input:'#fffaf0', cardRadius:0, buttonRadius:0, formRadius:0, cardBorder:1, headingTypeface:'serif'},
    midnight:{label:'Midnight',cardPaddingBlock:22,cardPaddingInline:24,
        sectionGradient:{start:'#202942',end:'#192437',angle:125}, accent:'#a6b6ff', background:'#131a2b', ink:'#eef1ff', border:'#46536e',
        link:'#acbcff', linkHover:'#d1d9ff', button:'#4354aa', buttonHover:'#354486', card:'#202942', cardHover:'#293552',
        form:'#202942', input:'#182137', cardBorder:1},
    garden:{label:'Garden',cardPaddingBlock:24,cardPaddingInline:24, accent:'#1a6850', background:'#f3faf5', ink:'#163a2c', border:'#aecaba',
        link:'#176247', linkHover:'#10432f', button:'#176247', buttonHover:'#10432f', card:'#e1f1e6', cardHover:'#d3eadc',
        form:'#e1f1e6', input:'#ffffff', cardRadius:18, buttonRadius:24, formRadius:14, headingTypeface:'humanist'},
    studio:{label:'Studio',cardPaddingBlock:24,cardPaddingInline:20,cardRadius:6, accent:'#8c3280', background:'#ffffff', ink:'#311d38', border:'#dbc5df',
        link:'#883176', linkHover:'#68255d', button:'#883176', buttonHover:'#68255d', card:'#f6ecf6', cardHover:'#f1e2f2',
        form:'#f6ecf6', buttonGradient:{start:'#883176',end:'#4b438c',angle:115},headingTypeface:'serif'},
    coast:{label:'Coast',cardPaddingBlock:22,cardPaddingInline:24,
        sectionGradient:{start:'#e4f1ef',end:'#f1f7f6',angle:110},accent:'#00706d',background:'#f3faf9',ink:'#132c37',border:'#a8c9c6',link:'#006864',linkHover:'#004b49',
        button:'#006864',buttonHover:'#004b49',card:'#e4f1ef',cardHover:'#d6eae7',form:'#e4f1ef',input:'#ffffff',
        cardRadius:16,buttonRadius:10,formRadius:10,headingTypeface:'humanist'},
    clay:{label:'Clay',cardPaddingBlock:26,cardPaddingInline:22,accent:'#934322',background:'#fdf7f1',ink:'#34241f',border:'#d9beac',link:'#873d1e',linkHover:'#642c15',
        button:'#873d1e',buttonHover:'#642c15',card:'#f2e4da',cardHover:'#edddd0',form:'#f2e4da',input:'#ffffff',
        cardRadius:8,buttonRadius:4,formRadius:6,headingTypeface:'serif'},
    graphite:{label:'Graphite',cardPaddingBlock:18,cardPaddingInline:18,accent:'#414b61',background:'#f7f8fa',ink:'#20242e',border:'#bbc3cf',link:'#34465f',linkHover:'#1c2e49',
        button:'#34465f',buttonHover:'#1c2e49',card:'#edf0f4',cardHover:'#e2e7ee',form:'#edf0f4',input:'#ffffff',
        cardRadius:4,buttonRadius:4,formRadius:4,cardBorder:1,headingTypeface:'system'},
    spectrum:{label:'Spectrum',cardPaddingBlock:22,cardPaddingInline:24,accent:'#5536ab',background:'#faf9ff',ink:'#211735',border:'#d6cde7',
        link:'#5634a8',linkHover:'#352065',button:'#5634a8',buttonHover:'#36206d',card:'#f1edf9',cardHover:'#e8e0f5',form:'#f1edf9',input:'#ffffff',
        sectionGradient:{start:'#f1e8ff',end:'#e3f3ff',angle:115},buttonGradient:{start:'#5634a8',end:'#39458f',angle:120},
        cardRadius:16,buttonRadius:10,formRadius:12},
};

const color = value => typeof value === 'string' && /^#[0-9a-f]{6}$/i.test(value);
const padding = value => Number.isInteger(value) ? Math.max(0,Math.min(paddingLimit,value)) : null;
export function readGradient(value) {
    if (!value || !color(value.start) || !color(value.end) || !Number.isInteger(value.angle)
        || value.angle < 0 || value.angle > 360) return null;
    const gradient = {start:value.start,end:value.end,angle:value.angle};
    if (value.type === 'radial') gradient.type = 'radial';
    if (color(value.middle)) gradient.middle = value.middle;
    return gradient;
}

export function readTheme(raw) {
    const theme = {...defaultTheme};
    for (const key of Object.keys(themeColors)) if (color(raw?.[key])) theme[key] = raw[key];
    for (const [key,[,max]] of Object.entries(themeSizes)) {
        if (Number.isInteger(raw?.[key])) theme[key] = Math.max(0, Math.min(max, raw[key]));
    }
    theme.cardPaddingBlock = padding(raw?.cardPaddingBlock);
    theme.cardPaddingInline = padding(raw?.cardPaddingInline);
    if (typeof raw?.buttonSize === 'string' && Object.hasOwn(buttonSizes,raw.buttonSize)) theme.buttonSize = raw.buttonSize;
    theme.buttonPadding = {};
    for (const size of Object.keys(buttonSizes)) {
        const block = padding(raw?.buttonPadding?.[size]?.block);
        const inline = padding(raw?.buttonPadding?.[size]?.inline);
        if (block !== null || inline !== null) theme.buttonPadding[size] = {block,inline};
    }
    for (const key of Object.keys(themeGradients)) theme[key] = readGradient(raw?.[key]);
    for (const key of ['bodyTypeface','headingTypeface']) if (Object.hasOwn(typefaces,raw?.[key])) theme[key] = raw[key];
    return theme;
}

export function gradientCss(value) {
    const gradient = readGradient(value);
    if (!gradient) return '';
    const colors = [gradient.start,gradient.middle,gradient.end].filter(Boolean).join(',');
    return gradient.type === 'radial' ? `radial-gradient(circle,${colors})` : `linear-gradient(${gradient.angle}deg,${colors})`;
}

export const blockGradients = {backgroundGradient:'Block background', buttonGradient:'Button background', textGradient:'Block text'};
