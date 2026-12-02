#!/usr/bin/env python3
"""Build and verify revision-bound OMCP deployment bundles."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import zipfile

FILES = {'assets.zip', 'omcp-connect-linux-amd64', 'omcp-connect-linux-arm64',
         'omcp-private-proxy-linux-amd64', 'omcp-private-proxy-linux-arm64'}


def sha(path):
    with path.open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def verify(directory, revision, expected):
    if not re.fullmatch('[a-f0-9]{40}', revision) or not re.fullmatch('[a-f0-9]{64}', expected):
        raise ValueError('An exact revision and independently obtained manifest checksum are required')
    directory = Path(directory).resolve(strict=True)
    manifest = directory / 'release.json'
    if manifest.is_symlink() or manifest.stat().st_size > 8192 or sha(manifest) != expected:
        raise ValueError('Release manifest checksum mismatch')
    data = json.loads(manifest.read_text())
    if data.get('schema') != 1 or data.get('revision') != revision or set(data.get('files', {})) != FILES:
        raise ValueError('Release does not match selected source revision or expected files')
    for name, record in data['files'].items():
        path = directory / name
        if path.is_symlink() or not path.is_file() or not isinstance(record, dict):
            raise ValueError('Invalid release file ' + name)
        if not 0 < path.stat().st_size <= 64 * 1024 * 1024 or record.get('size') != path.stat().st_size or record.get('sha256') != sha(path):
            raise ValueError('Release file checksum or size mismatch ' + name)
    return data


def build(output):
    source = Path(__file__).resolve().parent.parent
    revision = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=source, text=True).strip()
    if subprocess.check_output(['git', 'status', '--porcelain', '--untracked-files=no'], cwd=source):
        raise ValueError('Commit tracked changes before building a release')
    output = Path(output).resolve()
    output.mkdir(mode=0o700, parents=True, exist_ok=False)
    subprocess.run(['python3', str(source / 'scripts/omcp-assets.py'), 'verify', str(source / 'public/assets'), '--fix-font-integrity'], check=True)
    with zipfile.ZipFile(output / 'assets.zip', 'x', zipfile.ZIP_DEFLATED) as archive:
        for path in sorted((source / 'public/assets').rglob('*')):
            if path.is_symlink():
                raise ValueError('Symlink in frontend assets')
            if path.is_file():
                archive.write(path, path.relative_to(source / 'public/assets'))
    for arch in ('amd64', 'arm64'):
        env = dict(os.environ, CGO_ENABLED='0', GOOS='linux', GOARCH=arch, GOTOOLCHAIN='local')
        subprocess.run(['go', 'build', '-trimpath', '-o', str(output / ('omcp-connect-linux-' + arch)), '.'], cwd=source / 'connector', env=env, check=True)
        subprocess.run(['go', 'build', '-trimpath', '-o', str(output / ('omcp-private-proxy-linux-' + arch)), 'tests/Smoke/https_proxy.go'], cwd=source, env=env, check=True)
    data = {'schema': 1, 'revision': revision, 'files': {name: {'sha256': sha(output / name), 'size': (output / name).stat().st_size} for name in sorted(FILES)}}
    (output / 'release.json').write_text(json.dumps(data, indent=2) + '\n')
    checksum = sha(output / 'release.json')
    verify(output, revision, checksum)
    (output / 'release.sha256').write_text(checksum + '  release.json\n')
    print('Release manifest SHA-256 ' + checksum)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest='action', required=True)
    create = sub.add_parser('build')
    create.add_argument('directory')
    check = sub.add_parser('verify')
    check.add_argument('directory')
    check.add_argument('--revision', required=True)
    check.add_argument('--sha256', required=True)
    args = parser.parse_args()
    if args.action == 'build':
        build(args.directory)
    else:
        verify(args.directory, args.revision, args.sha256)
        print('Release matches the selected revision and checksum.')


if __name__ == '__main__':
    main()
