import { indentWithTab } from '@codemirror/commands';
import { indentUnit } from '@codemirror/language';
import { gotoLine, openSearchPanel } from '@codemirror/search';
import { Compartment, EditorState, Prec } from '@codemirror/state';
import { oneDark } from '@codemirror/theme-one-dark';
import { EditorView, keymap } from '@codemirror/view';
import { basicSetup } from 'codemirror';
import { startFiles } from './files.js';
import { languageFor } from './languages.js';
import { setupShortcuts } from './shortcuts.js';

const { nonce } = document.currentScript;
const theme = new Compartment();
const themeKey = 'pheditor.theme';
const themeIcons = { auto: '◐', light: '☀', dark: '☾' };
const darkScheme = matchMedia('(prefers-color-scheme: dark)');
const mobile = matchMedia('(max-width: 720px)');
const element = (id) => document.getElementById(id);
let themeMode = storedTheme();
const editorKeys = Prec.high(keymap.of([
    { key: 'Mod-g', run: gotoLine, preventDefault: true },
    { key: 'Ctrl-h', mac: 'Alt-Mod-f', run: openSearchPanel, preventDefault: true },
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
 * Builds the editor state of a document; without a path the editor is read-only.
 *
 * @param {string} doc
 * @param {string} path
 */
function createState(doc = '', path = '') {
    return EditorState.create({
        doc,
        extensions: [
            editorKeys,
            basicSetup,
            keymap.of([indentWithTab]),
            indentUnit.of('\t'),
            EditorState.tabSize.of(4),
            EditorState.readOnly.of(path === ''),
            EditorView.lineWrapping,
            languageFor(path).extension(),
            theme.of(isDark() ? oneDark : []),
            EditorView.cspNonce.of(nonce),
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

function viewerExtensions(path) {
    return [
        basicSetup,
        EditorState.readOnly.of(true),
        EditorState.tabSize.of(4),
        EditorView.lineWrapping,
        languageFor(path).extension(),
        isDark() ? oneDark : [],
        EditorView.cspNonce.of(nonce),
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
    view.dispatch({ effects: [theme.reconfigure(isDark() ? oneDark : []), ...(scroll ? [scroll] : [])] });
    showCursor(view.state);

}
/**
 * Shows the line and column of the cursor in the status bar.
 *
 * @param {EditorState} state
 */
function showCursor(state) {
    const { head } = state.selection.main;
    const line = state.doc.lineAt(head);


    element('cursor').textContent = `Ln ${line.number}, Col ${head - line.from + 1}`;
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
    element('theme-toggle').title = `Theme: ${themeMode}`;
    element('theme-toggle').setAttribute('aria-label', `Theme: ${themeMode}`);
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