/**
 * Group supported extensions by the Ace bundle that supplies their mode.
 * The build and the editor share this table. Unlisted formats use plain
 * text, which is already included in Ace core.
 */
export const workers = ['css', 'html', 'javascript', 'json', 'php', 'xml', 'yaml'];

export const languages = {
    web: {
        javascript: ['js', 'mjs'], typescript: ['ts'], json: ['json'],
        html: ['html', 'htm'], css: ['css'], scss: ['scss'], sass: ['sass'], less: ['less'],
        xml: ['xml','svg'], markdown: ['md', 'markdown'], razor: ['asp'], twig: ['twig']
    },
    code: {
        c_cpp: ['c', 'cpp', 'h'], java: ['java'], python: ['py'], ruby: ['rb'], perl: ['pl'],
        sh: ['sh'], apache_conf: ['htaccess'], sql: ['sql'], pgsql: ['pgsql'],
        yaml: ['yaml', 'yml'], csv: ['csv']
    },
    // The PHP parser is large, so other file types should never have to load it.
    php: { php: ['php'] }
};

// Only these modes request snippet files. TypeScript and Twig reuse JS and HTML.
export const snippets = [
    'javascript', 'html', 'css', 'markdown', 'razor', 'c_cpp', 'java',
    'python', 'ruby', 'perl', 'sh', 'sql', 'php'
];
