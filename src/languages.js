import { css } from '@codemirror/lang-css';
import { html } from '@codemirror/lang-html';
import { javascript } from '@codemirror/lang-javascript';
import { json } from '@codemirror/lang-json';
import { markdown } from '@codemirror/lang-markdown';
import { php } from '@codemirror/lang-php';
import { xml } from '@codemirror/lang-xml';
import { t } from './i18n.js';

const plainText = { name: t('text'), extension: () => [] };
const markup = { name: 'HTML', extension: () => html() };

const languages = {
    php: { name: 'PHP', extension: () => [php({ baseLanguage: html().language }), html().support] },
    html: markup,
    htm: markup,
    js: { name: 'JavaScript', extension: () => javascript() },
    json: { name: 'JSON', extension: () => json() },
    css: { name: 'CSS', extension: () => css() },
    xml: { name: 'XML', extension: () => xml() },
    md: { name: 'Markdown', extension: () => markdown() },
};

/**
 * Picks the language of a file by its extension.
 *
 * @param {string} path
 * @returns {{name: string, extension: Function}}
 */
export function languageFor(path) {
    const extension = path.slice(path.lastIndexOf('.') + 1).toLowerCase();


    return Object.hasOwn(languages, extension) ? languages[extension] : plainText;
}