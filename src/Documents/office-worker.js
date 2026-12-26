/**
 * Parse Office containers away from the UI thread. Export new value-only
 * workbooks or plain paragraphs, never original macros, links or formulas.
 */
import { CFB, read, utils, write } from '@e965/xlsx';

function check(ok) {
    if (!ok) throw new Error('Unsupported, encrypted or oversized Office file.');
}

// Bound declared ZIP expansion before passing an OOXML container to the parser.
function checkZip(view) {
    const u32 = pos => view.getUint32(pos, true);
    const u16 = pos => view.getUint16(pos, true);
    let end = view.byteLength - 22;
    while (end > 0 && end >= view.byteLength - 65557 && u32(end) !== 0x06054b50) end--;
    check(end > 0 && u32(end) === 0x06054b50 && u16(end + 10) <= 2048);
    let at = u32(end + 16);
    let size = 0;
    for (let i = 0; i < u16(end + 10); i++) {
        check(u32(at) === 0x02014b50 && !(u16(at + 8) & 1));
        size += u32(at + 24);
        check(size <= 24 * 1024 * 1024);
        at += 46 + u16(at + 28) + u16(at + 30) + u16(at + 32);
    }
    check(at === end);
}

function stream(file, path) {
    const entry = CFB.find(file, '/' + path);
    check(entry?.content?.length > 0);
    return new Uint8Array(entry.content);
}

// Word 97–2003 stores the main story as character runs in a CLX piece table.
// See MS-DOC 2.4.1 for the compressed and UTF-16 offset encodings.
function binaryWord(file) {
    const bytes = stream(file, 'WordDocument');
    const doc = new DataView(bytes.buffer);
    const flags = doc.getUint16(10, true);
    check(doc.getUint16(0, true) === 0xa5ec && !(flags & 0x8100));
    const table = new DataView(stream(file, flags & 0x200 ? '1Table' : '0Table').buffer);
    const length = doc.getUint32(0x4c, true);
    check(length <= 1000000);
    let at = doc.getUint32(0x1a2, true);
    const end = at + doc.getUint32(0x1a6, true);
    check(end <= table.byteLength);
    while (at < end && table.getUint8(at) === 1) at += 3 + table.getUint16(at + 1, true);
    check(table.getUint8(at) === 2);
    const size = table.getUint32(at + 1, true);
    const pieces = (size - 4) / 12;
    at += 5;
    check(at + size <= end && Number.isInteger(pieces) && pieces > 0 && pieces <= 65536);
    let text = '';
    for (let i = 0; i < pieces && text.length < length; i++) {
        const start = table.getUint32(at + i * 4, true);
        const stop = Math.min(length, table.getUint32(at + i * 4 + 4, true));
        const fc = table.getUint32(at + (pieces + 1) * 4 + i * 8 + 2, true);
        const compressed = fc & 0x40000000;
        const offset = compressed ? (fc & 0x3fffffff) / 2 : fc;
        const limit = offset + (stop - start) * (compressed ? 1 : 2);
        check(start === text.length && stop >= start && limit <= bytes.length);
        text += new TextDecoder(compressed ? 'windows-1252' : 'utf-16le', {ignoreBOM:true}).decode(bytes.subarray(offset, limit));
    }
    check(text.length === length);
    return text.replace(/\r/g, '\n').replace(/\x07/g, '\t').replace(/[\x00-\x08\x0b-\x1f]/g, '');
}

function parse(buffer, type) {
    const view = new DataView(buffer);
    const modern = type.endsWith('x');
    check(view.getUint32(0) === (modern ? 0x504b0304 : 0xd0cf11e0));
    if (modern) checkZip(view);
    if (type.startsWith('doc')) {
        const file = CFB.read(new Uint8Array(buffer), {type:'array'});
        if (!modern) return {text: binaryWord(file)};
        const xml = stream(file, 'word/document.xml');
        check(xml.length <= 4000000);
        return {xml: new TextDecoder('utf-8', {fatal:true}).decode(xml)};
    }
    const book = read(buffer, {type:'array', cellHTML:false, cellFormula:false, sheetRows:5001});
    check(book.SheetNames.length && book.SheetNames.length <= 32);
    let total = 0;
    const sheets = book.SheetNames.map(name => {
        const sheet = book.Sheets[name];
        const {e} = utils.decode_range(sheet['!fullref'] || sheet['!ref'] || 'A1');
        total += (e.r + 1) * (e.c + 1);
        check(e.r < 5000 && e.c < 128 && total <= 100000);
        const rows = utils.sheet_to_json(sheet, {header:1, raw:false, defval:'', range:{s:{r:0,c:0}, e}});
        return {name, rows};
    });
    return {sheets};
}

function wordCopy(text) {
    const zip = CFB.utils.cfb_new();
    const add = (name, xml) => CFB.utils.cfb_add(zip, name, new TextEncoder().encode(xml));
    add('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    add('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    const safe = text.replace(/[\x00-\x08\x0b-\x1f]/g, '').replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');
    const body = safe.split('\n').map(line => '<w:p><w:r><w:t xml:space="preserve">' + line + '</w:t></w:r></w:p>').join('');
    add('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' + body + '</w:body></w:document>');
    return new Uint8Array(CFB.write(zip, {type:'array', fileType:'zip', compression:true}));
}

function exportCopy(data) {
    if (data.siteFiles) {
        const zip = CFB.utils.cfb_new();
        for (const [name, content] of data.siteFiles) {
            CFB.utils.cfb_add(zip,name,typeof content === 'string' ? new TextEncoder().encode(content) : content);
        }
        return new Uint8Array(CFB.write(zip, {type:'array', fileType:'zip', compression:true}));
    }
    if (!data.sheets) return wordCopy(data.text);
    const book = utils.book_new();
    for (const sheet of data.sheets) utils.book_append_sheet(book, utils.aoa_to_sheet(sheet.rows), sheet.name);
    return new Uint8Array(write(book, {type:'array', bookType:'xlsx', compression:true}));
}

self.onmessage = ({data}) => {
    try {
        if (data.buffer) self.postMessage(parse(data.buffer, data.type));
        else {
            const bytes = exportCopy(data);
            self.postMessage({bytes}, [bytes.buffer]);
        }
    } catch { self.postMessage({error:'Cannot process this file. Check its format, size and password protection.'}); }
};
