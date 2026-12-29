import { spawn } from 'node:child_process';
import { watch } from 'node:fs';
import { mkdir, readdir, readFile, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { fileURLToPath } from 'node:url';
import * as esbuild from 'esbuild';

process.chdir(fileURLToPath(new URL('.', import.meta.url)));

const dev = process.argv.includes('--dev');
const outdir = dev ? 'dist/dev' : 'dist';
const appAddress = '127.0.0.1:8080';
const reloadPort = 35729;
const reloadUrl = `http://127.0.0.1:${reloadPort}`;

/**
 * Bundles the assets and inlines them into the single PHP file.
 */
async function build() {
    const { outputFiles } = await esbuild.build({
        entryPoints: ['src/editor.js', 'src/editor.css'],
        outdir,
        bundle: true,
        minify: true,
        format: 'iife',

        target: 'es2022',
        write: false,
    });

    const asset = (extension) => outputFiles.find((file) => file.path.endsWith(extension)).text.trimEnd();
    const reloadScript = dev ? `\nnew EventSource('${reloadUrl}').onmessage = () => location.reload();` : '';

    const sources = await Promise.all(['src/security.php', 'src/files.php', 'src/terminal.php', 'src/i18n.php'].map((file) => readFile(file, 'utf8')));
    const names = (await readdir('src/lang')).filter((name) => name.endsWith('.json')).sort();
    const languages = Object.fromEntries(await Promise.all(names.map(async (name) => [name.slice(0, -5), JSON.parse(await readFile(`src/lang/${name}`, 'utf8'))])));
    const bundled = `const PHEDITOR_LANGUAGES = <<<'PHEDITOR_ASSET'\n${JSON.stringify(languages)}\nPHEDITOR_ASSET;`;
    const backend = [bundled, ...sources.map((source) => source.replace(/^<\?php\s+declare\(strict_types=1\);\s*/, '').trimEnd())].join('\n\n');

    let output = (await readFile('src/index.php', 'utf8'))
        .replace('/* __PHEDITOR_FILES__ */', () => backend)
        .replace('__PHEDITOR_CSS__', () => asset('.css'))
        .replace('__PHEDITOR_JS__', () => asset('.js') + reloadScript);

    if (dev) {
        output = output.replace("connect-src 'self'", `connect-src 'self' ${reloadUrl}`);
    }

    await mkdir(outdir, { recursive: true });
    await writeFile(`${outdir}/pheditor.php`, output);

    console.log(`${outdir}/pheditor.php (${Math.round(Buffer.byteLength(output) / 1024)} KB)`);
}

/**
 * Serves the development build, rebuilds on source changes and reloads open browser tabs.
 */
async function startDevServer() {
    const clients = new Set();

    createServer((request, response) => {
        response.writeHead(200, {
            'Content-Type': 'text/event-stream',
            'Cache-Control': 'no-store',
            'Access-Control-Allow-Origin': `http://${appAddress}`,

        });
        response.flushHeaders();
        clients.add(response);
        request.on('close', () => clients.delete(response));
    }).listen(reloadPort, '127.0.0.1');

    let timer;
    let queue = Promise.resolve();

    const rebuild = async () => {
        try {
            await build();
            clients.forEach((client) => client.write('data: reload\n\n'));
        } catch (error) {
            console.error(error.message);
        }
    };

    watch('src', { recursive: true }, () => {
        clearTimeout(timer);
        timer = setTimeout(() => {
            queue = queue.then(rebuild);
        }, 100);
    });

    const config = await readFile(`${outdir}/pheditor.env.php`, 'utf8').catch(() => '');
    const defaults = /^\s*PHEDITOR_ROOT=/m.test(config) ? {} : { PHEDITOR_ROOT: process.cwd() };

    const php = spawn('php', ['-d', 'opcache.enable=0', '-S', appAddress, '-t', outdir], {
        stdio: 'inherit',
        env: { ...defaults, ...process.env },
    });

    php.on('exit', (code) => process.exit(code ?? 0));
    process.on('exit', () => php.kill());

    console.log(`http://${appAddress}/pheditor.php`);
}


await build();

if (dev) {
    await startDevServer();
}