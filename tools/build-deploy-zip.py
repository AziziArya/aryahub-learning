#!/usr/bin/env python3
"""Build cPanel deployment zips from the files committed at a git ref (default HEAD). Python 3.8+, stdlib only, no secrets.

  python tools/build-deploy-zip.py full   OUT_DIR   -> OUT_DIR/aryahub-full.zip
  python tools/build-deploy-zip.py update OUT_DIR   -> OUT_DIR/aryahub-update.zip

FULL is for a first install or a recovery only. It contains learning/root.php, a PLACEHOLDER AryaHubPrivate/config/config.php
(copied from config.example.php, every secret is CHANGE_ME, so production refuses to start until it is edited) and the
storage/ skeleton. Extracting it over a working host REPLACES the real config.php.
UPDATE is one zip with the two top folders learning/ and AryaHubPrivate/, for a normal update: extracted in public_html it
replaces the files of both folders. It never contains root.php, config/ or storage/, so extracting it keeps the host-only files.

Layout: public/ -> learning/ ; app/ templates/ bin/ database/ and the repo-root .htaccess -> AryaHubPrivate/.
Every entry is a file (no directory entries), paths use '/', entries are sorted, timestamps are the commit time, and the
unix mode is explicit: 0644, or 0640 for root.php and config.php. Existing output files are never overwritten.
After writing, the zips are read back and checked (paths, modes, byte-identical to the git blobs); any problem is fatal.
"""
import hashlib
import os
import stat
import subprocess
import sys
import time
import zipfile

ROOT_PHP = b"<?php return dirname(__DIR__) . '/AryaHubPrivate';"
PRIVATE_DIRS = ('app/', 'templates/', 'bin/', 'database/')
CONFIG_FILES = ('config/.htaccess', 'config/config.example.php')
STORAGE_FILES = ('storage/.htaccess', 'storage/cache/.gitkeep', 'storage/logs/.gitkeep', 'storage/uploads/.gitkeep')
FILE_MODE, PRIVATE_MODE = 0o644, 0o640


def git(repo, *args):
    return subprocess.run(['git', '-C', repo, *args], capture_output=True, check=True).stdout


def blob_sha(data):
    return hashlib.sha1(b'blob %d\0' % len(data) + data).hexdigest()


def plan(repo, ref, kind):
    """Return {zip name: [(archive path, git path or None, bytes or None, mode)]}."""
    paths = [p for p in git(repo, 'ls-tree', '-r', '--name-only', '-z', ref).decode('utf-8').split('\0') if p]
    web, private = [], []
    for p in paths:
        if p.startswith('public/'):
            if p != 'public/root.php.example':
                web.append(('learning/' + p[len('public/'):], p, None, FILE_MODE))
        elif p.startswith(PRIVATE_DIRS) or p == '.htaccess':
            private.append(('AryaHubPrivate/' + p, p, None, FILE_MODE))
        elif kind == 'full' and (p in CONFIG_FILES or p in STORAGE_FILES):
            private.append(('AryaHubPrivate/' + p, p, None, FILE_MODE))
    if kind == 'full':
        missing = [p for p in CONFIG_FILES + STORAGE_FILES if p not in paths]
        if missing:
            sys.exit('missing in %s: %s' % (ref, ', '.join(missing)))
        web.append(('learning/root.php', None, ROOT_PHP, PRIVATE_MODE))
        example = git(repo, 'cat-file', 'blob', ref + ':config/config.example.php')
        private.append(('AryaHubPrivate/config/config.php', None, example, PRIVATE_MODE))
        return {'aryahub-full.zip': sorted(web + private)}
    return {'aryahub-update.zip': sorted(web + private)}


def write(out, entries, repo, ref, stamp):
    with zipfile.ZipFile(out, 'x') as z:
        for arc, gitpath, data, mode in entries:
            info = zipfile.ZipInfo(arc, stamp)
            info.create_system = 3                                   # unix, so extractors honour the mode below
            info.external_attr = (stat.S_IFREG | mode) << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            z.writestr(info, data if data is not None else git(repo, 'cat-file', 'blob', '%s:%s' % (ref, gitpath)))


def verify(out, entries, repo, ref):
    expected = {arc: (gitpath, data, mode) for arc, gitpath, data, mode in entries}
    problems, modes = [], {}
    with zipfile.ZipFile(out) as z:
        if z.testzip() is not None:
            problems.append('corrupt entry: ' + z.testzip())
        names = z.namelist()
        if sorted(names) != sorted(expected) or len(names) != len(set(names)):
            problems.append('entry list differs from the plan')
        for info in z.infolist():
            n = info.filename
            mode = (info.external_attr >> 16) & 0o7777
            modes[oct(mode)] = modes.get(oct(mode), 0) + 1
            if '\\' in n or n.endswith('/') or n.startswith('/') or '..' in n.split('/'):
                problems.append('bad path: ' + n)
            if info.create_system != 3 or not stat.S_ISREG(info.external_attr >> 16) or mode & 0o022 or not mode & 0o400:
                problems.append('bad mode %s: %s' % (oct(info.external_attr >> 16), n))
            gitpath, data, want = expected.get(n, (None, None, None))
            if mode != want:
                problems.append('unexpected mode %s: %s' % (oct(mode), n))
            body = z.read(n)
            if gitpath is not None and blob_sha(body) != git(repo, 'rev-parse', '%s:%s' % (ref, gitpath)).decode().strip():
                problems.append('differs from %s: %s' % (ref, n))
            if data is not None and body != data:
                problems.append('generated file differs: ' + n)
            if body.startswith(b'\xef\xbb\xbf'):
                problems.append('BOM: ' + n)
    return names, modes, problems


def main(argv):
    if len(argv) not in (3, 4) or argv[1] not in ('full', 'update'):
        sys.exit(__doc__)
    kind, out_dir = argv[1], argv[2]
    ref = argv[3] if len(argv) == 4 else 'HEAD'
    repo = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    sha = git(repo, 'rev-parse', '--verify', ref + '^{commit}').decode().strip()
    if git(repo, 'status', '--porcelain').strip():
        print('note: the working tree has uncommitted changes; they are NOT included (the zips come from %s).' % sha[:7])
    stamp = time.gmtime(int(git(repo, 'show', '-s', '--format=%ct', sha).decode().strip()))[:6]
    os.makedirs(out_dir, exist_ok=True)
    failed = False
    for name, entries in plan(repo, sha, kind).items():
        out = os.path.join(out_dir, name)
        if os.path.exists(out):
            sys.exit('refusing to overwrite ' + out)
        write(out, entries, repo, sha, stamp)
        names, modes, problems = verify(out, entries, repo, sha)
        tops = sorted({n.split('/')[0] for n in names})
        if tops != ['AryaHubPrivate', 'learning']:
            problems.append('top folders are %s, not learning/ and AryaHubPrivate/' % tops)
        if kind == 'update':
            problems += ['host-only file in an UPDATE package: ' + n for n in names
                         if n == 'learning/root.php' or n.startswith(('AryaHubPrivate/config/', 'AryaHubPrivate/storage/'))]
        print('%s  commit %s  entries %d  top %s  modes %s' % (out, sha[:7], len(names), tops, modes))
        print('  .htaccess: %d  root.php: %s  config/config.php: %s  storage/: %d  from git: %d  generated: %d'
              % (sum(n.endswith('/.htaccess') for n in names), 'learning/root.php' in names,
                 'AryaHubPrivate/config/config.php' in names, sum('/storage/' in n for n in names),
                 sum(e[1] is not None for e in entries), sum(e[1] is None for e in entries)))
        for p in problems:
            print('  PROBLEM: ' + p)
        failed = failed or bool(problems)
    if failed:
        sys.exit('verification failed: do not upload these files')
    print('verified: paths, modes and bytes match %s' % sha[:7])


if __name__ == '__main__':
    main(sys.argv)
