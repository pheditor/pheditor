const element = (id) => document.getElementById(id);
const mac = /Mac|iPhone|iPad/.test(navigator.platform);
const mod = mac ? '⌘' : 'Ctrl';
const option = mac ? '⌥' : 'Alt';

/**
 * Binds the global shortcuts and lists them, with the editor ones, in the help popover.
 *
 * @param {Object<string, Function>} actions
 */
export function setupShortcuts(actions) {
    const primary = (event) => (mac ? event.metaKey : event.ctrlKey) && !event.altKey;
    const plain = (event, code) => primary(event) && !event.shiftKey && event.code === code;
    const alt = (event) => event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey;
    const inTree = (event, code) => event.code === code && Boolean(event.target.closest('.files'));

    const bindings = [
        { keys: [mod, 'P'], label: 'Go to file', match: (event) => plain(event, 'KeyP'), run: actions.quickOpen },
        { keys: [mod, 'S'], label: 'Save', match: (event) => plain(event, 'KeyS'), run: actions.save },
        { keys: ['Ctrl', '`'], label: 'Toggle terminal', match: (event) => event.ctrlKey && !event.altKey && !event.metaKey && event.code === 'Backquote', run: actions.toggleTerminal },
        { keys: [mod, 'J'], label: 'Toggle terminal', match: (event) => plain(event, 'KeyJ'), run: actions.toggleTerminal },
        { keys: [mod, 'B'], label: 'Toggle sidebar', match: (event) => plain(event, 'KeyB'), run: actions.toggleSidebar },
        { keys: [mod, 'Shift', 'F'], label: 'Search in files', match: (event) => primary(event) && event.shiftKey && event.code === 'KeyF', run: () => element('find-open').click() },
        {
            keys: [mod, 'Shift', 'E'],
            label: 'Focus explorer',
            match: (event) => primary(event) && event.shiftKey && event.code === 'KeyE',
            run: () => {
                element('find-close').click();
                actions.focusExplorer();
            },
        },
        { keys: [option, 'W'], label: 'Close tab', match: (event) => alt(event) && event.code === 'KeyW', run: actions.closeTab },
        { keys: [option, 'PageUp'], label: 'Previous tab', match: (event) => alt(event) && event.code === 'PageUp', run: () => actions.cycleTab(-1) },
        { keys: [option, 'PageDown'], label: 'Next tab', match: (event) => alt(event) && event.code === 'PageDown', run: () => actions.cycleTab(1) },
        { keys: [option, '1…9'], label: 'Go to tab', match: (event) => alt(event) && /^Digit[1-9]$/.test(event.code), run: (event) => actions.selectTab(Number(event.code.slice(-1)) - 1) },
        { keys: ['F2'], label: 'Rename in explorer', match: (event) => inTree(event, 'F2'), run: actions.renameSelected },
        {
            keys: mac ? ['⌘', '⌫'] : ['Delete'],
            label: 'Delete in explorer',
            match: (event) => inTree(event, 'Delete') || (mac && event.metaKey && inTree(event, 'Backspace')),
            run: actions.deleteSelected,
        },
    ];

    const editorKeys = [
        [[mod, 'F'], 'Find'],

        [mac ? ['⌥', '⌘', 'F'] : ['Ctrl', 'H'], 'Replace'],
        [['F3'], 'Find next'],
        [[mod, 'G'], 'Go to line'],
        [[mod, 'D'], 'Select next occurrence'],
        [[mod, '/'], 'Toggle comment'],
        [[option, '↑ ↓'], 'Move line'],
        [['Shift', option, 'F'], 'Re-indent'],
        [[mod, 'Shift', 'K'], 'Delete line'],
        [['↑ ↓'], 'Terminal history'],
    ];

    const rows = [...bindings.map(({ keys, label }) => [keys, label]), ...editorKeys];

    element('shortcut-list').replaceChildren(...rows.flatMap(([keys, label]) => {
        const term = document.createElement('dt');
        const description = document.createElement('dd');

        term.append(...keys.flatMap((key) => {
            const cap = document.createElement('kbd');

            cap.textContent = key;

            return [cap, ' '];
        }));
        description.textContent = label;

        return [term, description];
    }));

    element('sidebar-toggle').title = `Toggle sidebar (${mod}+B)`;
    document.addEventListener('keydown', (event) => {
        const binding = !event.isComposing && bindings.find(({ match }) => match(event));

        if (!binding) {

            return;
        }

        event.preventDefault();
        event.stopPropagation();

        if (document.querySelector('dialog[open]')) {
            return;
        }

        if (element('file-menu').matches(':popover-open')) {
            element('file-menu').hidePopover();
        }

        binding.run(event);
    }, true);
}