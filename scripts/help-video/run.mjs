// BASE=http://127.0.0.1:8777 USER_NAME=qa@example.test PASS=secret123 node scripts/help-video/run.mjs <name> [<name> ...]
import { homedir } from 'node:os';
import { join } from 'node:path';
import { makeVideo } from './lib.mjs';

const base = process.env.BASE || 'http://127.0.0.1:8777';
const names = process.argv.slice(2);
for (const name of names) {
    const spec = (await import(`./videos/${name}.mjs`)).default;
    const out = await makeVideo(spec, { base, user: process.env.USER_NAME || 'qa@example.test', pass: process.env.PASS || 'secret123', outDir: process.env.OUT || join(homedir(), 'Desktop', 'BillIQ-videos') });
    console.log('made', out);
}
