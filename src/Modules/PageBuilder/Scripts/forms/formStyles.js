export const formStyles = `
.formFieldSlot[hidden],form[data-fm-inbox] [hidden]{display:none!important}
form[data-fm-inbox] [role=status]{grid-column:1/-1;flex-basis:100%;font-size:.94em;line-height:1.5;overflow-wrap:anywhere}
.contactForm .formFieldsGrid{gap:18px 16px}
.contactForm .button:enabled{cursor:pointer}
.contactForm .formFieldSlot:has(> .formChoice){align-self:end}
.contactForm .formField{gap:6px}
.contactForm .formField>span:first-child,.contactForm legend{font-size:.9em;font-weight:620;letter-spacing:.005em;padding-inline:0}
.contactForm .formField :is(input,textarea,select){
    min-width:0;min-height:46px;padding:10px 13px;line-height:1.45;
    box-shadow:0 1px 2px #1320380a;
}
.contactForm .fields-filled .formField :is(input,textarea,select){
    border-color:transparent;background-color:color-mix(in srgb,var(--input) 93%,var(--ink));box-shadow:none
}
.contactForm .fields-line .formField :is(input,textarea,select){
    border-width:0 0 1px;border-radius:0;background-color:transparent;padding-inline-start:0;box-shadow:none
}
.contactForm .formField :is(input,textarea,select):hover{border-color:var(--accent)}
.contactForm .formField :is(input,textarea,select):focus{
    outline:2px solid var(--accent);outline-offset:0;box-shadow:0 0 0 5px color-mix(in srgb,var(--accent) 13%,transparent)
}
.formSelect{position:relative;display:block;min-width:0}
.contactForm .formField .formSelect select{appearance:none;padding-inline-end:38px;text-overflow:ellipsis;cursor:pointer}
.formSelect::after{
    content:"";position:absolute;inset-inline-end:16px;top:50%;width:7px;height:7px;pointer-events:none;
    border:solid currentColor;border-width:0 2px 2px 0;transform:translateY(-70%) rotate(45deg)
}
.contactForm .formSelect option{background:var(--input);color:var(--ink)}
.contactForm .formSelect select:has(option[value=""]:checked),.contactForm ::placeholder{
    color:color-mix(in srgb,var(--ink) 72%,var(--input));opacity:1
}
@supports (appearance:base-select){
    .contactForm .formField .formSelect select,.formSelect select::picker(select){appearance:base-select}
    .formSelect select::picker-icon{display:none}
    .formSelect select::picker(select){
        border-radius:var(--form-radius);border:1px solid var(--border);padding:4px;background:var(--input);
        color:var(--ink);box-shadow:0 8px 30px #10182922;margin-block:5px
    }
    .formSelect:has(select:open)::after{transform:translateY(-25%) rotate(225deg)}
    .contactForm .formSelect option{padding:10px 12px;border-radius:calc(var(--form-radius) * .7);min-height:42px}
    .contactForm .formSelect option:is(:checked,:hover,:focus-visible){background:color-mix(in srgb,var(--accent) 12%,var(--input))}
    .contactForm .formSelect option:checked{font-weight:600}
    .formSelect option::checkmark{order:1;margin-inline-start:auto;color:var(--accent)}
}
.formOptions{display:flex;flex-wrap:wrap;gap:8px;margin-top:6px}
.contactForm .formChoice{
    display:flex;align-items:center;gap:10px;min-height:44px;padding:10px 14px;cursor:pointer;
    font-weight:500;line-height:1.4;text-align:start;border-radius:var(--form-radius);border:1px solid var(--border);background:var(--input)
}
.contactForm .choices-cards .formOptions .formChoice{flex:1 1 128px}
.contactForm .choices-pills .formChoice{border-radius:28px;padding-inline:16px}
.contactForm .choices-simple .formChoice{padding-inline:0;border-color:transparent;background:transparent}
.contactForm .choices-simple .formOptions{column-gap:20px}
.contactForm .formChoice:hover{border-color:var(--accent)}
.contactForm .formChoice:has(:checked){
    border-color:var(--accent);background:color-mix(in srgb,var(--accent) 10%,var(--input))
}
.contactForm .choices-simple .formChoice:is(:hover,:has(:checked)){border-color:transparent;background:none;color:var(--link)}
.contactForm .formChoice input{
    appearance:none;display:grid;place-items:center;flex:none;width:19px;height:19px;padding:0;margin:0;cursor:pointer;
    border:1.5px solid color-mix(in srgb,var(--ink) 58%,var(--input));border-radius:5px;accent-color:var(--button)
}
.contactForm .formChoice input[type=radio]{border-radius:50%}
.contactForm .formChoice input:checked{background:var(--button);border-color:var(--button)}
.contactForm .formChoice input:checked::after{content:"";width:9px;height:9px;background:var(--button-ink);border-radius:50%}
.contactForm .formChoice input[type=checkbox]:checked::after{
    width:12px;height:10px;border-radius:0;clip-path:polygon(0 48%,12% 33%,39% 63%,88% 0,100% 13%,40% 95%)
}
.contactForm .formChoice input:focus-visible{outline:2px solid var(--accent);outline-offset:3px}
@media(prefers-reduced-motion:no-preference){
    .contactForm :is(.formChoice,input,select,textarea){transition:background-color .16s,border-color .16s,box-shadow .16s}
}
@media(forced-colors:active){
    .contactForm .formChoice input,.contactForm .formField .formSelect select{appearance:auto}
    .contactForm .formChoice input:checked::after,.formSelect::after{display:none}
}
`;
