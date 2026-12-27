export const gradientPresets = [
    ['Aurora','#092f43','#5935a2','#087b7f'],
    ['Blue hour','#102a54','#354f9c'],
    ['Glacier','#e7f7ff','#9bcfea'],
    ['Ocean floor','#102238','#155366'],
    ['Lagoon','#126270','#154f91'],
    ['Rain glass','#e2eff6','#bacde2'],
    ['Lavender mist','#f5eeff','#c7b7ea'],
    ['Blackberry','#331640','#7b2862'],
    ['Orchid','#452775','#9a316a'],
    ['Plum dusk','#482741','#342155'],
    ['Pink quartz','#fff0f2','#f3bed3'],
    ['Raspberry','#801348','#ad3155'],
    ['Coral reef','#f9c4ba','#ffd7a6'],
    ['Ember','#5c281a','#712941','#9d4422'],
    ['Peach sorbet','#fff2b8','#ffd1b4'],
    ['Golden hour','#fff2ca','#efb84c'],
    ['Bronze','#4d3027','#8a541f'],
    ['Champagne','#f7efd9','#e2c5a4'],
    ['Forest floor','#1a3829','#276047'],
    ['Mint tea','#e4faea','#b6e1d1'],
    ['Moss','#2e462e','#566633'],
    ['Matcha cream','#f4f4d5','#c8d79c'],
    ['Seagrass','#154340','#216b55'],
    ['Pistachio','#f6f7dc','#b5dfd8','#d9edd2'],
    ['Linen','#fbf9f0','#e6dfd1'],
    ['Slate','#232c3c','#4c576b'],
    ['Espresso','#32251f','#655145'],
    ['Porcelain','#f8fafc','#dce3ed'],
    ['Silver lilac','#e4e9ef','#ded6e9'],
    ['Graphite','#202127','#484b56'],
].map(([name,start,end,middle]) => ({
    name, gradient: middle ? {start,end,angle:125,middle} : {start,end,angle:125},
}));

function hueColor(hue, saturation, lightness) {
    const spread = saturation * Math.min(lightness,1 - lightness);
    const channel = offset => {
        const position = (offset + hue / 30) % 12;
        const value = lightness - spread * Math.max(-1,Math.min(position - 3,9 - position,1));
        return Math.round(value * 255).toString(16).padStart(2,'0');
    };
    return '#' + [0,8,4].map(channel).join('');
}

export function generateGradient(current) {
    const hue = Math.random() * 360;
    const second = (hue + 35 + Math.random() * 68) % 360;
    const lightness = Math.random() < .5 ? .28 : .79;
    const gradient = {...current,
        start:hueColor(hue,.6,lightness),
        end:hueColor(second,.67,lightness + .13),
    };
    if (current.middle) gradient.middle = hueColor((hue + ((second - hue + 360) % 360) / 2) % 360,.58,lightness + .055);
    return gradient;
}
