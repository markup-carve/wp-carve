#!/usr/bin/env python3
"""Resume a WordPress.org SVN upload without sending the plugin tree twice."""

import argparse
import os
from pathlib import Path
import subprocess
import tempfile
import time

MAX_PATHS = 300
ATTEMPTS = 3


class Svn:
    def __init__(self, base):
        self.base = base.rstrip('/')
        self.username = os.environ.get('SVN_USERNAME', '')
        self.password = os.environ.get('SVN_PASSWORD', '')

    def url(self, path):
        return f'{self.base}/{path}'

    def run(self, *args, network=True, check=True):
        command = ['svn', '--non-interactive', '--no-auth-cache']
        if self.username:
            command.extend(['--username', self.username])
        if self.password:
            command.append('--password-from-stdin')
        command.extend(args)
        last = None
        for attempt in range(ATTEMPTS if network else 1):
            result = subprocess.run(command, input=(self.password + '\n') if self.password else '',
                                    text=True, capture_output=True, check=False)
            if result.returncode == 0 or not check:
                return result
            last = result.stderr.strip().splitlines()[-1] if result.stderr.strip() else 'SVN failed'
            if attempt + 1 < ATTEMPTS:
                time.sleep(min(2 ** attempt, 4))
        raise RuntimeError(f'SVN {args[0]} failed after {ATTEMPTS if network else 1} attempts: {last}')

    def exists(self, path):
        parent, name = path.rsplit('/', 1)
        result = self.run('list', self.url(parent))
        return f'{name}/' in result.stdout.splitlines()


def files(root):
    if not root.exists():
        return {}
    result = {}
    for path in root.rglob('*'):
        if '.svn' in path.relative_to(root).parts:
            continue
        if path.is_symlink():
            raise RuntimeError(f'Symlink in release tree: {path}')
        if path.is_file():
            result[path.relative_to(root).as_posix()] = path.read_bytes()
    return result


def checkout(svn, url, path):
    path.parent.mkdir(parents=True, exist_ok=True)
    for attempt in range(ATTEMPTS):
        candidate = path.with_name(f'{path.name}-attempt-{attempt}')
        result = svn.run('checkout', svn.url(url), str(candidate), check=False)
        if result.returncode == 0:
            return candidate
        if attempt + 1 < ATTEMPTS:
            time.sleep(min(2 ** attempt, 4))
    raise RuntimeError(f'SVN checkout of {url} failed after {ATTEMPTS} attempts')


def reconcile(svn, url, desired, scratch, *, exclude=(), only=None):
    """Re-read live SVN after each commit, including an ambiguous failed commit."""
    failed_batch = None
    for iteration in range(10000):
        wc = checkout(svn, url, scratch / f'checkout-{iteration}')
        live = files(wc)
        names = sorted((set(live) | set(desired)) if only is None else set(only))
        changes = [name for name in names if name not in exclude and live.get(name) != desired.get(name)]
        if not changes:
            return
        if failed_batch is not None and failed_batch == tuple(changes):
            raise RuntimeError(f'{url}: SVN commit failed without server progress: {failed_error}')
        batch = []
        new_dirs = set()
        for name in changes:
            # Delete a directory's children before replacing it with a file.
            if name in desired and (wc / name).is_dir() and any(
                    live_name.startswith(name + '/') for live_name in live):
                continue
            parents = Path(name).parents
            if name in desired and any((wc / parent).is_file() for parent in parents):
                continue
            additions = {str(parent) for parent in parents if str(parent) != '.' and not (wc / parent).exists()}
            cost = 1 + len(additions - new_dirs)
            if batch and len(batch) + len(new_dirs) + cost > MAX_PATHS:
                break
            if cost > MAX_PATHS:
                raise RuntimeError(f'One path exceeds the SVN transaction cap: {name}')
            batch.append(name)
            new_dirs.update(additions)
        for name in batch:
            path = wc / name
            if name not in desired or path.is_dir():
                svn.run('delete', str(path), network=False)
            else:
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(desired[name])
                if name not in live:
                    svn.run('add', '--parents', str(path), network=False)
        try:
            svn.run('commit', '-m', f'Upload release files ({len(batch)} paths)', str(wc))
        except RuntimeError as error:
            # A lost reply may hide a successful commit. Re-read once and
            # reject the same difference if the server made no progress.
            failed_batch = tuple(changes)
            failed_error = error
        else:
            failed_batch = None
        print(f'{url}: reconciled up to {len(batch)} files; checking live SVN again', flush=True)
    raise RuntimeError(f'{url}: too many transactions')


def copy_or_move(svn, action, source, target):
    for attempt in range(ATTEMPTS):
        if svn.exists(target):
            return
        result = svn.run(action, svn.url(source), svn.url(target), '-m',
                         f'Prepare release {target.rsplit("/", 1)[-1]}', check=False)
        if result.returncode == 0 or svn.exists(target):
            return
        if attempt + 1 < ATTEMPTS:
            time.sleep(min(2 ** attempt, 4))
    raise RuntimeError(f'SVN {action} failed after {ATTEMPTS} attempts')


def exact_tag(svn, tag, desired, scratch):
    wc = checkout(svn, tag, scratch / 'existing-tag')
    if files(wc) != desired:
        raise RuntimeError(f'{tag} exists with different files; refusing to overwrite it')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--url', required=True, help='SVN plugin root URL')
    parser.add_argument('--version', required=True)
    parser.add_argument('--dist', type=Path, required=True)
    parser.add_argument('--assets', type=Path, required=True)
    args = parser.parse_args()
    if not args.version or any(c not in '0123456789.' for c in args.version):
        parser.error('version must contain only digits and dots')
    dist = files(args.dist)
    assets = files(args.assets)
    if 'readme.txt' not in dist or 'carve-markup.php' not in dist:
        parser.error('distribution is missing readme.txt or carve-markup.php')
    stable = next((line for line in dist['readme.txt'].decode().splitlines()
                   if line.startswith('Stable tag: ')), '')
    if stable != f'Stable tag: {args.version}':
        parser.error('distribution stable tag differs from requested version')
    svn = Svn(args.url)
    tag = f'tags/{args.version}'
    pending = f'tags/.pending-{args.version}'
    scratch = Path(tempfile.mkdtemp(prefix='wp-carve-svn-'))
    if svn.exists(tag):
        exact_tag(svn, tag, dist, scratch)
    else:
        # WordPress follows the old stable tag while assets and executable
        # trunk files change. Switch the plugin header only after bulk files
        # are present, create the complete tag, then switch trunk/readme.txt.
        reconcile(svn, 'assets', assets, scratch / 'assets')
        reconcile(svn, 'trunk', dist, scratch / 'bulk',
                  exclude={'readme.txt', 'carve-markup.php'})
        reconcile(svn, 'trunk', dist, scratch / 'plugin', only={'carve-markup.php'})
        copy_or_move(svn, 'copy', 'trunk', pending)
        reconcile(svn, pending, dist, scratch / 'pending', only={'readme.txt'})
        exact_tag(svn, pending, dist, scratch / 'verified-pending')
        copy_or_move(svn, 'move', pending, tag)
        exact_tag(svn, tag, dist, scratch / 'verified-tag')
    reconcile(svn, 'trunk', dist, scratch / 'readme', only={'readme.txt'})
    print(f'{tag} matches distribution; trunk stable tag is {args.version}', flush=True)


if __name__ == '__main__':
    main()
