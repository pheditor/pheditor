import { t } from './i18n.js';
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
        { keys: [mod, 'P'], label: t('goto_file'), match: (event) => plain(event, 'KeyP'), run: actions.quickOpen },
        { keys: [mod, 'S'], label: t('save'), match: (event) => plain(event, 'KeyS'), run: actions.save },
        { keys: ['Ctrl', '`'], label: t('toggle_terminal'), match: (event) => event.ctrlKey && !event.altKey && !event.metaKey && event.code === 'Backquote', run: actions.toggleTerminal },
        { keys: [mod, 'J'], label: t('toggle_terminal'), match: (event) => plain(event, 'KeyJ'), run: actions.toggleTerminal },
        { keys: [mod, 'B'], label: t('toggle_sidebar_label'), match: (event) => plain(event, 'KeyB'), run: actions.toggleSidebar },
        { keys: [mod, 'Shift', 'F'], label: t('search_files'), match: (event) => primary(event) && event.shiftKey && event.code === 'KeyF', run: () => element('find-open').click() },
        {
            keys: [mod, 'Shift', 'E'],
            label: t('focus_explorer'),
            match: (event) => primary(event) && event.shiftKey && event.code === 'KeyE',
            run: () => {
                element('find-close').click();
                actions.focusExplorer();
            },
        },
        { keys: [option, 'W'], label: t('close_tab'), match: (event) => alt(event) && event.code === 'KeyW', run: actions.closeTab },
        { keys: [option, 'PageUp'], label: t('previous_tab'), match: (event) => alt(event) && event.code === 'PageUp', run: () => actions.cycleTab(-1) },
        { keys: [option, 'PageDown'], label: t('next_tab'), match: (event) => alt(event) && event.code === 'PageDown', run: () => actions.cycleTab(1) },
        { keys: [option, '1…9'], label: t('goto_tab'), match: (event) => alt(event) && /^Digit[1-9]$/.test(event.code), run: (event) => actions.selectTab(Number(event.code.slice(-1)) - 1) },
        { keys: ['F2'], label: t('rename_explorer'), match: (event) => inTree(event, 'F2'), run: actions.renameSelected },
        {
            keys: mac ? ['⌘', '⌫'] : ['Delete'],
            label: t('delete_explorer'),
            match: (event) => inTree(event, 'Delete') || (mac && event.metaKey && inTree(event, 'Backspace')),
            run: actions.deleteSelected,
        },
    ];

    const editorKeys = [
        [[mod, 'F'], t('find')],


        [mac ? ['⌥', '⌘', 'F'] : ['Ctrl', 'H'], t('replace')],
        [['F3'], t('find_next')],
        [[mod, 'G'], t('goto_line')],
        [[mod, 'D'], t('select_next')],
        [[mod, '/'], t('toggle_comment')],
        [[option, '↑ ↓'], t('move_line')],
        [['Shift', option, 'F'], t('reindent')],
        [[mod, 'Shift', 'K'], t('delete_line')],
        [['↑ ↓'], t('terminal_history')],
    ];

    const rows = [...bindings.map(({ keys, label }) => [keys, label]), ...editorKeys];

    element('shortcut-list').replaceChildren(...rows.flatMap(([keys, label]) => {
        const term = document.createElement('dt');
        const description = document.createElement('dd');
        term.dir = 'ltr';

        term.append(...keys.flatMap((key) => {
            const cap = document.createElement('kbd');

            cap.textContent = key;

            return [cap, ' '];
        }));
        description.textContent = label;

        return [term, description];
    }));

    element('sidebar-toggle').title = t('toggle_sidebar', { keys: `${mod}+B` });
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

        document.querySelectorAll('#file-menu:popover-open, #account-menu:popover-open, #context-menu:popover-open').forEach((menu) => menu.hidePopover());

        binding.run(event);
    }, true);
}