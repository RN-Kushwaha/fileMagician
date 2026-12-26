export const blockSpacingFields = {
    top:['Top margin (px)','margin-block-start',480],
    bottom:['Bottom margin (px)','margin-block-end',480],
    radius:['Component corner radius (px)','--component-radius',96],
    paddingBlock:['Vertical padding (px)','--component-padding-block',96],
    paddingInline:['Horizontal padding (px)','--component-padding-inline',96],
    topbarFontSize:['Top bar font size (px)','--topbar-font-size',32,10],
};

export function readBlockSpacing(value) {
    return Object.fromEntries(Object.entries(blockSpacingFields)
        .filter(([key]) => Number.isInteger(value?.[key]))
        .map(([key,[,,max,min = 0]]) => [key,Math.max(min,Math.min(max,value[key]))]));
}

export function addBlockSpacingControls(parent,block,remember,changed) {
    const panel = document.createElement('details');
    panel.className = 'builderSettingsGroup';
    const topBar = block.layout === 'topbar';
    panel.open = topBar;
    const title = document.createElement('summary');
    title.textContent = 'Spacing';
    panel.append(title);
    const fields = document.createElement('div');
    fields.className = 'inspectorSettings builderColors';
    panel.append(fields);
    for (const [key,[name,,max,min = 0]] of Object.entries(blockSpacingFields)) {
        if (key === 'topbarFontSize' && !(topBar && block.type === 'cta')) continue;
        const label = document.createElement('label');
        label.className = 'inspectorField';
        const caption = document.createElement('span');
        caption.textContent = topBar && key === 'radius' ? 'Top bar corner radius (px)' : name;
        const input = document.createElement('input');
        const value = block.spacing?.[key] ?? (key === 'radius' ? block.navigation?.ribbon?.ribbonRadius : undefined);
        Object.assign(input,{type:'number',min,max,step:1,placeholder:key === 'top' || key === 'bottom' ? '0' : 'Theme',value:value ?? ''});
        input.onfocus = remember;
        input.oninput = () => {
            if (!input.validity.valid) return;
            if (key === 'radius' && topBar && block.navigation?.ribbon) delete block.navigation.ribbon.ribbonRadius;
            const spacing = readBlockSpacing({...block.spacing,[key]:input.valueAsNumber});
            if (Object.keys(spacing).length) block.spacing = spacing;
            else delete block.spacing;
            changed();
        };
        label.append(caption,input);
        fields.append(label);
    }
    parent.append(panel);
}
