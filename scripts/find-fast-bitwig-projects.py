"""Read-only tempo/channel search of local Bitwig projects; no DAW/session changes."""
from __future__ import annotations
from datetime import datetime, timezone
from pathlib import Path
import json
import hashlib
import math
import re
import runpy
import subprocess
import sys

ROOT = Path(__file__).resolve().parent.parent
SOURCE = Path('D:/Projects-Bitwig-Studio')
OUT = ROOT/'local-inventory/2026-10-29/fast-project-search'
OUT.mkdir(exist_ok=True)
audit = runpy.run_path(str(ROOT/'scripts/verify-download-inventory.py'), run_name='audit_import')
from bitwig_mcp.engine import project_reader

def write(name, value):
    (OUT/name).write_text(json.dumps(value, indent=2, ensure_ascii=False), encoding='utf-8')

def metadata_view(data, body_offset):
    # Version-1 files have a 40-byte header, whereas the existing metadata
    # reader expects 42. Pad a temporary view; never modify the project file.
    if data[40:44] == bytes.fromhex('00000004'):
        return data[:40]+b'\0\0'+data[40:], body_offset+2
    return data, body_offset

def channel_names(data, body_offset):
    region = data[40:body_offset]
    names = [name for _,name in project_reader._scan_marker(region, project_reader.FID_DISPLAY_NAME, project_reader.TAG_STRING)]
    method = 'Typed length-prefixed metadata structure strings'
    if not names and b'BtWg00010000' in region:
        # Legacy structure blobs use encoding 0000: null-terminated strings.
        names = []
        for match in re.finditer(bytes.fromhex('0ad108'), region):
            end = region.find(b'\0',match.end())
            raw = region[match.end():end]
            if end>=0 and 0<len(raw)<200 and all(x>=32 for x in raw):
                try: names.append(raw.decode('utf-8'))
                except UnicodeDecodeError: names.append(raw.decode('latin-1'))
        method = 'Typed null-terminated legacy metadata structure strings'
    return [name for name in names if name!='Project'], method

def tempo(data, body_offset):
    body = data[body_offset:]
    # Older projects: the root's transport field 0x0BD9 contains tempo parameter
    # 0x0211, whose current numeric value is field 0x02C8. Reuse the real parser
    # for this small object; never infer tempo from arbitrary numeric values.
    marker = bytes.fromhex('00000bd909000000d7')
    pos = body.find(marker, 0, 65536)
    if pos >= 0:
        transport, reader = audit['parse_body'](body[pos+5:])
        parameters = [v for fid, kind, v in transport['fields'] if fid == 0x0211 and kind == 'object']
        if len(parameters) == 1:
            values = [v for fid, kind, v in parameters[0]['fields'] if fid == 0x02C8 and kind == 'double']
            if len(values) == 1:
                return values[0], 'Parsed legacy transport/tempo parameter'
    # Newer bodies name the transport parameter TEMPO. Restrict discovery to
    # the initial transport region, then use the shared typed-field scanner.
    region = body[:16384]
    ids = project_reader._scan_marker(region, project_reader.FID_PARAM_ID, project_reader.TAG_STRING)
    values = []
    for pos, name in ids:
        if name == 'TEMPO':
            candidates = project_reader._scan_marker(region[pos:pos+110], project_reader.FID_PARAM_VALUE_DOUBLE, project_reader.TAG_DOUBLE)
            if candidates:
                values.append(candidates[0][1])
    if len(values) == 1:
        return values[0], 'Named TEMPO parameter in transport region; typed-field scan'
    return None, 'Tempo not recognized; no default substituted'

def scan():
    files, backups, errors = [], {}, []
    def walk(folder):
        try:
            entries = list(folder.iterdir())
        except OSError as error:
            errors.append({'path': str(folder), 'error': str(error)})
            return
        for entry in entries:
            if entry.is_symlink():
                continue
            if entry.is_dir():
                walk(entry)
            elif entry.suffix.lower() == '.bwproject':
                relative = entry.relative_to(SOURCE)
                if re.search(r'(^|[/\\])(auto-backups|backups?)([/\\]|$)', str(relative), re.I):
                    top = relative.parts[0]
                    previous = backups.get(top)
                    if previous is None or entry.stat().st_mtime > previous.stat().st_mtime:
                        backups[top] = entry
                else:
                    files.append(entry)
    walk(SOURCE)
    main_roots = {file.relative_to(SOURCE).parts[0] for file in files}
    orphan_backups = [file for top, file in backups.items() if top not in main_roots]
    files.extend(orphan_backups)
    records = []
    for index, file in enumerate(sorted(files)):
        try:
            data = file.read_bytes()
            if data[:4] != b'BtWg':
                raise ValueError('Not a BtWg file')
            body_offset = int(data[16:24],16)
            bpm, method = tempo(data, body_offset)
            if bpm is not None and (not math.isfinite(bpm) or not 10 <= bpm <= 1000):
                raise ValueError('Implausible tempo value')
            names, names_method = channel_names(data, body_offset)
            metadata_warning = None
            view, meta_end = metadata_view(data, body_offset)
            try:
                meta = audit['document_metadata'](view, meta_end)
            except ValueError as error:
                # Older metadata need not expose used_files. Tempo/channel
                # discovery remains valid; do not silently drop those projects.
                meta = audit['parse_metadata_tlv'](view, meta_end)
                metadata_warning = str(error)
            record = {'path': str(file), 'relative': str(file.relative_to(SOURCE)), 'tempo_bpm': bpm, 'tempo_method': method,
                      'named_channels': len(names), 'channel_names': names,
                      'channel_names_method': names_method,
                      'channel_count_available': bool(names),
                      'title': meta.get('title',''), 'comment': meta.get('comment',''),
                      'saved_with': meta.get('application_version_name'), 'used_files': meta.get('used_files'), 'metadata_warning': metadata_warning,
                      'size': len(data), 'orphan_backup': file in orphan_backups}
            record['near_174_bpm'] = bpm is not None and abs(bpm-174) <= 0.01
            records.append(record)
        except Exception as error:
            errors.append({'path': str(file), 'error': str(error)})
        if (index+1) % 200 == 0:
            print(f'Inspected {index+1}/{len(files)} project files', flush=True)
    candidates = sorted([r for r in records if r['tempo_bpm'] is not None and r['tempo_bpm'] >= 170], key=lambda r: (-r['named_channels'], r['relative']))
    result = {'checked_at': datetime.now(timezone.utc).isoformat(), 'root': str(SOURCE), 'main_project_files': len(files)-len(orphan_backups),
              'orphan_backups_considered': len(orphan_backups), 'channel_count_definition': 'Named channels in project metadata structure, excluding Project; includes groups, returns and master channels; not a count of audio/instrument tracks only',
              'min_bpm': 170, 'many_channels_threshold': 20, 'records': records, 'candidates': candidates, 'errors': errors}
    write('scan.json', result)
    print(json.dumps({'files':len(files),'errors':len(errors),'unrecognized_tempo':sum(r['tempo_bpm'] is None for r in records),
                      'candidates':len(candidates),'at_least_20_channels':sum(r['named_channels']>=20 for r in candidates),
                      'top_candidates':[{k:r[k] for k in ('relative','tempo_bpm','named_channels')} for r in candidates[:25]]},ensure_ascii=False), flush=True)

def walk_objects(node):
    if isinstance(node,dict):
        if 'fields' in node:
            yield node
        for value in node.values():
            yield from walk_objects(value)
    elif isinstance(node,(list,tuple)):
        for value in node:
            yield from walk_objects(value)

def inspect():
    scan_data = json.loads((OUT/'scan.json').read_text(encoding='utf-8'))
    # Inspect the largest projects plus the strongest tempo/date leads without
    # excluding later resaves or unrelated working names from the main inventory.
    candidates = scan_data['candidates']
    chosen = list(candidates[:12])
    extra = sorted([r for r in candidates if r['near_174_bpm']],key=lambda r:(0 if re.search(r'202[0-3]',r['relative']) else 1,-r['named_channels']))[:16]
    for row in extra:
        if row not in chosen:
            chosen.append(row)
    comparison = OUT/'render-comparison.json'
    if comparison.exists():
        compared = json.loads(comparison.read_text(encoding='utf-8'))
        top_paths = {path for row in compared['results'] if not row['control_missing_project'] for path in row['project_paths']}
        best = [row for row in candidates if row['path'] in top_paths]
        # Add only the five best waveform matches, then preserve the broader
        # tempo/channel shortlist already selected above.
        best_order = [p for r in compared['results'] if not r['control_missing_project'] for p in r['project_paths']][:5]
        for row in best:
            if row['path'] in best_order and row not in chosen:
                chosen.append(row)
    results = []
    for record in chosen:
        file = Path(record['path'])
        data = file.read_bytes()
        offset = int(data[16:24],16)
        end = data.find(b'PK\x03\x04',offset)
        body = data[offset:end if end>=0 else len(data)]
        try:
            tree, reader = audit['parse_body'](body)
            objects = list(walk_objects(tree))
            # Confirm marker-discovered tempo against the complete object tree.
            named_tempo, old_tempo = [], []
            for obj in objects:
                fields = obj['fields']
                scalar = {fid:value for fid,kind,value in fields if kind in ('string','double')}
                if scalar.get(0x02BD) == 'TEMPO' and 0x02C8 in scalar:
                    named_tempo.append(scalar[0x02C8])
                if obj.get('field_id') == 215:
                    for fid,kind,value in fields:
                        if fid==0x0211 and kind=='object':
                            old_tempo += [v for f,k,v in value['fields'] if f==0x02C8 and k=='double']
            positions = []
            def field(obj, fid, kind):
                return [v for f,k,v in obj['fields'] if f==fid and k==kind]
            # Follow the verified arranger containment map. Generic FID 0x0C1E
            # is also used for device parameter ranges and is not clip position.
            for track in objects:
                if track['field_id'] not in (0x0090,0x01DD):
                    continue
                name = field(track,0x015B,'string')
                for arranger in field(track,0x015D,'object'):
                    for container in field(arranger,0x0238,'object'):
                        for events in field(container,0x021F,'object_list'):
                            for event in events:
                                if not isinstance(event,dict) or event.get('field_id') not in (0x0047,0x00EE):
                                    continue
                                starts, lengths = field(event,0x02AF,'double'), field(event,0x0026,'double')
                                if starts and lengths:
                                    positions.append({'track':name[0] if name else '', 'position_beats':starts[0], 'length_beats':lengths[0], 'end_beats':starts[0]+lengths[0]})
            text = list(audit['strings'](tree))
            hints = [x for x in text if re.search(r'cross[ _-]*group|parsnip|grung|echo(?:e)?s.*silence|2023-02-18|UvJVS9TbEUI',x['value'],re.I)]
            root_strings = {str(fid):v for fid,kind,v in tree['fields'] if kind=='string'}
            resources = list(audit['resources'](tree))
            result = {'record':record,'sha256':hashlib.sha256(data).hexdigest(),'body_parse_complete':reader.p==len(body) and reader.stack==['NONE'],
                      'parsed_tempos':sorted(set(named_tempo+old_tempo)), 'root_strings':root_strings,
                      'arranger_clips':positions,'max_arranger_clip_end_beats':max((p['end_beats'] for p in positions),default=None), 'matching_name_hints':hints,
                      'resource_names':[x['name'] for x in resources],
                      'original_paths':[x['value'] for x in text if x['field_id']==0x003B and re.search(r'[/\\]',x['value'])]}
            results.append(result)
            print(f'{record["relative"]}: {record["tempo_bpm"]} BPM, {record["named_channels"]} named channels, parsed tempo {result["parsed_tempos"]}, hints {len(hints)}',flush=True)
        except Exception as error:
            results.append({'record':record,'error':str(error)})
        write('inspected.json',results)

def compare_renders():
    import numpy as np
    scan_data = json.loads((OUT/'scan.json').read_text(encoding='utf-8'))
    projects = [x for x in scan_data['candidates'] if x['named_channels']>=20]
    def key(name):
        tokens = re.split(r'[^a-z0-9]+',name.lower())
        ignored = {'dnb','amb','chill','mte','tfs','mh','lor','tip','dub','tut','pst','tst','jun'}
        return ''.join(x for x in tokens if x not in ignored and not re.fullmatch(r'\d+bpm',x))
    # Require the remaining normalized suffix to be an export timestamp or empty,
    # so ANEWWAY does not accidentally claim ANEWWAY2's render.
    mappings = []
    for file in Path('D:/Output/Rendered').rglob('*'):
        if file.suffix.lower() not in ('.wav','.flac','.mp3','.aif','.aiff'):
            continue
        render_key = key(file.stem)
        possible = []
        for project in projects:
            prefix = key(Path(project['path']).stem)
            if len(prefix)>=5 and render_key.startswith(prefix):
                suffix = render_key[len(prefix):]
                if not suffix or re.match(r'20\d{6}',suffix):
                    possible.append(project)
        if possible:
            mappings.append({'path':str(file),'projects':possible})
    # Prefer a lossless copy when the same render is present as both WAV and MP3.
    by_stem = {}
    for row in mappings:
        stem = str(Path(row['path']).with_suffix(''))
        old = by_stem.get(stem)
        if old is None or Path(row['path']).suffix.lower() in ('.wav','.flac'):
            by_stem[stem] = row
    errors, probed = [], []
    for row in by_stem.values():
        try:
            process = subprocess.run(['ffprobe','-v','error','-show_entries','format=duration:format_tags','-of','json',row['path']],capture_output=True,check=True)
            info = json.loads(process.stdout)
            row['duration_seconds'] = float(info['format']['duration'])
            row['tags'] = info['format'].get('tags',{})
            duration_close = abs(row['duration_seconds']-281.379313)<3
            exact_tempo = any(x['near_174_bpm'] for x in row['projects'])
            original_era = any(not re.match(r'^20\d\d',Path(x['path']).stem) or Path(x['path']).stem[:10]<='2023-04-02' for x in row['projects'])
            row['selection_score'] = 1000*duration_close+100*exact_tempo+50*original_era+max(x['named_channels'] for x in row['projects'])/10
            if row['duration_seconds']<=1200:
                probed.append(row)
        except Exception as error:
            errors.append({'path':row['path'],'error':str(error)})
    selected = sorted(probed,key=lambda x:-x['selection_score'])[:80]
    control = {'path':'D:/Output/Rendered/2023-02-18_cross-group_parsnip_grung 2023-02-18 2101.flac', 'projects':[], 'control_missing_project':True}
    selected.append(control)
    write('render-selection.json',{'matched_renders':len(mappings),'unique_renders':len(by_stem),'selected':selected,'errors':errors})
    reference_file = 'D:/Output/Releases/Archive/2023 - Multi Dimensional Concept/2023-02-18_Echoes-of-Silence.wav'
    def decode(file):
        response = subprocess.run(['ffmpeg','-v','error','-i',str(file),'-ac','1','-ar','4000','-f','f32le','-'],capture_output=True,check=True)
        signal = np.frombuffer(response.stdout,dtype='<f4').astype(np.float64)
        return signal-signal.mean()
    reference = decode(reference_file)
    ref_energy = np.sum(reference**2)
    transforms, results = {}, []
    for index,row in enumerate(selected):
        try:
            signal = decode(row['path'])
            length = len(reference)+len(signal)-1
            fft_length = 1<<(length-1).bit_length()
            if fft_length not in transforms:
                transforms[fft_length] = np.fft.rfft(reference,fft_length)
            correlation = np.fft.irfft(transforms[fft_length]*np.fft.rfft(signal[::-1],fft_length),fft_length)[:length]
            peak = int(np.argmax(np.abs(correlation)))
            norm = np.sqrt(ref_energy*np.sum(signal**2))
            results.append({'path':row['path'],'project_paths':[x['path'] for x in row['projects']],
                            'duration_seconds':len(signal)/4000,'global_normalized_correlation_magnitude':float(abs(correlation[peak])/norm) if norm else 0,
                            'lag_seconds':(peak-len(signal)+1)/4000,'control_missing_project':row.get('control_missing_project',False)})
        except Exception as error:
            errors.append({'path':row['path'],'error':str(error)})
        if (index+1)%10==0:
            print(f'Compared {index+1}/{len(selected)} existing renders',flush=True)
        write('render-comparison.json',{'reference':reference_file,'method':'Mono 4000 Hz global L2-normalized waveform cross-correlation with time-offset and polarity tolerance; ranking evidence only. Edits, new mixes or time stretching can hide relationships.',
                                       'results':sorted(results,key=lambda x:-x['global_normalized_correlation_magnitude']),'errors':errors})
    print(json.dumps({'renders_compared':len(results),'top':sorted(results,key=lambda x:-x['global_normalized_correlation_magnitude'])[:8]},ensure_ascii=False),flush=True)

def report():
    scan_data = json.loads((OUT/'scan.json').read_text(encoding='utf-8'))
    inspected = json.loads((OUT/'inspected.json').read_text(encoding='utf-8'))
    comparison = json.loads((OUT/'render-comparison.json').read_text(encoding='utf-8'))
    def file_link(file,label=None):
        return f'[{label or Path(file).stem}](<{str(file).replace(chr(92),"/")}>)'
    def bpm(value):
        return f'{value:.3f}'.rstrip('0').rstrip('.')
    candidates = scan_data['candidates']
    substantial = [r for r in candidates if r['named_channels']>=20]
    exact = [r for r in substantial if r['near_174_bpm']]
    def table(records):
        lines = ['| Project | BPM | Named channels | Saved with Bitwig |','| --- | ---: | ---: | --- |']
        for row in records:
            lines.append(f'| {file_link(row["path"],row["relative"].replace(chr(92)," / "))} | {bpm(row["tempo_bpm"])} | {row["named_channels"] if row["channel_names"] else "Unknown"} | {row["saved_with"] or "Unknown"} |')
        return lines
    full = ['# Local Bitwig projects at 170 BPM or faster','',
            'Status: Read-only inventory. Open links refer to original project files; this analysis did not open or save them in Bitwig.','',
            'Counts include groups, effect returns and master channels. Unknown channel counts are retained rather than treated as empty projects.','']+table(candidates)+['']
    (OUT/'ALL-CANDIDATES.md').write_text('\n'.join(full),encoding='utf-8')
    lines = ['# Fast Bitwig project candidates for Echoes of Silence','',
             'Status: Read-only local search. No source files, DAW sessions, or online records were changed. The original project has not been positively identified.','',
             f'The scan read {len(scan_data["records"]):,} main project files: {len(candidates)} have a stored tempo of at least 170 BPM; {len(substantial)} have at least 20 named channels. {len(exact)} of those are within 0.01 BPM of 174.','',
             'Channel counts include groups, returns and master channels. They are useful for comparing project complexity and are not counts of independent audio/instrument tracks only.','',
             '[All 170+ BPM candidates with direct project links](ALL-CANDIDATES.md)','',
             '## Listening shortlist','',
             'These are work-title candidates for a human listening comparison, not confirmed matches. The released Echoes of Silence WAV is about 281.379 seconds. At 174 BPM that equals 816 beats or 204 bars in 4/4, assuming the whole export uses that fixed tempo.','',
             '| Project | BPM | Named channels | Existing render | Reason to inspect |',
             '| --- | ---: | ---: | --- | --- |']
    for name in ['Hardroller','Soulmate','MorningCat']:
        project = next(r for r in candidates if Path(r['path']).stem==name)
        audio = next(r for r in comparison['results'] if project['path'] in r['project_paths'])
        reason = 'Relatively high waveform similarity among the compared renders; not proof of identity.'
        if name=='MorningCat':
            reason = 'Many channels, exactly 174 BPM, and saved with 5.3.12; a weaker waveform lead than Hardroller/Soulmate.'
        lines.append(f'| {file_link(project["path"],name)} | {bpm(project["tempo_bpm"])} | {project["named_channels"]} | {file_link(audio["path"],"Audio render")} | {reason} |')
    lines += ['', 'Hardroller and Soulmate were saved with Bitwig 3.x, so they cannot be the exact freshly saved 5.3 copy described in the Dispenser entry; at most they could be earlier source material. Their similarity scores can also be explained by shared rhythmic or bass content.','',
              '## Largest projects at 170 BPM or faster','']+table(candidates[:20])+['',
              '## Projects around 174 BPM with at least 20 named channels','']+table(exact)+['',
              '## Full object and arranger checks','',
              f'{len(inspected)} selected documents were examined with the complete object parser, covering the largest projects, 174 BPM/date leads, and the strongest render matches.','',
              '| Project | Tempo confirmed from parsed objects | Maximum parsed arranger clip end in beats | Name/path hints |',
              '| --- | --- | ---: | ---: |']
    for row in inspected:
        lines.append(f'| {file_link(row["record"]["path"])} | {row.get("parsed_tempos", row.get("error","Unknown"))} | {row.get("max_arranger_clip_end_beats") if row.get("max_arranger_clip_end_beats") is not None else "Unavailable"} | {len(row.get("matching_name_hints",[]))} |')
    lines += ['', 'Clip extents follow actual arranger clip containers, excluding launcher clips. They may include hidden/bounce-history tracks. They are not guaranteed to equal the export range, loop region, or audible duration. Unsupported arranger layouts are shown as unavailable, never as zero. No matching maximum clip end by itself establishes project identity.','',
              '## Existing render comparison','',
              f'{len(comparison["results"])-1} selected existing renders were compared with the release WAV, plus the previously found cross-group_parsnip_grung render as a control. This is not an exhaustive comparison of every project or render. No new audio was rendered from projects.','',
              '| Render | Available project | Waveform correlation magnitude |',
              '| --- | --- | ---: |']
    for row in comparison['results'][:12]:
        project = ', '.join(file_link(p) for p in row['project_paths']) or 'Project folder currently missing'
        lines.append(f'| {file_link(row["path"],Path(row["path"]).name)} | {project} | {row["global_normalized_correlation_magnitude"]:.4f} |')
    lines += ['', 'Method: mono waveform cross-correlation at 4000 Hz, allowing time offset and polarity reversal, normalized by full-file energy. Scores are ranking aids, not probabilities. Reused drum samples, sustained bass pitches, mastering, editing, and tempo changes can create or hide similarities.','',
              'The cross-group_parsnip_grung render remains the strongest measured lead, but its matching project folder is still absent. The earlier cyan_rocky_road_grader suggestion is not promoted by these results.','',
              '## Scope and reproducibility','',
              f'- Root: `{SOURCE}`. All main/non-backup .bwproject files were discovered afresh. Latest orphan backups would be included if a root had no main project; {scan_data["orphan_backups_considered"]} were found. Individual versions inside auto-backups were not tempo-ranked.',
              f'- Files read successfully: {len(scan_data["records"]):,}. Scan errors: {len(scan_data["errors"])}. Unrecognized stored tempo: {sum(r["tempo_bpm"] is None for r in scan_data["records"])}.',
              f'- Channel names unavailable in {sum(not r["channel_names"] for r in scan_data["records"])} files, including {sum(not r["channel_names"] for r in candidates)} fast candidates. Those remain visible in the full candidate list. Optional metadata is partial in {sum(bool(r["metadata_warning"]) for r in scan_data["records"])} older files.',
              '- The scanner reads actual typed tempo parameters, not BPM guesses from filenames. Older and newer project/metadata layouts are handled separately; no default 120 BPM is substituted.',
              '- scan.json retains tempo methods, channel names/counts, version metadata, file paths and warnings. inspected.json retains full-parser tempo confirmations, original paths, resource names, arranger summaries and SHA-256 hashes.',
              '- render-selection.json retains selection rules/results and render-comparison.json retains audio scores and errors. Working-title matches between project/render filenames are retrieval clues, not independent identity proof.',
              '', '```powershell','python scripts/find-fast-bitwig-projects.py','python scripts/find-fast-bitwig-projects.py --compare-renders','python scripts/find-fast-bitwig-projects.py --inspect','python scripts/find-fast-bitwig-projects.py --report','```','',
              'Existing local Bitwig MCP parsers are reused without copying their implementation. Audio comparison requires NumPy and ffmpeg/ffprobe. All analysis output stays under the ignored local-inventory directory.','']
    (OUT/'REPORT.md').write_text('\n'.join(lines),encoding='utf-8')
    print('Wrote '+str(OUT/'REPORT.md'))

if __name__=='__main__':
    if '--inspect' in sys.argv:
        inspect()
    elif '--compare-renders' in sys.argv:
        compare_renders()
    elif '--report' in sys.argv:
        report()
    else:
        scan()
