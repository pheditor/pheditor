const element = (id) => document.getElementById(id);
const historyKey = 'pheditor.terminal';
const historyLimit = 50;


/**
 * @returns {string[]} The commands typed before in this browser.
 */
function storedHistory() {
    try {
        const history = JSON.parse(localStorage.getItem(historyKey));

        return Array.isArray(history) ? history : [];
    } catch {
        return [];
    }
}

/**
 * Connects the terminal panel to the server.
 *
 * @param {{request: Function}} options
 */
export function setupTerminal({ request }) {
    const input = element('terminal-input');
    const output = element('terminal-output');
    let history = storedHistory();
    let position = history.length;
    let cwd = '';
    let busy = false;

    const print = (text, className = '') => {
        const line = document.createElement('span');

        line.className = className;
        line.textContent = `${text}\n`;
        output.append(line);

        output.scrollTop = output.scrollHeight;
    };

    const remember = (command) => {
        if (history.at(-1) !== command) {
            history = [...history, command].slice(-historyLimit);
        }

        position = history.length;

        try {
            localStorage.setItem(historyKey, JSON.stringify(history));
        } catch {}
    };

    const run = async () => {
        const command = input.value.trim();

        if (busy || command === '') {
            return;
        }

        input.value = '';
        remember(command);

        if (command === 'clear') {
            output.replaceChildren();

            return;
        }

        if (command === 'exit') {

            element('terminal-toggle').click();

            return;
        }

        print(`/${cwd} $ ${command}`, 'command');
        busy = true;
        input.readOnly = true;

        try {
            const result = await request('terminal', { command, cwd });

            cwd = result.cwd;
            element('terminal-cwd').textContent = `/${cwd} $`;

            if (result.output) {
                print(result.output);
            }
        } catch (error) {
            print(error.message, 'error');
        } finally {
            busy = false;
            input.readOnly = false;
        }
    };

    input.addEventListener('keydown', (event) => {
        if (event.isComposing) {
            return;
        }

        if (event.key === 'Enter') {

            event.preventDefault();
            run();
        } else if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
            event.preventDefault();
            position = Math.min(Math.max(position + (event.key === 'ArrowUp' ? -1 : 1), 0), history.length);
            input.value = history[position] ?? '';
        }
    });
}