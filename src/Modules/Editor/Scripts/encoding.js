/** Lossless Unicode encoding for editor files. UTF-16 files require a BOM. */
export const encodings = [
    ['utf8', 'UTF-8'], ['utf8-bom', 'UTF-8 with BOM'],
    ['utf16le', 'UTF-16 LE'], ['utf16be', 'UTF-16 BE'],
];

export function decodeContent(content) {
    const bytes = Uint8Array.from(atob(content), char => char.charCodeAt(0));
    let encoding = 'utf8', offset = 0, decoder = 'utf-8';
    if (bytes[0] === 0xef && bytes[1] === 0xbb && bytes[2] === 0xbf) { encoding = 'utf8-bom'; offset = 3; }
    else if (bytes[0] === 0xff && bytes[1] === 0xfe) { encoding = 'utf16le'; decoder = 'utf-16le'; offset = 2; }
    else if (bytes[0] === 0xfe && bytes[1] === 0xff) { encoding = 'utf16be'; decoder = 'utf-16be'; offset = 2; }
    try {
        return {encoding, text:new TextDecoder(decoder, {fatal:true, ignoreBOM:true}).decode(bytes.subarray(offset))};
    } catch { throw new Error('This file is not valid UTF-8 or BOM-marked UTF-16.'); }
}

export function encodeContent(text, encoding = 'utf8') {
    // TextEncoder otherwise silently replaces unpaired surrogates.
    if (typeof text.isWellFormed === 'function' ? !text.isWellFormed() : /[\uD800-\uDBFF](?![\uDC00-\uDFFF])|(?<![\uD800-\uDBFF])[\uDC00-\uDFFF]/.test(text)) {
        throw new Error('The file contains an invalid Unicode character. Correct it before saving.');
    }
    let bytes;
    if (encoding === 'utf8' || encoding === 'utf8-bom') {
        const encoded = new TextEncoder().encode(text);
        if (encoding === 'utf8') bytes = encoded;
        else { bytes = new Uint8Array(encoded.length + 3); bytes.set([0xef, 0xbb, 0xbf]); bytes.set(encoded, 3); }
    } else if (encoding === 'utf16le' || encoding === 'utf16be') {
        const little = encoding === 'utf16le';
        bytes = new Uint8Array(2 + text.length * 2);
        bytes.set(little ? [0xff, 0xfe] : [0xfe, 0xff]);
        const view = new DataView(bytes.buffer);
        for (let i = 0; i < text.length; i++) view.setUint16(2 + i * 2, text.charCodeAt(i), little);
    } else throw new Error('Unsupported encoding.');
    let binary = '';
    for (let i = 0; i < bytes.length; i += 8192) binary += String.fromCharCode(...bytes.subarray(i, i + 8192));
    return btoa(binary);
}
