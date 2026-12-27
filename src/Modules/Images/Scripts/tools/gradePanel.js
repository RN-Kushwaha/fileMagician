/** Preview tone updates while preserving one undo step per slider gesture. */
import { byId } from '../../../../Shared/Scripts/api.js';
import { rasterTarget } from './grade.js';
import { applyEffects } from '../project.js';

const looks = {
    Clear:{contrast:14,saturation:10,brightness:4},
    Warm:{warmth:32,sepia:18,contrast:8},
    Mono:{grayscale:100,contrast:16},
    Cool:{warmth:-34,saturation:14,contrast:10},
};

export function setupGradePanel(canvas, commit) {
    const panel = byId('gradeControls');
    const sliders = [...panel.querySelectorAll('[data-grade]')];
    let timer;
    const current = () => rasterTarget(canvas);
    const updateOutput = (input, value) => {
        input.closest('.gradeSlider').querySelector('output').value = value + (input.dataset.grade === 'hue' ? '°' : '%');
    };
    const sync = () => {
        clearTimeout(timer);
        const image = current();
        panel.hidden = !image;
        for (const input of sliders) {
            input.value = image?.grade?.[input.dataset.grade] ?? 0;
            updateOutput(input,input.value);
        }
        byId('resetGrade').disabled = !Object.keys(image?.grade ?? {}).length;
    };
    const update = (image, values) => {
        applyEffects(image,image.effects ?? [],values);
        canvas.requestRenderAll();
    };
    for (const input of sliders) {
        const values = image => ({...image.grade,[input.dataset.grade]:input.valueAsNumber});
        input.oninput = () => {
            updateOutput(input,input.value);
            clearTimeout(timer);
            const image = current();
            if (image) {
                const next = values(image);
                timer = setTimeout(() => {
                    if (image === current()) update(image,next);
                },55);
            }
        };
        input.onchange = () => {
            clearTimeout(timer);
            const image = current();
            if (!image) return;
            update(image,values(image));
            commit();
        };
        for (const button of input.parentElement.querySelectorAll('[data-grade-step]')) {
            button.onclick = () => {
                const previous = input.valueAsNumber;
                input.stepUp(Number(button.dataset.gradeStep));
                if (input.valueAsNumber !== previous) input.onchange();
            };
        }
    }
    for (const button of panel.querySelectorAll('[data-grade-look], #resetGrade')) {
        button.onclick = () => {
            clearTimeout(timer);
            const image = current();
            if (!image) return;
            update(image,looks[button.dataset.gradeLook] ?? {});
            commit();
        };
    }
    return sync;
}
