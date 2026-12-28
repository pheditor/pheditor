import { MergeView } from '@codemirror/merge';

const element = (id) => document.getElementById(id);

/**
 * Connects the revision history dialog.
 *
 * @param {{view: import('@codemirror/view').EditorView, request: Function, notify: Function, extensions: (path: string) => Array}} options
 * @returns {(path: string) => Promise<void>} Opens the history of the file shown in the editor.
 */
export function setupHistory({ view, request, notify, extensions }) {
    const dialog = element('history-dialog');
    const list = element('history-list');
    const restore = element('history-restore');
    let path = '';
    let content = '';
    let merge = null;

    const clear = () => {
        merge?.destroy();
        merge = null;

        restore.disabled = true;
        element('history-status').textContent = '';
    };

    const compare = async () => {
        const id = list.value;

        clear();

        try {
            const result = await request('revision', { path, id });

            if (!dialog.open || id !== list.value) {
                return;
            }

            content = result.content;
            merge?.destroy();
            merge = new MergeView({
                a: { doc: content, extensions: extensions(path) },
                b: { doc: view.state.doc, extensions: extensions(path) },
                parent: element('history-diff'),
                collapseUnchanged: { margin: 3, minSize: 4 },
                gutter: true,
            });

            const identical = merge.a.state.doc.eq(view.state.doc);

            restore.disabled = identical;
            element('history-status').textContent = identical ? 'Identical to the current content.' : '';
        } catch (error) {
            notify(error.message, true);

        }
    };

    list.addEventListener('change', compare);
    restore.addEventListener('click', () => {
        view.dispatch({ changes: { from: 0, to: view.state.doc.length, insert: content } });
        dialog.close();
        notify('Revision restored in the editor. Save to keep it.');
    });
    dialog.addEventListener('close', clear);

    return async (target) => {
        try {
            const { revisions } = await request('revisions', { path: target });

            if (revisions.length === 0) {
                notify('This file has no revisions yet.');

                return;
            }

            path = target;
            list.replaceChildren(...revisions.map(({ id, time, size }) => {
                const label = `${new Date(time * 1000).toLocaleString()} (${Math.ceil(size / 1024)} KB)`;

                return new Option(label, id);
            }));
            element('history-path').textContent = `/${path}`;
            dialog.showModal();
            await compare();
        } catch (error) {
            notify(error.message, true);

        }
    };
}