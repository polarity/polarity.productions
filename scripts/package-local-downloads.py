"""Package the verified Quick Drop/Voltage projects without changing originals."""
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path, PurePosixPath, PureWindowsPath
import zipfile

ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / 'local-inventory' / '2026-10-29'
DEST = OUT / 'upload-ready'


def digest(data):
    return hashlib.sha256(data).hexdigest()


def prepare(row):
    document = row['document']
    project = Path(document['label'])
    folder = project.parent
    if not document['body_parse']['complete']:
        raise ValueError(f'Incomplete project audit: {project}')
    files = {}

    def checked_file(relative, source, expected):
        rel = PurePosixPath(relative)
        if rel.is_absolute() or '..' in rel.parts or not source.resolve().is_relative_to(folder.resolve()):
            raise ValueError(f'Unsafe package path: {relative}')
        data = source.read_bytes()
        if digest(data) != expected:
            raise ValueError(f'File changed since verification: {source}')
        files[str(rel)] = data

    checked_file(project.name, project, document['sha256'])
    for asset in document['dependencies']:
        if asset['status'] != 'in_project_folder':
            raise ValueError(f'Uncollected dependency: {asset["reference"]}')
        checked_file(asset['reference'], Path(asset['path']), asset['sha256'])
    if not set(document['metadata']['used_files']).issubset(files):
        raise ValueError(f'Not all declared dependencies are included: {project}')
    marker = folder / '.bitwig-project'
    if marker.is_file():
        files[marker.name] = marker.read_bytes()
    plugins = sorted({PureWindowsPath(value).name for value in document['plugin_path_strings']})
    readme = [row['title'], '',
              f'Saved with Bitwig Studio {document["metadata"]["application_version_name"]}.',
              'Extract the entire folder, then open the .bwproject file inside it.',
              'All current project media dependencies are included in their original relative locations.',
              'Embedded plugin states remain inside the unmodified project file.', '']
    if plugins:
        readme += ['Additional plugin references recorded in this project:', *['- ' + value for value in plugins], '',
                   'Plugin binaries are not included. Their presence and operation were not tested for this package.', '']
    else:
        readme += ['No VST/CLAP binary paths were found during the offline project check.', '']
    readme += ['Media presence and archive integrity were checked offline. Playback was not tested.', '']
    files['README.txt'] = '\n'.join(readme).encode('utf-8')
    return row, folder.name, files


def main():
    evidence = json.loads((OUT / 'content-verification.json').read_text(encoding='utf-8'))
    rows = [row for row in evidence['local'] if row['id'] in (3, 15)]
    if {row['id'] for row in rows} != {3, 15}:
        raise ValueError('Expected exactly the two verified local projects')
    # Check all source hashes before producing either package.
    prepared = [prepare(row) for row in rows]
    DEST.mkdir(exist_ok=True)
    for _, folder, _ in prepared:
        target = DEST / (folder + '.zip')
        if target.exists() or target.with_suffix('.zip.partial').exists():
            raise FileExistsError(f'Refusing to overwrite existing package: {target}')
    packages = []
    for row, folder, files in prepared:
        target = DEST / (folder + '.zip')
        temp = target.with_suffix('.zip.partial')
        expected = {f'{folder}/{name}': digest(data) for name, data in files.items()}
        with zipfile.ZipFile(temp, 'x', compression=zipfile.ZIP_DEFLATED, compresslevel=6) as archive:
            for name, data in files.items():
                archive.writestr(f'{folder}/{name}', data)
        with zipfile.ZipFile(temp) as archive:
            if archive.testzip() is not None:
                raise ValueError(f'Archive CRC failed: {temp}')
            if set(archive.namelist()) != set(expected):
                raise ValueError(f'Archive member list mismatch: {temp}')
            for member, expected_hash in expected.items():
                if digest(archive.read(member)) != expected_hash:
                    raise ValueError(f'Archive content mismatch: {member}')
        # Recheck originals to detect concurrent changes during packaging.
        prepare(row)
        temp.rename(target)
        packages.append({'id': row['id'], 'title': row['title'], 'path': str(target),
                         'size': target.stat().st_size, 'sha256': digest(target.read_bytes()),
                         'required_media_files': len(row['document']['dependencies']),
                         'archive_members': expected, 'crc_ok': True, 'all_member_hashes_verified': True,
                         'source_hashes_unchanged': True})
        print(f'{target.name}: {target.stat().st_size:,} bytes, {len(expected)} entries, CRC and SHA-256 verified.', flush=True)
    manifest = {'created_at': datetime.now(timezone.utc).isoformat(),
                'source_audit': str(OUT / 'content-verification.json'), 'packages': packages}
    (DEST / 'package-manifest.json').write_text(json.dumps(manifest, indent=2), encoding='utf-8')


if __name__ == '__main__':
    main()
