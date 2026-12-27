export function readFooterGroups(value) {
    if (!Array.isArray(value)) return [];
    const string = (s,max) => typeof s === 'string' ? s.slice(0,max) : '';
    return value.slice(0,8).map(group => ({
        title:string(group?.title,120),
        links:(Array.isArray(group?.links) ? group.links : []).slice(0,16).map(link =>
            ({label:string(link?.label,120),url:string(link?.url,2000)})),
    }));
}

export function editFooterGroups(parent,block,pages,remember,changed) {
    const panel = document.createElement('details');
    panel.className = 'builderSettingsGroup builderFooterGroups';
    const summary = document.createElement('summary');
    summary.textContent = 'Footer link groups';
    panel.append(summary);
    parent.append(panel);
    const controls = document.createElement('div');
    panel.append(controls);
    const groups = block.groups ?? [];
    function action(parent,label,change) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = label;
        button.onclick = () => {
            remember();
            change();
            block.groups = groups;
            render();
            changed();
        };
        parent.append(button);
    }
    function input(parent,label,object,key,max) {
        const wrapper = document.createElement('label');
        wrapper.className = 'inspectorField';
        wrapper.textContent = label;
        const field = document.createElement('input');
        field.value = object[key];
        field.maxLength = max;
        field.onfocus = remember;
        field.oninput = () => { object[key] = field.value; changed(); };
        wrapper.append(field);
        parent.append(wrapper);
        return field;
    }
    function render() {
        controls.replaceChildren();
        for (const [i,group] of groups.entries()) {
            const box = document.createElement('fieldset');
            const legend = document.createElement('legend');
            legend.textContent = 'Group ' + (i + 1);
            box.append(legend);
            input(box,'Group heading',group,'title',120).dataset.property = 'footer-' + i + '-title';
            for (const [j,link] of group.links.entries()) {
                const row = document.createElement('div');
                row.className = 'builderFooterLink';
                box.append(row);
                input(row,'Link label',link,'label',120).dataset.property = 'footer-' + i + '-' + j;
                const url = input(row,'Destination',link,'url',2000);
                const picker = document.createElement('select');
                picker.setAttribute('aria-label','Choose a site page');
                picker.append(new Option('Choose a site page',''),...pages.map(p => new Option(p.title,p.id + '.html')));
                picker.onchange = () => {
                    if (!picker.value) return;
                    remember();
                    url.value = link.url = picker.value;
                    picker.selectedIndex = 0;
                    changed();
                };
                row.append(picker);
                if (j) action(row,'Move link up',() => group.links.splice(j-1,0,...group.links.splice(j,1)));
                action(row,'Remove link',() => group.links.splice(j,1));
            }
            if (group.links.length < 16) action(box,'Add link',() => group.links.push({label:'',url:''}));
            if (i) action(box,'Move group up',() => groups.splice(i-1,0,...groups.splice(i,1)));
            action(box,'Remove group',() => groups.splice(i,1));
            controls.append(box);
        }
        if (groups.length < 8) action(controls,'Add group',() => groups.push({title:'',links:[{label:'',url:''}]}));
    }
    render();
}
