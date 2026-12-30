const dragType = 'application/x-pheditor-path';
const element = (id) => document.getElementById(id);
const parentOf = (path) => path.slice(0, Math.max(path.lastIndexOf('/'), 0));

/**
 * Lets the user move files and folders by dragging them inside the tree.
 *
 * @param {{move: (source: {path: string, folder: boolean}, parent: string) => void}} options
 */
export function setupTreeDrag({ move }) {
    const files = document.querySelector('.files');
    let source = null;
    let marked = null;

    const mark = (node) => {
        marked?.classList.remove('drop-target');
        marked = node;
        marked?.classList.add('drop-target');

    };

    const destinationOf = ({ target }) => {
        const button = target.closest('button[data-path]');

        if (!button) {
            return '';
        }

        return button.classList.contains('folder') ? button.dataset.path : parentOf(button.dataset.path);
    };

    const accepts = (destination) => destination !== parentOf(source.path)
        && !(source.folder && (destination === source.path || destination.startsWith(`${source.path}/`)));

    const buttonOf = (path) => (path === ''
        ? element('root')
        : [...element('tree').querySelectorAll('button')].find((button) => button.dataset.path === path));

    files.addEventListener('dragstart', (event) => {
        const button = event.target.closest?.('button[data-path]');

        if (!button) {
            return;
        }

        source = { path: button.dataset.path, folder: button.classList.contains('folder') };
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData(dragType, source.path);
    });
    files.addEventListener('dragover', (event) => {
        if (!source) {

            return;
        }

        const destination = destinationOf(event);

        if (!accepts(destination)) {
            mark(null);

            return;
        }

        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        mark(buttonOf(destination));
    });
    files.addEventListener('dragleave', (event) => {
        if (!files.contains(event.relatedTarget)) {
            mark(null);
        }
    });
    files.addEventListener('drop', (event) => {
        if (!source) {
            return;
        }

        event.preventDefault();
        mark(null);

        const destination = destinationOf(event);

        if (accepts(destination)) {
            move(source, destination);

        }

        source = null;
    });
    files.addEventListener('dragend', () => {
        source = null;
        mark(null);
    });
}