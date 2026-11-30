import { execSync } from 'node:child_process';
import type { Plugin } from 'vite';

function git(command: string): string | null {
    try {
        return execSync(`git ${command}`, {
            stdio: ['ignore', 'pipe', 'ignore'],
        })
            .toString()
            .trim();
    } catch {
        return null;
    }
}

/**
 * Writes public/build/version.json with the commit the pages are built from. The panel
 * compares it with the commit its code is at, and warns when the build is older.
 */
export function buildVersion(): Plugin {
    return {
        name: 'panel-build-version',
        apply: 'build',
        generateBundle() {
            const commit = git('rev-parse HEAD');

            this.emitFile({
                type: 'asset',
                fileName: 'version.json',
                source: JSON.stringify({
                    commit,
                    // Built with changes that are not committed yet.
                    dirty: Boolean(
                        git('status --porcelain --untracked-files=no'),
                    ),
                    built_at: new Date().toISOString(),
                }),
            });
        },
    };
}
