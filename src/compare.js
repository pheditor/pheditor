import { MergeView } from '@codemirror/merge';

/**
 * Shows the server version beside the editor content and lets the user merge them.
 *
 * @param {(path: string, editable?: boolean) => Array} extensions
 * @returns {(path: string, server: string, mine: import('@codemirror/state').Text) => Promise<import('@codemirror/state').Text|null>}
 */
export function setupCompare(extensions) {
    const dialog = document.getElementById('compare-dialog');

    return (path, server, mine) => new Promise((resolve) => {
        document.getElementById('compare-path').textContent = `/${path}`;
        dialog.returnValue = '';
        dialog.showModal();


        const merge = new MergeView({
            a: { doc: server, extensions: extensions(path) },
            b: { doc: mine, extensions: extensions(path, true) },
            parent: document.getElementById('compare-diff'),
            revertControls: 'a-to-b',
            collapseUnchanged: { margin: 3, minSize: 4 },
            gutter: true,
        });

        dialog.addEventListener('close', () => {
            const side = { server: merge.a, apply: merge.b }[dialog.returnValue];
            const result = side?.state.doc ?? null;

            merge.destroy();
            resolve(result);
        }, { once: true });
    });
}