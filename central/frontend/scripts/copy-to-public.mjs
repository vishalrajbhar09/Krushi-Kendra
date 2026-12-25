// Copies the built SPA into the Apache docroot (central/public) so the
// container serves it at /. Replaces the previous `rm -rf && cp -R` shell
// pipeline, which does not exist on Windows cmd/PowerShell.
import { cpSync, rmSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const frontendDir = dirname(dirname(fileURLToPath(import.meta.url)));
const publicDir = join(frontendDir, '..', 'public');

rmSync(join(publicDir, 'assets'), { recursive: true, force: true });
rmSync(join(publicDir, 'index.html'), { force: true });
cpSync(join(frontendDir, 'dist'), publicDir, { recursive: true });

console.log(`copied dist -> ${publicDir}`);
