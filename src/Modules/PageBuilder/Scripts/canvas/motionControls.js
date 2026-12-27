import { byId } from '../../../../Shared/Scripts/api.js';
import { blockMotion, defaultMotion, effects, readMotion, startPageMotion } from './motion.js';

export function mountMotionControls({list, label, selection, select, getDefault, setMotion, getStagger, setStagger, preview}) {
    const target = byId('builderMotionBlock');
    const effect = byId('builderMotionEffect');
    const settings = byId('builderMotionSettings');
    const inheritance = byId('builderMotionOverride');
    const trigger = byId('builderMotionTrigger');
    const duration = byId('builderMotionDuration');
    const delay = byId('builderMotionDelay');
    const stagger = byId('builderMotionStagger');
    const repeat = byId('builderMotionRepeat');
    const previewButton = byId('builderMotionPreview');
    const motionPreference = matchMedia('(prefers-reduced-motion: reduce)');
    let useBlock = false;
    let current;
    let effective;

    function sync() {
        const blocks = list();
        if (!blocks[selection()]) useBlock = false;
        const selected = useBlock ? blocks[selection()] : null;
        target.replaceChildren(new Option('Site defaults','site'),...blocks.map((block,index) => new Option(label(block),index)));
        target.value = selected ? String(selection()) : 'site';
        effect.replaceChildren(...(selected ? [new Option('Use site default','inherit')] : []),
            new Option('None',''),...Object.entries(effects).map(([id,name]) => new Option(name,id)));
        current = selected ? selected.motion : getDefault();
        effective = selected ? blockMotion(selected,getDefault()) : readMotion(current);
        const inherits = selected && current === undefined;
        effect.value = inherits ? 'inherit' : current?.effect ?? '';
        inheritance.hidden = !inherits;
        inheritance.textContent = effective ? 'Site default · ' + effects[effective.effect] : 'Site default · None';
        settings.hidden = !current;
        trigger.value = current?.trigger ?? defaultMotion.trigger;
        duration.value = current?.duration ?? defaultMotion.duration;
        delay.value = current?.delay ?? defaultMotion.delay;
        byId('builderMotionStaggerLabel').hidden = !!selected;
        stagger.value = getStagger();
        repeat.checked = current?.repeat ?? false;
        byId('builderMotionRepeatLabel').hidden = trigger.value !== 'scroll';
        syncPreference();
    }

    function syncPreference() {
        previewButton.disabled = motionPreference.matches || !list().length;
        byId('builderMotionPreviewControls').hidden = useBlock ? !effective
            : !list().some(block => blockMotion(block,getDefault()));
        byId('builderMotionPreference').hidden = !motionPreference.matches;
    }
    motionPreference.addEventListener('change',syncPreference);
    target.onchange = () => {
        useBlock = target.value !== 'site';
        if (useBlock) select(Number(target.value));
        sync();
    };
    for (const input of [effect,trigger,duration,delay,repeat]) {
        input.onchange = () => {
            const value = effect.value === 'inherit' ? undefined : readMotion({
                effect:effect.value, trigger:trigger.value, duration:duration.valueAsNumber,
                delay:delay.valueAsNumber, repeat:repeat.checked,
            });
            setMotion(useBlock,value);
            sync();
        };
    }
    stagger.onchange = () => {
        if (stagger.validity.valid && stagger.value !== '') setStagger(stagger.valueAsNumber);
        stagger.value = getStagger();
    };
    previewButton.onclick = () => preview(useBlock, effective);
    return sync;
}

export function previewMotion(doc, blocks, focus, stagger, single) {
    const sections = [...(doc?.querySelector('main')?.children ?? [])];
    if (!sections.length) return;
    sections[focus]?.scrollIntoView({block:'center',behavior:'instant'});
    const visible = [];
    for (const [index,element] of sections.entries()) {
        const motion = blocks[index];
        if (!motion || (single && index !== focus)) continue;
        const box = element.getBoundingClientRect();
        if (box.bottom <= 0 || box.top >= doc.defaultView.innerHeight) continue;
        element.removeAttribute('data-revealing');
        element.dataset.motion = motion.effect;
        element.style.setProperty('--motion-duration',motion.duration + 'ms');
        element.style.setProperty('--motion-delay',motion.delay + 'ms');
        visible.push(element);
    }
    // Commit the reset so subsequent clicks replay the same effect.
    doc.body.getBoundingClientRect();
    startPageMotion(doc,visible,stagger);
}
