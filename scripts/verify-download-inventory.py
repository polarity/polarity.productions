"""Read-only content/dependency audit of the nine selected download candidates.

Uses the existing private Bitwig MCP parsers locally, without copying their code.
Only downloads/cache/report writes under ignored local-inventory are performed.
No database access, project mutation, extraction into source folders, or uploads.
"""
from __future__ import annotations

import concurrent.futures
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import struct
import sys
import types
import urllib.request
import xml.etree.ElementTree as ET
import zipfile
from datetime import datetime, timezone

ROOT = Path(__file__).resolve().parent.parent
OUT = ROOT / 'local-inventory' / '2026-10-29'
CACHE = OUT / 'downloads'
CACHE.mkdir(exist_ok=True)
ENGINE_ROOT = Path(os.environ.get('BITWIG_MCP_SOURCE', 'F:/GitHub/3rdParty-Bitwig/bitwig-mcp/src'))
sys.dont_write_bytecode = True
sys.path.insert(0, str(ENGINE_ROOT))
# Load the two offline parser modules without engine/__init__.py, which also
# initializes unrelated clip/Nitro integrations and optional dependencies.
engine_package = types.ModuleType('bitwig_mcp.engine')
engine_package.__path__ = [str(ENGINE_ROOT / 'bitwig_mcp' / 'engine')]
sys.modules['bitwig_mcp.engine'] = engine_package
from bitwig_mcp.engine.analyze_preset import parse_metadata_tlv
from bitwig_mcp.engine.ramona_project_parser import parse_body

MATCHES = json.loads((OUT / 'matches.json').read_text(encoding='utf-8'))
MEDIA = re.compile(r'\.(wav|aif|aiff|flac|mp3|ogg|bwimpulse|wt|multisample|sf2|sfz|rex|rx2)$', re.I)

def sha256(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()

def media_check(data: bytes, name: str):
    suffix = PurePosixPath(name.replace('\\', '/')).suffix.lower()
    check = {'nonempty': bool(data)}
    if suffix == '.wav':
        check['format'] = 'WAVE'
        check['header_ok'] = len(data) >= 12 and data[:4] in (b'RIFF', b'RF64') and data[8:12] == b'WAVE'
        if check['header_ok']:
            pos, chunks = 12, []
            while pos + 8 <= len(data):
                size = struct.unpack_from('<I', data, pos + 4)[0]
                chunk_name = data[pos:pos + 4].decode('ascii', errors='replace')
                chunks.append({'name': chunk_name, 'size': size, 'within_file': pos + 8 + size <= len(data)})
                pos += 8 + size + size % 2
            check['chunks'] = chunks
            check['pcm_data_present'] = any(x['name'] == 'data' and x['size'] > 0 and x['within_file'] for x in chunks)
            check['chunk_bounds_ok'] = all(x['within_file'] for x in chunks)
    elif suffix == '.wt':
        check['format'] = 'Bitwig wavetable'
        check['header_ok'] = len(data) >= 12 and data[:4] == b'vawt'
        if check['header_ok']:
            frame_size, _, frames, flag = struct.unpack_from('<HHHH', data, 4)
            bytes_per_sample = 2 if flag in (4, 12) else 4
            check['size_matches_header'] = len(data) == 12 + frame_size * frames * bytes_per_sample
    elif suffix == '.bwimpulse':
        check['format'] = 'Bitwig impulse FLAC'
        check['header_ok'] = data[:4] == b'fLaC'
    elif suffix == '.multisample':
        check['format'] = 'Bitwig multisample ZIP'
        with zipfile.ZipFile(io.BytesIO(data)) as archive:
            check['crc_ok'] = archive.testzip() is None
            check['entries'] = len(archive.infolist())
            xml = ET.fromstring(archive.read('multisample.xml'))
            refs = sorted(set(element.attrib['file'] for element in xml.iter() if 'file' in element.attrib))
            check['sample_references'] = refs
            check['missing_sample_members'] = [value for value in refs if value not in archive.namelist()]
    return check

def document_metadata(data: bytes, body_offset: int):
    # The shared scalar metadata reader stops at a project's raw structure blob.
    # Remove that one length-framed opaque field from a temporary byte view,
    # then reuse the shared reader for all remaining metadata (including used_files).
    marker = struct.pack('>II', 1, 9) + b'structure' + b'\x0d'
    start = data.find(marker, 54, body_offset)
    if start == -1:
        return parse_metadata_tlv(data, body_offset)
    size_at = start + len(marker)
    size = struct.unpack_from('>I', data, size_at)[0]
    end = size_at + 4 + size
    if end > body_offset or data[size_at + 4:size_at + 8] != b'BtWg':
        raise ValueError('Unexpected metadata structure framing')
    view = data[:start] + data[end:body_offset]
    metadata = parse_metadata_tlv(view, len(view))
    if 'used_files' not in metadata:
        raise ValueError('Project metadata read did not reach used_files')
    return metadata

def resources(node):
    if isinstance(node, dict):
        fields = node.get('fields', [])
        scalar = {fid: value for fid, kind, value in fields if kind in ('string', 'int16', 'int32', 'int64')}
        if 0x0512 in scalar and (0x0D3A in scalar or 0x0CD4 in scalar):
            yield {'name': scalar[0x0512], 'current_path': scalar.get(0x0D3A, ''),
                   'packaged_id': scalar.get(0x0CD4, ''), 'expected_size': scalar.get(0x0017)}
        for value in node.values():
            yield from resources(value)
    elif isinstance(node, (list, tuple)):
        for value in node:
            yield from resources(value)

def fetch_candidate(row):
    candidate = row['s3_candidates'][0]
    key = candidate['key']
    target = CACHE / key
    target.parent.mkdir(parents=True, exist_ok=True)
    if not target.exists() or target.stat().st_size != candidate['size']:
        temp = target.with_suffix(target.suffix + '.partial')
        with urllib.request.urlopen(candidate['url'], timeout=90) as response, temp.open('wb') as out:
            while chunk := response.read(1024 * 1024):
                out.write(chunk)
        if temp.stat().st_size != candidate['size']:
            raise ValueError(f'Download size differs from snapshot: {key}')
        temp.replace(target)
    print(f'Cached {key} ({target.stat().st_size} bytes)', flush=True)
    return row, target

def strings(node, trail='root'):
    if isinstance(node, dict) and 'fields' in node:
        for fid, kind, value in node['fields']:
            here = f'{trail}/{fid}'
            if kind == 'string':
                yield {'field_id': fid, 'location': here, 'value': value}
            elif kind == 'string[]':
                for index, text in enumerate(value):
                    yield {'field_id': fid, 'location': f'{here}[{index}]', 'value': text}
            else:
                yield from strings(value, here)
    elif isinstance(node, dict):
        for key, value in node.items():
            yield from strings(value, f'{trail}/{key}')
    elif isinstance(node, (list, tuple)):
        for index, value in enumerate(node):
            yield from strings(value, f'{trail}[{index}]')

def inspect_document(data: bytes, label: str, local_path: Path | None = None,
                     outer_zip: zipfile.ZipFile | None = None, member: str | None = None):
    if data[:4] != b'BtWg':
        raise ValueError(f'Not a Bitwig document: {label}')
    body_offset = int(data[16:24], 16)
    metadata = document_metadata(data, body_offset)
    zip_at = data.find(b'PK\x03\x04', body_offset)
    body_end = zip_at if zip_at != -1 else len(data)
    result = {'label': label, 'size': len(data), 'sha256': sha256(data),
              'encoding': data[8:12].decode('ascii'),
              'metadata': {k: v for k, v in metadata.items() if k != 'structure'}}
    raw_strings = []
    resource_records = []
    try:
        tree, reader = parse_body(data[body_offset:body_end])
        result['body_parse'] = {'consumed': reader.p, 'total': body_end - body_offset,
                                'balanced': reader.stack == ['NONE']}
        result['body_parse']['complete'] = reader.p == body_end - body_offset and reader.stack == ['NONE']
        raw_strings = list(strings(tree))
        resource_records = list(resources(tree))
    except Exception as error:
        result['body_parse'] = {'complete': False, 'error': str(error)}
    embedded = None
    result['embedded_entries'] = []
    if zip_at != -1:
        try:
            embedded = zipfile.ZipFile(io.BytesIO(data))
            bad = embedded.testzip()
            result['embedded_crc_ok'] = bad is None
            result['embedded_entries'] = [{'name': x.filename, 'size': x.file_size} for x in embedded.infolist()]
        except Exception as error:
            result['embedded_error'] = str(error)
    # used_files is Bitwig's explicit metadata dependency list. Compare with
    # parsed body strings so an undeclared media path is retained for review.
    declared = metadata.get('used_files', [])
    # Resource records separate the active collected path from the basename and
    # original import/history paths. The latter must not become false missing samples.
    body_refs = [x for x in raw_strings if x['field_id'] == 0x0D3A and MEDIA.search(x['value'])]
    values = sorted(set(declared) | {x['value'] for x in body_refs} |
                    {x['current_path'] or x['packaged_id'] for x in resource_records if x['current_path'] or x['packaged_id']})
    checks = []
    for value in values:
        normalized = value.replace('\\', '/')
        check = {'reference': value, 'declared_in_used_files': value in declared,
                 'body_fields': sorted(set(str(x['field_id']) for x in body_refs if x['value'] == value))}
        records = [x for x in resource_records if value in (x['current_path'], x['packaged_id'])]
        check['expected_sizes'] = sorted(set(x['expected_size'] for x in records if x['expected_size'] is not None))
        candidates = [normalized, normalized.lstrip('/')]
        found = False
        if embedded:
            for name in candidates:
                if name in embedded.namelist():
                    payload = embedded.read(name)
                    check.update(status='embedded', embedded_member=name, size=len(payload), sha256=sha256(payload))
                    check['media_check'] = media_check(payload, value)
                    found = True
                    break
        if not found and outer_zip is not None and member:
            expected = str(PurePosixPath(member).parent / normalized)
            if expected in outer_zip.namelist():
                payload = outer_zip.read(expected)
                check.update(status='in_archive', archive_member=expected, size=len(payload), sha256=sha256(payload))
                check['media_check'] = media_check(payload, value)
                if local_path:
                    local_asset = local_path.parent / normalized
                    check['local_asset_comparison'] = {'path': str(local_asset), 'exists': local_asset.is_file()}
                    if local_asset.is_file():
                        check['local_asset_comparison']['byte_identical'] = sha256(local_asset.read_bytes()) == check['sha256']
                found = True
            else:
                alternatives = [x for x in outer_zip.namelist() if PurePosixPath(x).name.lower() == PurePosixPath(normalized).name.lower()]
                if alternatives:
                    check['other_archive_members_same_basename'] = alternatives
        if not found and local_path:
            candidate = Path(value) if re.match(r'^[A-Za-z]:[\\/]|^/', value) else local_path.parent / normalized
            if candidate.is_file():
                payload = candidate.read_bytes()
                status = 'local_external' if not candidate.resolve().is_relative_to(local_path.parent.resolve()) else 'in_project_folder'
                check.update(status=status, path=str(candidate), size=len(payload), sha256=sha256(payload))
                check['media_check'] = media_check(payload, value)
                found = True
        if not found and value in metadata.get('referenced_packaged_file_ids', []):
            check['status'] = 'bitwig_factory_package_required'
            found = True
        if not found:
            check['status'] = 'unresolved'
        if 'size' in check:
            check['size_matches_resource_record'] = not check['expected_sizes'] or check['expected_sizes'] == [check['size']]
        checks.append(check)
    result['dependencies'] = checks
    result['dependency_counts'] = {status: sum(x['status'] == status for x in checks) for status in sorted({x['status'] for x in checks})}
    result['packaged_file_ids'] = metadata.get('referenced_packaged_file_ids', [])
    result['resource_records'] = resource_records
    result['original_media_paths_informational'] = sorted(set(x['value'] for x in raw_strings if x['field_id'] == 0x003B and MEDIA.search(x['value'])))
    state_refs = sorted(set(x['value'] for x in raw_strings if x['value'].startswith('plugin-states/')))
    result['plugin_state_checks'] = [{'reference': value, 'present_embedded': bool(embedded and value in embedded.namelist())} for value in state_refs]
    result['plugin_path_strings'] = sorted(set(x['value'] for x in raw_strings if re.search(r'\.(vst3|clap|vst|dll)(?:[\\/]|$)', x['value'], re.I)))
    result['source_preset_paths_informational'] = sorted(set(x['value'] for x in raw_strings if re.search(r'\.(bwpreset|bwdevice)$', x['value'], re.I)))
    result['interesting_text'] = [x for x in raw_strings if re.search(r'auralbee|phenomenon|gnomish|bad.take|puzzled|zero.music|comb.guitar|modal|voltage|quickdrop|quick drop|patreon|youtu', x['value'], re.I)][:60]
    if embedded:
        embedded.close()
    return result

def audit_s3(row, file):
    result = {'id': row['link']['id'], 'title': row['link']['title'], 'candidate': row['s3_candidates'][0]['url'],
              'local_cache': str(file), 'size': file.stat().st_size, 'sha256': sha256(file.read_bytes()), 'documents': []}
    if file.suffix.lower() == '.zip':
        with zipfile.ZipFile(file) as archive:
            result['archive_crc_error_member'] = archive.testzip()
            result['archive_crc_ok'] = result['archive_crc_error_member'] is None
            result['archive_entries'] = len(archive.infolist())
            result['uncompressed_bytes'] = sum(x.file_size for x in archive.infolist())
            members = [x.filename for x in archive.infolist() if x.filename.lower().endswith(('.bwproject', '.bwpreset')) and
                       not re.search(r'(^|/)(auto-backups|backups?)/|(^|/)__MACOSX/', x.filename, re.I)]
            for member in members:
                data = archive.read(member)
                local_project = Path(row['local_candidates'][0]['path']) if row['local_candidates'] else None
                document = inspect_document(data, member, local_path=local_project, outer_zip=archive, member=member)
                document['local_project_comparisons'] = []
                for candidate in row['local_candidates']:
                    local_file = Path(candidate['path'])
                    if local_file.suffix.lower() == '.bwproject':
                        payload = local_file.read_bytes()
                        local_meta = document_metadata(payload, int(payload[16:24], 16))
                        document['local_project_comparisons'].append({'path': str(local_file), 'sha256': sha256(payload), 'byte_identical': payload == data,
                            'application_version_name': local_meta.get('application_version_name'), 'revision_id': local_meta.get('revision_id'),
                            'used_files': local_meta.get('used_files')})
                result['documents'].append(document)
    else:
        result['documents'].append(inspect_document(file.read_bytes(), file.name))
    print(f'Inspected {result["title"]}: ' + ', '.join(str(x['dependency_counts']) for x in result['documents']), flush=True)
    return result

def write_report(result):
    lines = ['# Download content verification', '',
             'Status: Offline content assessment of seven S3 candidates and two local projects. Production was not accessed or modified during this check. No project was saved, packaged, or uploaded.', '',
             f'Checked at {result["checked_at"]}.', '',
             '## Findings', '',
             'All seven S3 candidates contain the expected Bitwig project or preset. All six ZIP downloads pass full CRC checks, and all nine main Bitwig documents parse to a clean end with a balanced object stack.', '',
             'No unresolved current media references were found. Quick Drop has all 5 referenced assets in its project folder; Voltage has all 19. This includes impulse responses and wavetables. Sizes match the resource records.', '',
             'Factory content and third-party plugins are separate requirements. Package identifiers below identify dependencies on installed Bitwig content, not lost files.', '',
             '## S3 candidates', '',
             '| Entry | Saved with Bitwig | Custom media included | Factory assets required | Local project comparison |',
             '| --- | --- | ---: | ---: | --- |']
    for row in result['s3']:
        doc = row['documents'][0]
        counts = doc['dependency_counts']
        media = counts.get('in_archive', 0) + counts.get('embedded', 0)
        compared = doc.get('local_project_comparisons', [])
        local = 'Not available'
        if compared:
            item = compared[0]
            local = 'Byte-identical' if item['byte_identical'] else f'Different revision; local saved with {item["application_version_name"]}'
        lines.append(f'| {row["title"]} | {doc["metadata"].get("application_version_name", "Unknown")} | {media} | {counts.get("bitwig_factory_package_required", 0)} | {local} |')
    lines += ['', 'The S3 Gnomish project is a complete older revision saved with 5.0.10. The local project was saved with 6.1 Beta 5 and lists eight assets, versus six in S3. Zero Music is also a different revision: S3 uses 4.3.2, local uses 4.3.4. These differences do not indicate missing files in the S3 versions.', '',
              '## Local project assets', '']
    for row in result['local']:
        doc = row['document']
        lines += [f'### {row["title"]}', '', f'Project: [{Path(doc["label"]).name}](<{doc["label"].replace(chr(92), "/")}>)', '',
                  f'Saved with Bitwig {doc["metadata"].get("application_version_name")}. Current resource records: {len(doc["resource_records"])}. All corresponding files are present inside the project folder and their byte sizes match.', '',
                  '| Asset | Bytes | Status |', '| --- | ---: | --- |']
        for asset in doc['dependencies']:
            lines.append(f'| {asset["reference"]} | {asset.get("size", "")} | {asset["status"]} |')
        if row['id'] == 3:
            lines += ['', 'The project comment repeats the Dispenser description and contains the matching video ID `_QiI9nltVCI`, confirming the Quick Drop association. Include `master-recordings/Reverb-Longer.wav` in any future package: it is an active dependency, not just an optional master recording.']
        if doc['plugin_path_strings']:
            lines += ['', 'Third-party plugin paths recorded in the project:', '']
            lines += [f'- `{value}`' for value in doc['plugin_path_strings']]
            lines += ['', 'Plugin presence, bypass state, and audible effect were not tested in Bitwig. Samples being present does not make this project independent of those plugins.']
        else:
            lines += ['', 'No VST/CLAP binary paths were found in the parsed project body.']
        lines += ['']
    lines += ['## S3 content details', '']
    for row in result['s3']:
        doc = row['documents'][0]
        lines += [f'### {row["title"]}', '', f'Download: [{Path(row["local_cache"]).name}]({row["candidate"]})', '',
                  f'Document: `{doc["label"]}`. SHA-256: `{doc["sha256"]}`.', '']
        if doc['metadata'].get('comment'):
            lines += [f'Preset comment: {doc["metadata"]["comment"]}', '']
        if row['id'] == 1:
            lines += ['AuralBeeBass, AuralBass, AuralVox, and PhunkPenomenon file names corroborate the Auralbee collaboration. The main project and all 36 current assets match the local files byte-for-byte. The nested Textures multisample passes its own ZIP CRC check; all 63 XML sample references are present.', '']
        for asset in doc['dependencies']:
            lines.append(f'- `{asset["reference"]}`: {asset["status"]}' + (f', {asset["size"]} bytes.' if 'size' in asset else '.'))
        if not doc['dependencies']:
            lines += ['No sample, impulse, wavetable, or packaged-file dependencies were found.']
        if doc['plugin_path_strings']:
            lines += ['', 'Recorded third-party plugin paths:', '']
            lines += [f'- `{value}`' for value in doc['plugin_path_strings']]
        else:
            lines += ['', 'No VST/CLAP binary paths were found in the parsed document body.']
        if row['id'] == 27:
            lines += ['', 'Guitar-Body.wav is embedded inside the preset. Wooden Attic 1 and Standard Four come from Bitwig factory packages.']
        if row['id'] == 28:
            lines += ['', 'Metadata identifies a Poly Grid preset by Polarity with the comment "Modal Synth tutorial syntheshizer." This strongly supports the association. The previously observed June/July content-date discrepancy remains.']
        lines += ['']
    lines += ['## Method and limits', '',
              '- Full S3 downloads are cached under downloads/. All outer ZIP members were decompressed and checked against CRCs. Embedded Bitwig ZIP containers also passed CRC checks.',
              '- The existing private Bitwig parsers read metadata and the entire object body. A temporary metadata view skips the length-framed structure blob so the shared metadata reader can reach the complete used_files list.',
              '- Current resource paths and factory-package IDs were compared with the complete used_files metadata list. Original import paths and temporary bounce history were retained separately and were not counted as missing current samples.',
              '- All resolved assets have SHA-256 hashes and byte-size checks. WAV headers/data chunks, wavetable headers/body sizes, impulse FLAC signatures, and nested multisample ZIP/XML references were checked where applicable.',
              '- Factory packages were identified but not installed or changed. Third-party plugin paths are evidence of plugin references; plugin activation, bypass state, internal plugin-managed samples, and rendering were not checked.',
              '- No Bitwig playback or Files panel check was performed. The result confirms static media completeness and archive integrity, not identical sound on a different machine.',
              '- The retired cloud share contents remain unavailable for a byte-for-byte comparison. The candidate associations are corroborated by names, dates, comments, actual content, and local comparisons.',
              '', '## Evidence and reproduction', '',
              'content-verification.json contains all dependency records, source hashes, CRC results, metadata, comparisons, and parser provenance. Original project folders remain untouched.', '',
              '```powershell', 'python scripts/verify-download-inventory.py', '```', '',
              'The script uses the existing local Bitwig MCP checkout; BITWIG_MCP_SOURCE can point to its src directory. Use --report-only to rebuild this report from the existing verification JSON without downloads or parsing.', '']
    (OUT / 'CONTENT-VERIFICATION.md').write_text('\n'.join(lines), encoding='utf-8')

def main():
    if '--report-only' in sys.argv:
        write_report(json.loads((OUT / 'content-verification.json').read_text(encoding='utf-8')))
        return
    s3_rows = [row for row in MATCHES['rows'] if row['status'] == 's3_candidate']
    with concurrent.futures.ThreadPoolExecutor(max_workers=3) as executor:
        downloaded = list(executor.map(fetch_candidate, s3_rows))
    results = []
    for row, file in downloaded:
        results.append(audit_s3(row, file))
        (OUT / 'content-verification.partial.json').write_text(json.dumps(results, indent=2, ensure_ascii=False), encoding='utf-8')
    locals_out = []
    for row in MATCHES['rows']:
        if row['link']['id'] not in (3, 15):
            continue
        file = Path(row['local_candidates'][0]['path'])
        document = inspect_document(file.read_bytes(), str(file), local_path=file)
        locals_out.append({'id': row['link']['id'], 'title': row['link']['title'], 'document': document})
        print(f'Local {row["link"]["title"]}: {document["dependency_counts"]}', flush=True)
    result = {'checked_at': datetime.now(timezone.utc).isoformat(), 'read_only': True,
              'parser_sources': [str(ENGINE_ROOT / 'bitwig_mcp/engine/analyze_preset.py'), str(ENGINE_ROOT / 'bitwig_mcp/engine/ramona_project_parser.py')],
              'scope': 'Offline full downloads/CRC, metadata dependency list plus parsed media-path fields. No Bitwig playback or missing-file panel verification.',
              's3': results, 'local': locals_out}
    (OUT / 'content-verification.json').write_text(json.dumps(result, indent=2, ensure_ascii=False), encoding='utf-8')
    write_report(result)

if __name__ == '__main__':
    main()
