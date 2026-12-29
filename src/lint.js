import { jsonParseLinter } from '@codemirror/lang-json';
import { ensureSyntaxTree, language, syntaxTree } from '@codemirror/language';
import { diagnosticCount, linter, lintGutter, setDiagnostics, setDiagnosticsEffect } from '@codemirror/lint';
import { Compartment } from '@codemirror/state';
import { EditorView } from '@codemirror/view';
import { t } from './i18n.js';

const storageKey = 'pheditor.lint';
const limit = 100;
const compartment = new Compartment();
const checkJson = jsonParseLinter();
const checking = [linter(findErrors), lintGutter(), EditorView.updateListener.of(reportErrors)];
let enabled = storedState();

/**
 * Lists the syntax errors of the document according to its language.
 *
 * @param {import('@codemirror/view').EditorView} view
 * @returns {Array<import('@codemirror/lint').Diagnostic>}
 */
function findErrors(view) {
    const { state } = view;
    const name = state.facet(language)?.name;

    if (!name || state.doc.length === 0) {
        return [];
    }

    if (name === 'json') {
        return checkJson(view);
    }

    const tree = ensureSyntaxTree(state, state.doc.length, 500) ?? syntaxTree(state);

    const errors = [];

    tree.iterate({
        enter: ({ type, from, to }) => {
            if (type.isError && errors.length < limit) {
                errors.push({ from, to: Math.min(Math.max(to, from + 1), state.doc.length), severity: 'error', message: t('syntax_error') });
            }
        },
    });

    return errors;
}
/**
 * Announces whether the shown document has errors, each time its diagnostics are replaced.
 *
 * @param {import('@codemirror/view').ViewUpdate} update
 */
function reportErrors(update) {
    const replaced = update.transactions.some(({ effects }) => effects.some((effect) => effect.is(setDiagnosticsEffect)));

    if (replaced) {
        document.dispatchEvent(new CustomEvent('pheditor:lint', { detail: diagnosticCount(update.state) > 0 }));
    }
}

/**
 * @returns {boolean} Whether the user has turned error checking on.
 */
function storedState() {
    try {
        return localStorage.getItem(storageKey) === 'on';
    } catch {
        return false;
    }
}

/**
 * @returns {import('@codemirror/state').Extension} The error checking of a new editor state.
 */
export function lintExtension() {
    return compartment.of(enabled ? checking : []);
}

/**

 * Brings the editor in line with the current error checking choice.
 *
 * @param {import('@codemirror/view').EditorView} view
 */
export function applyLint(view) {
    if (!enabled) {
        view.dispatch(setDiagnostics(view.state, []));
    }

    view.dispatch({ effects: compartment.reconfigure(enabled ? checking : []) });
}

/**
 * Connects the button that turns error checking on and off.
 *
 * @param {import('@codemirror/view').EditorView} view
 */
export function setupLintToggle(view) {
    const button = document.getElementById('lint-toggle');
    const label = () => {
        button.textContent = t(enabled ? 'lint_on' : 'lint_off');
        button.setAttribute('aria-pressed', String(enabled));
    };

    button.addEventListener('click', () => {
        enabled = !enabled;
        label();
        applyLint(view);

        if (!enabled) {
            document.dispatchEvent(new CustomEvent('pheditor:lint', { detail: null }));

        }

        try {
            localStorage.setItem(storageKey, enabled ? 'on' : 'off');
        } catch {}
    });
    label();
}