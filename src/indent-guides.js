import { countColumn, RangeSetBuilder } from '@codemirror/state';
import { Decoration, EditorView, ViewPlugin } from '@codemirror/view';

const maxLevels = 30;
const maxStep = 8;
const reach = 200;
const range = (length) => Array.from({ length }, (_, index) => index + 1);

const styles = EditorView.baseTheme({
    '.cm-line.cm-guides': {
        backgroundImage: 'repeating-linear-gradient(to right, var(--border) 0 1px, transparent 1px var(--guide-step))',
        backgroundSize: 'calc(var(--guide-levels) * var(--guide-step)) 100%',
        backgroundPosition: '6px 0',
        backgroundRepeat: 'no-repeat',
    },
    ...Object.fromEntries(range(maxStep).map((step) => [`.cm-guide-step-${step}`, { '--guide-step': `${step}ch` }])),
    ...Object.fromEntries(range(maxLevels).map((level) => [`.cm-guide-level-${level}`, { '--guide-levels': String(level) }])),
});

/**
 * Counts the indent levels of a line, or null when the line is blank.
 *
 * @param {string} text
 * @param {number} tabSize
 * @param {number} step
 * @returns {number|null}
 */
function levelsOf(text, tabSize, step) {
    const [space] = /^[ \t]*/.exec(text);

    return space.length === text.length ? null : Math.ceil(countColumn(space, tabSize) / step);

}

/**
 * Finds the levels of the closest line with content in one direction.
 *
 * @param {import('@codemirror/state').Text} doc
 * @param {number} start
 * @param {number} direction
 * @param {number} tabSize
 * @param {number} step
 * @returns {number}
 */
function neighbourLevels(doc, start, direction, tabSize, step) {
    for (let number = start + direction, count = 0; number >= 1 && number <= doc.lines && count < reach; number += direction, count++) {
        const levels = levelsOf(doc.line(number).text, tabSize, step);

        if (levels !== null) {
            return levels;
        }
    }

    return 0;
}

/**
 * Marks the visible lines with the number of guides they need.
 *
 * @param {EditorView} view
 * @returns {import('@codemirror/view').DecorationSet}
 */
function buildGuides(view) {
    const { doc, tabSize } = view.state;

    const step = Math.min(tabSize, maxStep);
    const builder = new RangeSetBuilder();

    for (const { from, to } of view.visibleRanges) {
        for (let position = from; position <= to;) {
            const line = doc.lineAt(position);
            let levels = levelsOf(line.text, tabSize, step);

            if (levels === null) {
                const above = neighbourLevels(doc, line.number, -1, tabSize, step);
                const below = neighbourLevels(doc, line.number, 1, tabSize, step);

                levels = Math.min(Math.max(above, below), Math.min(above, below) + 1);
            }

            if (levels > 0) {
                const name = `cm-guides cm-guide-step-${step} cm-guide-level-${Math.min(levels, maxLevels)}`;

                builder.add(line.from, line.from, Decoration.line({ class: name }));
            }

            position = line.to + 1;
        }
    }

    return builder.finish();
}

const plugin = ViewPlugin.fromClass(
    class {
        /**
         * @param {EditorView} view

         */
        constructor(view) {
            this.decorations = buildGuides(view);
        }

        /**
         * @param {import('@codemirror/view').ViewUpdate} update
         */
        update(update) {
            if (update.docChanged || update.viewportChanged || update.startState.tabSize !== update.state.tabSize) {
                this.decorations = buildGuides(update.view);
            }
        }
    },
    { decorations: (value) => value.decorations },
);

export const indentGuides = [styles, plugin];