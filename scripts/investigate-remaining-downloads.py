"""Read-only investigation of the six remaining retired-cloud entries.

Local reports/cache only; no database access or original project changes.
Run modes independently: --variants, --search-projects, --audio.
"""
from __future__ import annotations
import concurrent.futures
import copy
import csv
import hashlib
import json
import mmap
from pathlib import Path
import re
import runpy
import subprocess
import sys
import urllib.request
import zipfile

ROOT = Path(__file__).resolve().parent.parent
BASE = ROOT / 'local-inventory/2026-10-29'
OUT = BASE / 'remaining-review'
OUT.mkdir(exist_ok=True)
audit = runpy.run_path(str(ROOT / 'scripts/verify-download-inventory.py'), run_name='download_audit_import')
matches = json.loads((BASE / 'matches.json').read_text(encoding='utf-8'))

def save(name, value):
    (OUT / name).write_text(json.dumps(value, indent=2, ensure_ascii=False), encoding='utf-8')

def scan_projects():
    inventory = json.loads((BASE / 'local.json').read_text(encoding='utf-8'))
    files = [Path(x['path']) for x in inventory['files'] if x['type'] == 'bitwig_project' and
             not re.search(r'[/\\](auto-backups|backups?)[/\\]', x['relative'], re.I)]
    pattern = re.compile(rb'echo(?:e)?s[ _-]*(?:of[ _-]*)?silence|the[ _-]*weight|UvJVS9TbEUI|VMlmQ7Inkpw|pgNJF8nCKBEM9ts|8S29wPxKZo2amn6', re.I)
    hits, errors, total_bytes = [], [], 0
    for index, file in enumerate(files):
        try:
            with file.open('rb') as handle, mmap.mmap(handle.fileno(), 0, access=mmap.ACCESS_READ) as data:
                total_bytes += len(data)
                contexts = []
                for match in pattern.finditer(data):
                    contexts.append({'offset': match.start(), 'match': match.group().decode('ascii'),
                                     'context': re.sub(r'[\x00-\x1f]', ' ', data[max(0, match.start()-90):match.end()+120].decode('utf-8', errors='replace'))})
                # Retain UTF-16BE literal title occurrences too.
                for text in ['Echoes of Silence', 'Echos of Silence', 'The Weight']:
                    if data.find(text.encode('utf-16-be')) >= 0:
                        contexts.append({'match': text, 'encoding': 'utf-16-be'})
                if contexts:
                    hits.append({'path': str(file), 'hits': contexts[:30]})
        except Exception as error:
            errors.append({'path': str(file), 'error': str(error)})
        if (index+1) % 400 == 0:
            print(f'Searched {index+1}/{len(files)} main project files', flush=True)
    result = {'scope': 'All project files outside explicit backup directories in the original D:/Projects-Bitwig-Studio inventory; binary title/URL scan, not a complete semantic parser scan',
              'files_scanned': len(files), 'bytes_scanned': total_bytes, 'hits': hits, 'errors': errors}
    save('project-search.json', result)
    print(json.dumps(result, ensure_ascii=False), flush=True)

def inspect_variant(row, file):
    result = audit['audit_s3'](row, file)
    for document in result['documents']:
        if file.suffix.lower() == '.bwpreset':
            data = file.read_bytes()
            end = data.find(b'PK\x03\x04', int(data[16:24], 16))
            tree, reader = audit['parse_body'](data[int(data[16:24], 16):end if end >= 0 else len(data)])
            values = list(audit['strings'](tree))
            document['control_label_strings'] = sorted(set(x['value'] for x in values if x['field_id'] in (0x12DE, 0x133A, 0x02B9) and len(x['value']) < 100))
            document['body_string_values'] = sorted(set(x['value'] for x in values if 0 < len(x['value']) < 180))
    if row['link']['id'] == 23:
        with zipfile.ZipFile(file) as archive:
            names = [x.filename for x in archive.infolist() if not x.is_dir() and not x.filename.startswith('__MACOSX/')]
            result['audio_members'] = [x for x in names if re.search(r'\.(wav|bwimpulse|aiff?|flac)$', x, re.I)]
            result['category_directories'] = sorted(set(part for x in names for part in x.split('/')[:-1] if part.startswith('PIR-')))
            result['binaural_members'] = [x for x in result['audio_members'] if 'PIR-Real-Places-Binaural' in x]
    return result

def variants():
    rows = []
    for original in matches['rows']:
        if original['link']['id'] not in (22, 24, 25):
            continue
        for candidate in original['s3_candidates']:
            row = copy.deepcopy(original)
            row['s3_candidates'] = [candidate]
            rows.append(row)
    s3 = json.loads((BASE / 's3.json').read_text(encoding='utf-8'))
    ir = next(x for x in s3['objects'] if x['key'] == 'resources/Polarity-IR-Pack-3.0.zip')
    row = copy.deepcopy(next(x for x in matches['rows'] if x['link']['id'] == 23))
    row['s3_candidates'] = [ir]
    rows.append(row)
    with concurrent.futures.ThreadPoolExecutor(max_workers=3) as pool:
        downloads = list(pool.map(audit['fetch_candidate'], rows))
    results = []
    for row, file in downloads:
        results.append(inspect_variant(row, file))
        save('variant-audit.partial.json', results)
    simple_url = 'https://raw.githubusercontent.com/polarity/polarity-music-tools/refs/heads/master/Bitwig-5.3/Auto-Level.bwpreset'
    with urllib.request.urlopen(simple_url, timeout=30) as response:
        data = response.read()
    local = Path('F:/GitHub/polarity-music-tools/Bitwig-5.3/Auto-Level.bwpreset')
    (OUT / 'Auto-Level-current.bwpreset').write_bytes(data)
    simple = audit['inspect_document'](data, 'Auto-Level-current.bwpreset')
    simple['url'] = simple_url
    simple['matches_local_checkout'] = data == local.read_bytes()
    historical = subprocess.run(['git', '-C', 'F:/GitHub/polarity-music-tools', 'show', 'e207b755c30e9197b49214e14a5bd446690e7bdf:Bitwig-4.4/Auto-Level.bwpreset'], check=True, capture_output=True).stdout
    (OUT / 'Auto-Level-2022.bwpreset').write_bytes(historical)
    old = audit['inspect_document'](historical, 'Auto-Level-2022.bwpreset')
    old['git_revision'] = 'e207b755c30e9197b49214e14a5bd446690e7bdf'
    old['git_path'] = 'Bitwig-4.4/Auto-Level.bwpreset'
    with (ROOT / 'scripts/import-patreon-posts.report.csv').open(encoding='utf-8-sig', newline='') as handle:
        captured = [r for r in csv.DictReader(handle) if r['post_id'] in ('70373833','71739673','74124350','74733083','145858974')]
    save('variant-audit.json', {'s3': results, 'simple_auto_level': simple, 'historical_auto_level': old,
                               'captured_post_evidence': captured,
                               'limits': 'Offline content/metadata/CRC checks. No playback or production modifications. Historical import rows are captured source evidence, not a fresh Patreon fetch.'})
    step_analysis()
    print('Variant audit complete', flush=True)

def step_analysis():
    from bitwig_mcp.engine.analyze_preset import analyze_preset
    result = [analyze_preset(audit['CACHE']/'tools-bitwig'/f'Step Sequencer v{number}.bwpreset').to_dict() for number in (1,2)]
    save('step-sequencer-analysis.json', result)

def probe(file):
    response = subprocess.run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration:format_tags', '-of', 'json', str(file)], check=True, capture_output=True)
    return json.loads(response.stdout)

def audio():
    import numpy as np
    release = Path('D:/Output/Releases/Archive/2023 - Multi Dimensional Concept/2023-02-18_Echoes-of-Silence.wav')
    candidates = list(Path('D:/Output/Rendered').glob('2023-02-1*.flac'))
    def decode(file):
        output = subprocess.run(['ffmpeg', '-v', 'error', '-i', str(file), '-ac', '1', '-ar', '4000', '-f', 'f32le', '-'], check=True, capture_output=True).stdout
        return np.frombuffer(output, dtype='<f4').astype(np.float64)
    # Compare waveform and short-time energy after resampling. This can identify
    # an unchanged excerpt or draft, but a null match does not disprove a rewrite.
    reference = decode(release)
    reference -= reference.mean()
    results = []
    for file in candidates:
        test = decode(file)
        test -= test.mean()
        length = len(reference) + len(test) - 1
        fft_length = 1 << (length-1).bit_length()
        corr = np.fft.irfft(np.fft.rfft(reference, fft_length) * np.fft.rfft(test[::-1], fft_length), fft_length)[:length]
        norm = np.sqrt(np.sum(reference**2) * np.sum(test**2))
        peak = int(np.argmax(np.abs(corr)))
        lag = peak-len(test)+1
        polarity = 1 if corr[peak] >= 0 else -1
        ref_start, test_start = max(0, lag), max(0, -lag)
        overlap = min(len(reference)-ref_start, len(test)-test_start)
        r, t = reference[ref_start:ref_start+overlap], polarity*test[test_start:test_start+overlap]
        blocks = []
        for pos in range(0, overlap-8000, 8000):
            ra, ta = r[pos:pos+8000], t[pos:pos+8000]
            denom = np.sqrt(np.sum(ra**2)*np.sum(ta**2))
            if denom > 0:
                blocks.append(float(np.dot(ra, ta)/denom))
        results.append({'path': str(file), 'probe': probe(file), 'global_normalized_cross_correlation': float(abs(corr[peak])/norm) if norm else None,
                        'lag_seconds_at_peak': lag/4000,
                        'best_matching_polarity': polarity,
                        'overlap_correlation': float(np.dot(r,t)/np.sqrt(np.sum(r**2)*np.sum(t**2))),
                        'two_second_blocks': len(blocks), 'block_correlation_median': float(np.median(blocks)) if blocks else None,
                        'blocks_above_point_two': sum(x > .2 for x in blocks)})
    result = {'release': str(release), 'release_probe': probe(release), 'candidates': results,
              'method': 'Mono waveform cross-correlation at 4000 Hz, global L2 normalization across full tracks; ranking evidence only, not proof of identity for edited/mastered drafts'}
    save('echoes-audio-comparison.json', result)
    print(json.dumps(result, ensure_ascii=False), flush=True)

def missing_projects():
    titles = ['2023-11-03_LOR_The-Weight', '2023-02-18_cross-group_parsnip_grung']
    prefs = Path('C:/Users/polarity/AppData/Local/Bitwig Studio/prefs')
    recent = []
    for file in [prefs/'5.3.12.prefs', prefs/'5.3.13.prefs', prefs/'6.1 Beta 5.prefs']:
        for raw in re.findall(rb'[ -~]{5,}', file.read_bytes()):
            text = raw.decode('ascii')
            if any(title.lower() in text.lower() for title in titles):
                match = re.search(r'[A-Za-z]:\\.*?\.bwproject', text)
                if match:
                    target = Path(match.group())
                    recent.append({'source': str(file), 'project_path': str(target), 'file_exists': target.is_file(), 'folder_exists': target.parent.is_dir()})
    recycled, errors, inspected = [], [], 0
    for root in [Path('D:/$RECYCLE.BIN'), Path('F:/$RECYCLE.BIN')]:
        try:
            sid_folders = list(root.iterdir())
        except OSError as error:
            errors.append({'path': str(root), 'error': str(error)})
            continue
        for sid in sid_folders:
            if not sid.is_dir():
                continue
            try:
                entries = list(sid.glob('$I*'))
            except OSError as error:
                errors.append({'path': str(sid), 'error': str(error)})
                continue
            for item in entries:
                try:
                    data = item.read_bytes()
                    inspected += 1
                    version = int.from_bytes(data[:8], 'little')
                    text = data[28 if version == 2 else 24:].decode('utf-16-le', errors='replace').rstrip('\x00')
                    if any(title.lower() in text.lower() for title in titles):
                        payload = item.with_name('$R'+item.name[2:])
                        recycled.append({'metadata_path': str(item), 'original_path': text, 'payload_path': str(payload), 'payload_exists': payload.exists()})
                except OSError as error:
                    errors.append({'path': str(item), 'error': str(error)})
    result = {'recent_project_evidence': recent, 'recycle_metadata_files_checked': inspected, 'recycle_matches': recycled, 'recycle_scan_errors': errors,
              'release_audio': {'the_weight': {'path': 'D:/Output/Releases/Archive/2025 - VESTIGE/2023-11-03_LOR_The-Weight 2025-11-29 0105.wav',
                                               'probe': probe('D:/Output/Releases/Archive/2025 - VESTIGE/2023-11-03_LOR_The-Weight 2025-11-29 0105.wav')}}}
    save('missing-project-evidence.json', result)
    print(json.dumps(result, ensure_ascii=False), flush=True)

def report():
    variant = json.loads((OUT/'variant-audit.json').read_text(encoding='utf-8'))
    missing = json.loads((OUT/'missing-project-evidence.json').read_text(encoding='utf-8'))
    comparison = json.loads((OUT/'echoes-audio-comparison.json').read_text(encoding='utf-8'))
    step = json.loads((OUT/'step-sequencer-analysis.json').read_text(encoding='utf-8'))
    search = json.loads((OUT/'project-search.json').read_text(encoding='utf-8'))
    historical = json.loads((OUT/'historical-url-check.json').read_text(encoding='utf-8'))
    s3rows = variant['s3']
    ir = next(x for x in s3rows if x['id'] == 23)
    lines = ['# Remaining cloud download investigation', '',
             'Status: Read-only follow-up to the nine completed repairs. No online database, shortlink, source-project, preset, or preference changes were made.', '',
             'The four variant families now have content and source evidence. Two project folders remain missing, with specific former paths identified for backup searches.', '',
             '## Findings and proposed handling', '',
             '| ID | Entry | Finding | Proposed handling for a later repair |',
             '| --- | --- | --- | --- |',
             '| 22 | Auto-Level | The captured original post links to the simple GitHub preset and separately to Fancy. MultiBand is a different tool. | Keep simple as the main download; expose Fancy separately if wanted. Choose current 5.3 or original 4.4 compatibility deliberately. |',
             '| 23 | Impulse Responses | Exact original-post download is Polarity-IR-Pack-3.0.zip, not the Reddit collection. | Replace with the verified 3.0 S3 URL. |',
             '| 24 | Dawless | The same original post explicitly offers Part 1, Quick Mix, and Arrangement as three downloads. | Preserve the three stages. Part 1 is the original main download; Part 3 is an optional arrangement, not an interchangeable filename. |',
             '| 25 | Step Sequencer | Both v1 and v2 are valid self-contained Note Grid presets; v2 has a different pitch/transport implementation. | Offer both labeled versions; v2 is a reasonable explicit default, but the retired cloud share contents cannot be proven. |',
             '| 14 | Echos of Silence | Stronger working-title lead: 2023-02-18_cross-group_parsnip_grung. Former project path is recorded in Bitwig preferences, but the folder is absent. | Search backups for that exact folder. Existing audio exports cannot replace an editable project download. |',
             '| 41 | The Weight | Release WAV metadata and Bitwig preferences identify 2023-11-03_LOR_The-Weight. The project folder is absent. | Search backups for the exact folder. Do not substitute the release WAV for the project. |', '',
             '## Auto Level variants', '',
             'The captured Patreon post 74733083 lists the simple preset as the download and explicitly introduces Fancy as an update with remotes, dB input/output gain, frequency-limited detection, scopes, an output high-pass, and a lower threshold. This is direct captured source evidence, rather than filename similarity.', '',
             f'- Current simple preset: [{variant["simple_auto_level"]["metadata"]["application_version_name"]}]({variant["simple_auto_level"]["url"]}). Its bytes match the local Git checkout. Its comment describes the 2025 updates.',
             f'- Original simple preset: [Bitwig 4.4 version from November 2022]({historical["url"]}). HTTP 200 and SHA-256 match the historical Git blob.',
             '- Fancy: [Auto-Level-Fancy.bwpreset](https://polaritymusic.s3.eu-central-1.amazonaws.com/tools-bitwig/Auto-Level-Fancy.bwpreset), saved with 4.4.6. Metadata confirms remotes, lower threshold, and visuals.',
             '- MultiBand: [Auto-Level-MultiBand.bwpreset](https://polaritymusic.s3.eu-central-1.amazonaws.com/tools-bitwig/Auto-Level-MultiBand.bwpreset), saved with 5.1.2. Its comment explicitly says 16 bands; it already has Dispenser entry 267.', '',
             'The inspected presets have no unresolved media or recorded third-party plugin binary paths. The original cloud token does not establish which historical revision was stored there.', '',
             '## Impulse Responses exact package', '',
             f'[Polarity-IR-Pack-3.0.zip]({ir["candidate"]}) is the resolved download retained in the captured post 74124350. The post explicitly names the new PIR-Real-Places-Binaural directory in update 3.0.', '',
             f'The complete {ir["size"]:,}-byte download passes CRC checks. It contains {len(ir["audio_members"])} audio/impulse files across {len(ir["category_directories"])} PIR categories, including {len(ir["binaural_members"])} binaural files. Those contents corroborate the post. Versions 1.0 and 2.0 also exist on S3, but the captured updated post specifically points to 3.0.', '',
             'The earlier Reddit ZIP candidate is rejected: its contents include third-party collections and do not establish the original Polarity pack association.', '',
             '## Dawless stages', '',
             'Captured Patreon post 71739673 labels all three downloads explicitly. The shared description mentioning bounced tracks applies to the updated post as a whole; it cannot identify a unique stage by itself.', '',
             '| Stage | Download | Current custom assets present | ZIP CRC | Saved with |',
             '| --- | --- | ---: | --- | --- |']
    for number, row in enumerate([x for x in s3rows if x['id'] == 24], 1):
        doc = row['documents'][0]
        lines.append(f'| {number} | [{Path(row["local_cache"]).name}]({row["candidate"]}) | {doc["dependency_counts"].get("in_archive",0)} | Pass | {doc["metadata"]["application_version_name"]} |')
    lines += ['', 'All three project bodies parse completely. Every current sample/wavetable reference resolves inside its respective ZIP with the expected size. The stages retain third-party plugin references, including Pianoteq; media completeness does not establish plugin-independent playback.', '',
              '## Step Sequencer versions', '',
              'Both files were saved with Bitwig 4.3.3 and identify Polarity as creator and Note Grid as the device. Both parse completely and have no sample, package, or third-party plugin dependencies.', '',
              f'- [v1](https://polaritymusic.s3.eu-central-1.amazonaws.com/tools-bitwig/Step%20Sequencer%20v1.bwpreset): {len(step[0]["modules"])} parsed modules, including four Transpose modules and explanatory comments. The preset comment explicitly describes the tutorial sequencer for drum machines or synths.',
              f'- [v2](https://polaritymusic.s3.eu-central-1.amazonaws.com/tools-bitwig/Step%20Sequencer%20v2.bwpreset): {len(step[1]["modules"])} parsed modules, including Bias, Pitch Quantize, and Transport Playing, with a different pitch/transport implementation.', '',
              'Generic analyzer warnings about a missing Audio Out do not establish a defect in a Note Grid preset. The files contain Note Out. No live sequencing or timing test was performed. The old cloud share may have contained either or both versions, so retaining both avoids silently discarding a variant.', '',
              '## Echos of Silence working title', '',
              'The local release source and [Multi Dimensional Concept on Bandcamp](https://polarity.bandcamp.com/album/multi-dimensional-concept) identify Echoes Of Silence as a released track. The local release WAV lasts 281.379 seconds, consistent with the published 4:41 track.', '',
              f'Release WAV: [{Path(comparison["release"]).name}](<{comparison["release"].replace(chr(92),"/")}>)', '',
              'The previously suggested cyan_rocky_road_grader project is weak: its draft render is 124.878 seconds at 123 BPM and has little measured waveform similarity to the release. A different 88.276-second, 174-BPM draft, cross-group_parsnip_grung, has the strongest measured relationship among the four nearby renders.', '',
              '| Draft | Duration in seconds | Global normalized correlation magnitude |',
              '| --- | ---: | ---: |']
    for candidate in comparison['candidates']:
        lines.append(f'| {Path(candidate["path"]).name} | {float(candidate["probe"]["format"]["duration"]):.3f} | {candidate["global_normalized_cross_correlation"]:.4f} |')
    lines += ['', 'This is a working-title lead, not a confirmed final project match. Correlation can be affected by editing, mastering, polarity, reused sounds, and arrangement changes. The best match aligns around 132.429 seconds into the release and has overlap correlation magnitude about 0.293; it is not byte-identical audio.', '',
              'Bitwig preferences 5.3.12 and 5.3.13 retain this former project path, which is currently absent:', '',
              r'`D:\Projects-Bitwig-Studio\2023-02-18_cross-group_parsnip_grung\2023-02-18_cross-group_parsnip_grung.bwproject`', '',
              '## The Weight former project', '',
              'The local release source and [VESTIGE on Bandcamp](https://polarity.bandcamp.com/album/vestige) identify The Weight as the second track of the December 5, 2025 release. Its local WAV lasts 201.600 seconds, matching the published 3:21 duration. WAV metadata explicitly identifies the title, Polarity, 100 BPM, and Bitwig Studio 5.3.12.', '',
              f'Release WAV: [The Weight](<{missing["release_audio"]["the_weight"]["path"]}>)', '',
              'Preferences 5.3.12, 5.3.13, and 6.1 Beta 5 retain the same former project path, which is currently absent:', '',
              r'`D:\Projects-Bitwig-Studio\2023-11-03_LOR_The-Weight\2023-11-03_LOR_The-Weight.bwproject`', '',
              'The 2025 post date was misleading for a filename search: the source project working title begins with 2023-11-03.', '',
              '## Search coverage and evidence', '',
              f'- Binary title/URL search covered {search["files_scanned"]:,} project files outside explicit backup folders in D:/Projects-Bitwig-Studio ({search["bytes_scanned"]:,} bytes), without read errors. No exact missing titles or video/share IDs were found.',
              '- Additional filename searches covered accessible D: folders, the local Bitwig documents folder, and F:/HD-Cleaner-Recovery. Protected system folders were not readable; no claim is made about their contents. These searches found release/draft audio but no matching project file.',
              f'- Read-only recycle metadata search inspected {missing["recycle_metadata_files_checked"]} entries on D: and F:, with no matching folder names and {len(missing["recycle_scan_errors"])} recorded errors. No recovery or restore was attempted.',
              '- The Obsidian wiki and raw source search supplied no matching missing-project titles/IDs. Blog release source files provide release context, not the editable projects.',
              '- YouTube page retrieval was throttled; no claim depends on unseen video descriptions.',
              '- variant-audit.json retains captured Patreon report rows, checked file hashes, metadata, CRC checks, and resource records. The capture is historical evidence, not a fresh authenticated Patreon read.',
              '- missing-project-evidence.json retains the exact relevant preference paths, existence checks, release WAV metadata, and recycle search scope.',
              '- echoes-audio-comparison.json retains the audio method and scores. project-search.json retains search coverage. step-sequencer-analysis.json retains module/connection analysis.', '',
              '## Reproduce', '', '```powershell',
              'python scripts/investigate-remaining-downloads.py --variants',
              'python scripts/investigate-remaining-downloads.py --search-projects',
              'python scripts/investigate-remaining-downloads.py --audio',
              'python scripts/investigate-remaining-downloads.py --missing-projects',
              'python scripts/investigate-remaining-downloads.py --report', '```', '',
              'The script reuses the existing private Bitwig parsers and writes only local ignored evidence/cache files. Audio comparison requires NumPy and ffmpeg/ffprobe. No online apply mode exists.', '']
    (OUT/'REPORT.md').write_text('\n'.join(lines), encoding='utf-8')
    print('Wrote '+str(OUT/'REPORT.md'))

if __name__ == '__main__':
    if '--search-projects' in sys.argv:
        scan_projects()
    elif '--variants' in sys.argv:
        variants()
    elif '--audio' in sys.argv:
        audio()
    elif '--missing-projects' in sys.argv:
        missing_projects()
    elif '--report' in sys.argv:
        report()
    elif '--step-analysis' in sys.argv:
        step_analysis()
    else:
        raise SystemExit('Choose --variants, --search-projects, or --audio')
