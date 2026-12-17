import { readdirSync, readFileSync, statSync, existsSync } from 'node:fs';
import { join, extname } from 'node:path';
import { createRequire } from 'node:module';

const ID = 'virtual:lucide-icons';
const RESOLVED = '\0' + ID;
const SCANNED = ['.php', '.js'];
const NAME = /lucide:([a-z0-9]+(?:-[a-z0-9]+)*)/g;

function namesIn(dir, found) {
    if (!existsSync(dir)) return;
    for (const entry of readdirSync(dir)) {
        const path = join(dir, entry);
        if (statSync(path).isDirectory()) {
            namesIn(path, found);
        } else if (SCANNED.includes(extname(entry))) {
            for (const match of readFileSync(path, 'utf8').matchAll(NAME)) found.add(match[1]);
        }
    }
}

// Bundling every lucide icon made app.js about 760 KB, parsed again on every page load before
// any icon showed or button worked. Only the icons the code names are bundled; the dev server
// keeps the full set so a new icon shows without restarting it.
export default function lucideSubset({ scan }) {
    let full = false;
    const require = createRequire(import.meta.url);

    return {
        name: 'lucide-subset',
        configResolved(config) {
            full = config.command === 'serve';
        },
        resolveId(id) {
            return id === ID ? RESOLVED : null;
        },
        load(id) {
            if (id !== RESOLVED) return null;
            const collection = require('@iconify-json/lucide/icons.json');
            if (full) return `export default ${JSON.stringify(collection)};`;

            const wanted = new Set();
            scan.forEach((dir) => namesIn(dir, wanted));

            const icons = {};
            const aliases = {};
            const missing = [];
            for (const name of wanted) {
                const alias = collection.aliases?.[name];
                if (collection.icons[name]) {
                    icons[name] = collection.icons[name];
                } else if (alias && collection.icons[alias.parent]) {
                    aliases[name] = alias;
                    icons[alias.parent] = collection.icons[alias.parent];
                } else {
                    missing.push(name);
                }
            }
            // An icon missing from the bundle would make the browser ask the public Iconify API for it.
            if (missing.length) this.error(`Unknown lucide icons: ${missing.sort().join(', ')}`);

            const { prefix, width, height } = collection;
            return `export default ${JSON.stringify({ prefix, width, height, icons, aliases })};`;
        },
    };
}
