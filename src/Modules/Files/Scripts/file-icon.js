/** Show a recognizable icon for each file category wherever filenames are listed. */
import {
    createElement, File, FileArchive, FileAudio, FileCode2, FileCog, FileImage,
    FileJson, FileSpreadsheet, FileText, FileVideo, Database, Presentation,
} from 'lucide';

const types = [
    ['data', FileJson, /\.(jsonc?|jsonl)$/i],
    ['image', FileImage, /\.(avif|bmp|gif|ico|jpe?g|png|svg|tiff?|webp)$/i],
    ['table', FileSpreadsheet, /\.(csv|ods|tsv|xls[xm]?)$/i],
    ['archive', FileArchive, /\.(7z|bz2|gz|rar|tar|tgz|xz|zip)$/i],
    ['audio', FileAudio, /\.(aac|flac|m4a|mp3|ogg|wav)$/i],
    ['video', FileVideo, /\.(avi|m4v|mkv|mov|mp4|webm)$/i],
    ['slides', Presentation, /\.(odp|pptx?)$/i],
    ['database', Database, /\.(db|sqlite3?|sql)$/i],
    ['text', FileText, /\.(docx?|log|md|markdown|odt|pdf|rtf|txt)$/i],
    ['config', FileCog, /(?:^|\/)(?:\.env(?:\.[^/]*)?|\.htaccess|\.gitignore|Dockerfile|Makefile)$|\.(cfg|ini|toml|xml|ya?ml)$/i],
    ['code', FileCode2, /\.(asp|c|cpp|css|go|h|html?|java|[jt]sx?|mjs|less|php|pl|py|rb|rs|sass|scss|sh|twig)$/i],
];

export function fileIcon(path) {
    const [kind, icon] = types.find(([, , test]) => test.test(path)) ?? ['generic', File];
    const element = createElement(icon, {'aria-hidden':'true'});
    element.classList.add('fileIcon');
    element.dataset.kind = kind;
    return element;
}
