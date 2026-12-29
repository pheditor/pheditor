import { indentUnit } from '@codemirror/language';
import { Compartment, EditorState } from '@codemirror/state';
import { t } from './i18n.js';

const compartment = new Compartment();
const element = (id) => document.getElementById(id);
const settings = (tabs, size) => [indentUnit.of(tabs ? '\t' : ' '.repeat(size)), EditorState.tabSize.of(size)];
const usesTabs = (state) => state.facet(indentUnit).startsWith('\t');

/**
 * Guesses the indentation style from the first lines of a document.
 *
 * @param {string} doc
 * @returns {{tabs: boolean, size: number}}
 */
function detectIndent(doc) {
    const steps = new Map();
    let tabbed = 0;
    let spaced = 0;
    let previous = 0;

    for (const line of doc.split(/\r?\n/, 1000)) {
        const [space] = /^[ \t]*/.exec(line);

        if (space.length === line.length) {
            continue;
        }

        if (space.startsWith('\t')) {
            tabbed++;
            previous = 0;
            continue;

        }

        const step = Math.abs(space.length - previous);

        spaced += space.length > 1 ? 1 : 0;
        previous = space.length;

        if (step > 1 && step <= 8) {
            steps.set(step, (steps.get(step) ?? 0) + 1);
        }
    }

    if (spaced <= tabbed) {
        return { tabs: true, size: 4 };
    }

    const [common] = [...steps].sort((a, b) => b[1] - a[1]);

    return { tabs: false, size: common?.[0] ?? 4 };
}

/**
 * @param {string} doc
 * @returns {import('@codemirror/state').Extension} The indentation settings of a new editor state.
 */
export function indentExtension(doc) {
    const { tabs, size } = detectIndent(doc);

    return compartment.of(settings(tabs, size));
}

/**

 * Shows the indentation settings in the status bar and its menu.
 *
 * @param {EditorState} state
 */
export function showIndent(state) {
    const tabs = usesTabs(state);
    const toggle = element('indent-toggle');

    toggle.textContent = t(tabs ? 'tab_size_status' : 'spaces_status', { size: state.tabSize });
    toggle.disabled = state.readOnly;

    element('indent-menu').querySelectorAll('[data-indent]').forEach((button) => {
        button.setAttribute('aria-pressed', String((button.dataset.indent === 'tabs') === tabs));
    });
    element('indent-menu').querySelectorAll('[data-size]').forEach((button) => {
        button.setAttribute('aria-pressed', String(Number(button.dataset.size) === state.tabSize));
    });
}

/**
 * Rewrites the leading whitespace of every line with tabs or spaces.
 *
 * @param {import('@codemirror/view').EditorView} view
 * @param {boolean} tabs
 */
function convertIndent(view, tabs) {
    const { doc, tabSize } = view.state;
    const changes = [];

    for (let number = 1; number <= doc.lines; number++) {
        const line = doc.line(number);
        const [space] = /^[ \t]*/.exec(line.text);

        let column = 0;

        for (const character of space) {
            column += character === '\t' ? tabSize - (column % tabSize) : 1;
        }

        const insert = tabs
            ? '\t'.repeat(Math.floor(column / tabSize)) + ' '.repeat(column % tabSize)
            : ' '.repeat(column);

        if (insert !== space) {
            changes.push({ from: line.from, to: line.from + space.length, insert });
        }
    }

    view.dispatch({ changes, effects: compartment.reconfigure(settings(tabs, tabSize)) });
}

/**
 * Connects the indentation menu of the status bar.
 *
 * @param {import('@codemirror/view').EditorView} view
 */
export function setupIndentMenu(view) {
    const menu = element('indent-menu');

    menu.addEventListener('click', (event) => {
        const button = event.target.closest('button');

        if (!button || view.state.readOnly) {
            return;
        }


        const { indent, size, convert } = button.dataset;

        if (convert) {
            convertIndent(view, convert === 'tabs');
        } else {
            const tabs = indent ? indent === 'tabs' : usesTabs(view.state);

            view.dispatch({ effects: compartment.reconfigure(settings(tabs, Number(size ?? view.state.tabSize))) });
        }

        showIndent(view.state);
        menu.hidePopover();
        view.focus();
    });
    showIndent(view.state);
}