/** Download a browser-generated file without sending it to the server. */
export function downloadCopy(name, blob) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
}

/** Quote CSV cells and keep spreadsheet formula prefixes literal. */
export function csvCell(value) {
    const text = String(value);
    const prefix = /^(?:[\t\r\n]|\s*[=+@-])/.test(text) ? "'" : '';
    return '"' + prefix + text.replaceAll('"', '""') + '"';
}
