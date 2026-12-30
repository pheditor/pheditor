import { indentWithTab } from '@codemirror/commands';
import { forceParsing, indentRange, language, syntaxTree } from '@codemirror/language';
import { gotoLine, openSearchPanel } from '@codemirror/search';
import { Compartment, EditorState, Prec } from '@codemirror/state';
import { oneDark } from '@codemirror/theme-one-dark';
import { EditorView, keymap } from '@codemirror/view';
import { basicSetup } from 'codemirror';
import { startFiles } from './files.js';
import { phrases, t } from './i18n.js';
import { indentGuides } from './indent-guides.js';
import { indentExtension, setupIndentMenu, showIndent } from './indent.js';
import { languageFor } from './languages.js';
import { applyLint, lintExtension, setupLintToggle } from './lint.js';
import { settings, setupSettings } from './settings.js';
import { setupShortcuts } from './shortcuts.js';

const { nonce } = document.currentScript;
const theme = new Compartment();
const wrapping = new Compartment();
const themeKey = 'pheditor.theme';
const themeIcons = { auto: '◐', light: '☀', dark: '☾' };
const darkScheme = matchMedia('(prefers-color-scheme: dark)');
const mobile = matchMedia('(max-width: 720px)');
const element = (id) => document.getElementById(id);
let themeMode = storedTheme();
const indentable = new Set(['php', 'html', 'javascript', 'json', 'css', 'xml']);
const editorKeys = Prec.high(keymap.of([
    { key: 'Mod-g', run: gotoLine, preventDefault: true },
    { key: 'Ctrl-h', mac: 'Alt-Mod-f', run: openSearchPanel, preventDefault: true },
    { key: 'Shift-Alt-f', run: reindent, preventDefault: true },
]));

const view = element('editor') && new EditorView({
    parent: element('editor'),
    state: createState(),
});

/**
 * @returns {boolean} Whether the dark theme is in effect.
 */
function isDark() {
    return themeMode === 'auto' ? darkScheme.matches : themeMode === 'dark';

}
/**
 * @returns {import('@codemirror/state').Extension} Line wrapping when it is enabled in the settings.
 */
function wrapExtension() {
    return settings().lineWrap ? EditorView.lineWrapping : [];
}

/**
 * Builds the editor state of a document; without a path the editor is read-only.
 *
 * @param {string} doc
 * @param {string} path
 * @param {{plain?: boolean, binary?: boolean}} options Plain skips highlighting; binary keeps every byte.
 */
function createState(doc = '', path = '', { plain = false, binary = false } = {}) {
    return EditorState.create({
        doc,
        extensions: [
            editorKeys,
            basicSetup,
            keymap.of([indentWithTab]),
            indentExtension(doc),
            indentGuides,
            EditorState.readOnly.of(path === ''),
            wrapping.of(wrapExtension()),
            plain ? [] : languageFor(path).extension(),
            binary ? EditorState.lineSeparator.of('\n') : [],
            theme.of(isDark() ? oneDark : []),
            lintExtension(),
            EditorView.cspNonce.of(nonce),
            EditorState.phrases.of(phrases),
            EditorView.updateListener.of((update) => {
                if (update.docChanged) {
                    document.dispatchEvent(new Event('pheditor:change'));
                }

                if (update.docChanged || update.selectionSet) {
                    showCursor(update.state);
                }
            }),
        ],
    });

}
/**
 * Builds the extensions of a read-only editor, used to compare revisions.
 *
 * @param {string} path
 * @returns {Array}
 */

function viewerExtensions(path, editable = false) {
    return [
        basicSetup,
        EditorState.readOnly.of(!editable),
        EditorState.tabSize.of(4),
        wrapExtension(),
        indentGuides,
        languageFor(path).extension(),
        isDark() ? oneDark : [],
        EditorView.cspNonce.of(nonce),
        EditorState.phrases.of(phrases),
    ];
}

/**
 * Puts the state of a tab into the editor with the current theme.
 *
 * @param {EditorState} state
 * @param {import('@codemirror/state').StateEffect|null} scroll
 */
function display(state, scroll = null) {
    view.setState(state);
    view.dispatch({ effects: [theme.reconfigure(isDark() ? oneDark : []), wrapping.reconfigure(wrapExtension()), ...(scroll ? [scroll] : [])] });
    applyLint(view);
    showCursor(view.state);
    showIndent(view.state);

}
/**
 * Shows the line and column of the cursor in the status bar.
 *
 * @param {EditorState} state
 */
function showCursor(state) {
    const { head } = state.selection.main;
    const line = state.doc.lineAt(head);


    element('cursor').textContent = t('cursor', { line: line.number, column: head - line.from + 1 });
}
/**
 * Tells whether a line starts inside a multi-line string, where leading spaces are content.
 *
 * @param {EditorState} state
 * @param {number} position
 * @returns {boolean}
 */

function startsInString(state, position) {
    for (let node = syntaxTree(state).resolveInner(position, -1); node; node = node.parent) {
        if (/String|Heredoc|Template/.test(node.name) && node.from < position && node.to > position) {
            return true;
        }
    }

    return false;
}

/**
 * Fixes the indentation of the selected lines, or of the whole file without a selection.
 *
 * @param {EditorView} target
 * @returns {boolean} Whether the file can be re-indented.
 */
function reindent(target) {
    const { from, to, empty } = target.state.selection.main;
    const end = empty ? target.state.doc.length : to;

    if (target.state.readOnly || !indentable.has(target.state.facet(language)?.name)) {
        return false;
    }

    forceParsing(target, end, 1000);

    const changes = [];

    indentRange(target.state, empty ? 0 : from, end).iterChanges((start, stop, newStart, newStop, insert) => {
        if (!startsInString(target.state, start)) {
            changes.push({ from: start, to: stop, insert });
        }

    });

    if (changes.length) {
        target.dispatch({ changes, userEvent: 'indent' });
    }

    return true;
}

/**
 * @returns {string} The theme mode chosen by the user: auto, light or dark.
 */
function storedTheme() {
    try {
        const mode = localStorage.getItem(themeKey);

        return mode === 'light' || mode === 'dark' ? mode : 'auto';
    } catch {
        return 'auto';
    }
}

/**
 * Applies the current theme mode to the page and the editor.
 */
function applyTheme() {
    document.documentElement.dataset.theme = themeMode;
    element('theme-toggle').textContent = themeIcons[themeMode];
    const title = t('theme_title', { mode: t(`theme_${themeMode}`) });

    element('theme-toggle').title = title;
    element('theme-toggle').setAttribute('aria-label', title);
    view?.dispatch({ effects: theme.reconfigure(isDark() ? oneDark : []) });
}

/**
 * Shows or hides the sidebar.
 *

 * @param {boolean} open
 */
function setSidebar(open) {
    element('sidebar').hidden = !open;
    element('sidebar-toggle').setAttribute('aria-expanded', String(open));
}

/**
 * Opens or closes the terminal panel.
 */
function toggleTerminal() {
    const panel = element('terminal');

    if (element('terminal-toggle').hidden) {
        return;
    }

    panel.hidden = !panel.hidden;
    element('terminal-toggle').setAttribute('aria-expanded', String(!panel.hidden));

    if (panel.hidden) {
        view.focus();
    } else {
        element('terminal-input').focus();
    }
}

/**
 * Wires up the controls that only exist on the editor page.
 */
function startEditor() {
    element('sidebar-toggle').addEventListener('click', () => setSidebar(element('sidebar').hidden));
    element('terminal-toggle').addEventListener('click', toggleTerminal);
    element('logout').addEventListener('click', () => element('logout-dialog').showModal());
    mobile.addEventListener('change', () => setSidebar(!mobile.matches));

    element('editor').addEventListener('pointerdown', () => {
        if (mobile.matches) {
            setSidebar(false);
        }
    });


    setSidebar(!mobile.matches);
    setupLintToggle(view);
    setupIndentMenu(view);
    document.addEventListener('pheditor:settings', () => {
        view.dispatch({ effects: wrapping.reconfigure(wrapExtension()) });
        view.requestMeasure();
    });
    setupSettings();
    element('reindent').addEventListener('click', () => {
        reindent(view);
        view.focus();
    });

    const commands = startFiles({ view, createState, display, extensions: viewerExtensions, onOpen: () => mobile.matches && setSidebar(false) });

    setupShortcuts({
        ...commands,
        toggleTerminal,
        toggleSidebar: () => setSidebar(element('sidebar').hidden),
        focusExplorer: () => {
            setSidebar(true);
            (document.querySelector('.files [aria-current]') ?? element('root')).focus();
        },
    });
    view.focus();
}

element('theme-toggle').addEventListener('click', () => {
    const modes = Object.keys(themeIcons);

    themeMode = modes[(modes.indexOf(themeMode) + 1) % modes.length];
    applyTheme();

    try {
        localStorage.setItem(themeKey, themeMode);
    } catch {}
});
element('locale')?.addEventListener('change', ({ target }) => {
    document.cookie = `pheditor_lang=${target.value}; max-age=31536000; SameSite=Strict`;
    location.reload();
});

darkScheme.addEventListener('change', applyTheme);


addEventListener('storage', (event) => {
    if (event.key === themeKey) {
        themeMode = storedTheme();
        applyTheme();
    }
});

applyTheme();

if (view) {
    startEditor();
}