"""Read-only hardware-name and recording investigation for the missing project."""
from __future__ import annotations
import hashlib
import json
from pathlib import Path
import re
import runpy
import subprocess
import sys

ROOT=Path(__file__).resolve().parent.parent
BASE=ROOT/'local-inventory/2026-10-29'
OUT=BASE/'subharmonicon-search'
OUT.mkdir(exist_ok=True)
audit=runpy.run_path(str(ROOT/'scripts/verify-download-inventory.py'),run_name='audit_import')
index=json.loads((BASE/'fast-project-search/scan.json').read_text(encoding='utf-8'))
pattern=re.compile(r'sub[ _-]?harm|moog',re.I)

def save(name,value):
    (OUT/name).write_text(json.dumps(value,indent=2,ensure_ascii=False),encoding='utf-8')

def objects(node):
    if isinstance(node,dict):
        if 'fields' in node: yield node
        for value in node.values(): yield from objects(value)
    elif isinstance(node,(list,tuple)):
        for value in node: yield from objects(value)

def inspect():
    names=['CharmnonicJam','KreuzVerhör','LongLurk','2022-07-09_irritated_array','tfs-clouds','Saviour','fading memories','gelutschterDrops','2024-03-01_AMB_TRITONAGE']
    rows=[r for r in index['records'] if Path(r['path']).parent.name in names]
    results=[]
    for row in rows:
        file=Path(row['path'])
        data=file.read_bytes()
        offset=int(data[16:24],16)
        end=data.find(b'PK\x03\x04',offset)
        body=data[offset:end if end>=0 else len(data)]
        try:
            tree,reader=audit['parse_body'](body)
            strings=list(audit['strings'](tree))
            hits=[x for x in strings if pattern.search(x['value'])]
            tracks=[]
            for obj in objects(tree):
                if obj['field_id'] not in (0x0090,0x01DD): continue
                track_name=next((v for f,k,v in obj['fields'] if f==0x015B and k=='string'),'')
                text=list(audit['strings'](obj))
                matched=[x for x in text if pattern.search(x['value'])]
                if matched:
                    tracks.append({'name':track_name,'matching_text':matched,
                                   'device_name_strings':sorted(set(x['value'] for x in text if x['field_id'] in (0x009A,0x03EB,0x03FD)))})
            resources=list(audit['resources'](tree))
            audio=[]
            for resource in resources:
                value=resource['current_path']
                if not value: continue
                target=Path(value) if re.match(r'^[A-Za-z]:',value) else file.parent/value
                item={**resource,'path':str(target),'exists':target.is_file()}
                if target.is_file(): item['size']=target.stat().st_size
                if target.is_file() and pattern.search(value): item['sha256']=hashlib.sha256(target.read_bytes()).hexdigest()
                audio.append(item)
            results.append({'record':row,'parse_complete':reader.p==len(body) and reader.stack==['NONE'],
                            'matching_strings':hits,'matching_tracks':tracks,'media':audio})
            print(f'{file.parent.name}: {row["tempo_bpm"]} BPM, {len(hits)} text matches, {len(tracks)} matching track containers, {len(audio)} media references',flush=True)
        except Exception as error:
            results.append({'record':row,'error':str(error)})
        save('inspected.json',results)

def compare_audio():
    import numpy as np
    inspected=json.loads((OUT/'inspected.json').read_text(encoding='utf-8'))
    files=[]
    for row in inspected:
        for item in row.get('media',[]):
            if item['exists'] and pattern.search(item['current_path']) and Path(item['path']).suffix.lower() in ('.wav','.flac','.mp3'):
                files.append({'path':item['path'],'kind':'named hardware recording','project':row['record']['path']})
    for file in Path('D:/Output/Rendered').iterdir():
        if file.suffix.lower() not in ('.wav','.flac','.mp3'): continue
        if any(name.lower() in file.stem.lower() for name in ['CharmnonicJam','KreuzVerhör','LongLurk','irritated_array','tfs-clouds','Saviour','gelutschterDrops','fading memories']):
            files.append({'path':str(file),'kind':'existing full render'})
    def decode(file):
        process=subprocess.run(['ffmpeg','-v','error','-i',file,'-ac','1','-ar','4000','-f','f32le','-'],capture_output=True,check=True)
        values=np.frombuffer(process.stdout,dtype='<f4').astype(np.float64)
        return values-values.mean()
    ref='D:/Output/Releases/Archive/2023 - Multi Dimensional Concept/2023-02-18_Echoes-of-Silence.wav'
    original=decode(ref)
    energy=np.sum(original**2)
    transforms={}
    results=[]
    errors=[]
    for entry in files:
        try:
            test=decode(entry['path'])
            length=len(original)+len(test)-1
            size=1<<(length-1).bit_length()
            if size not in transforms: transforms[size]=np.fft.rfft(original,size)
            corr=np.fft.irfft(transforms[size]*np.fft.rfft(test[::-1],size),size)[:length]
            peak=int(np.argmax(np.abs(corr)))
            denominator=np.sqrt(energy*np.sum(test**2))
            score=float(abs(corr[peak])/denominator) if denominator else 0
            results.append({**entry,'duration_seconds':len(test)/4000,'waveform_correlation_magnitude':score,'lag_seconds':(peak-len(test)+1)/4000})
            print(f'{Path(entry["path"]).name}: correlation magnitude {score:.4f}',flush=True)
        except Exception as error: errors.append({'path':entry['path'],'error':str(error)})
        save('audio-comparison.json',{'reference':ref,'results':sorted(results,key=lambda x:-x['waveform_correlation_magnitude']),'errors':errors,
                                      'method':'Mono waveform cross-correlation at 4000 Hz; normalized across full files, tolerant of time offset and polarity; not proof of identity. Source recordings and full mixes have different normalization/overlap and must not be interpreted as equivalent confidence scores.'})

def duplicates():
    inspected=json.loads((OUT/'inspected.json').read_text(encoding='utf-8'))
    targets={}
    for row in inspected:
        for item in row.get('media',[]):
            if item['exists'] and (pattern.search(item['current_path']) or Path(row['record']['path']).parent.name=='CharmnonicJam'):
                file=Path(item['path'])
                targets[str(file)]={'size':file.stat().st_size,'sha256':hashlib.sha256(file.read_bytes()).hexdigest()}
    sizes={item['size'] for item in targets.values()}
    checked,hashed,errors,matches=0,0,[],[]
    for file in Path('D:/Projects-Bitwig-Studio').rglob('*'):
        if file.suffix.lower() not in ('.wav','.flac','.aif','.aiff') or file.is_symlink(): continue
        try:
            if not file.is_file(): continue
            checked+=1
            size=file.stat().st_size
            if size not in sizes: continue
            hashed+=1
            digest=hashlib.sha256(file.read_bytes()).hexdigest()
            same=[source for source,value in targets.items() if source!=str(file) and value['sha256']==digest]
            if same: matches.append({'path':str(file),'same_as':same,'sha256':digest})
        except OSError as error: errors.append({'path':str(file),'error':str(error)})
    save('recording-duplicates.json',{'targets':targets,'media_files_checked':checked,'size_matched_files_hashed':hashed,'matches':matches,'errors':errors})
    print(json.dumps({'media_files_checked':checked,'size_matched_files_hashed':hashed,'matches':matches,'errors':errors},ensure_ascii=True),flush=True)

def report():
    inspected=json.loads((OUT/'inspected.json').read_text(encoding='utf-8'))
    audio=json.loads((OUT/'audio-comparison.json').read_text(encoding='utf-8'))
    backup=json.loads((OUT/'backup-name-hits.json').read_text(encoding='utf-8'))
    duplicate=json.loads((OUT/'recording-duplicates.json').read_text(encoding='utf-8'))
    def link(file,label=None): return f'[{label or Path(file).name}](<{str(file).replace(chr(92),"/")}>)'
    lines=['# Subharmonicon recording search','',
           'Status: Read-only follow-up using the user recollection of a Moog Subharmonicon recording in Echoes of Silence. No original project or online data was changed.','',
           'The instrument name yields specific leads, but the original project is not confirmed. A named hardware track, a source preset label, and a recorded WAV are different kinds of evidence.','',
           '## Fast project leads','',
           '| Project | BPM | Named channels | Evidence |','| --- | ---: | ---: | --- |',
           f'| {link("D:/Projects-Bitwig-Studio/CharmnonicJam/CharmnonicJam.bwproject","CharmnonicJam")} | 172 | 14 | Exact track name Subharmonicon; it contains audio clips. The nested source resource retains the filename HW Microfreak-bounce-1.wav, so the hardware identity is not independently proved by the file name. |',
           f'| {link("D:/Projects-Bitwig-Studio/KreuzVerhör/KreuzVerhör.bwproject","KreuzVerhör")} | 172 | 60 | Actual recording files MoogArp-1.wav and MoogArp2-1.wav, plus matching track names. Generic Moog evidence does not establish Subharmonicon specifically. |','',
           'Both projects predate the 2023 release (their available renders are from 2022 and 2021 respectively). Both were saved with Bitwig 4.x, so neither is the exact freshly saved 5.3 copy described in the Dispenser entry. Earlier source material remains possible.','',
           '## Explicitly named recordings at other tempos','',
           '| Project | BPM | Named channels | Recording |','| --- | ---: | ---: | --- |',
           f'| {link("D:/Projects-Bitwig-Studio/2022-07-09_irritated_array/2022-07-09_irritated_array.bwproject","irritated_array")} | 100 | 27 | {link("D:/Projects-Bitwig-Studio/2022-07-09_irritated_array/recordings/subharmo-1.wav","subharmo-1.wav")} |',
           f'| {link("D:/Projects-Bitwig-Studio/LongLurk/LongLurk.bwproject","LongLurk")} | 120 | 33 | {link("D:/Projects-Bitwig-Studio/LongLurk/samples/Subharmonica-1.wav","Subharmonica-1.wav")} |','',
           'These files are concrete listening references. Their names and containing project tempos do not establish whether a trimmed, pitched, stretched, or renamed version was reused in Echoes of Silence.','',
           '## Other matching track or preset names','']
    for row in inspected:
        record=row['record']
        names=[name for name in record['channel_names'] if pattern.search(name)]
        lines.append(f'- {link(record["path"],Path(record["path"]).parent.name)}: {record["tempo_bpm"]} BPM, {record["named_channels"]} named channels; '+', '.join(names)+'.')
    lines+=['','85 BPM projects were retained as possible half-time 170 BPM leads. A hardware-input track without collected audio does not prove that a recording survives. Mother-32 labels were kept separate from explicit Subharmonicon references.','',
            '## Backup and duplicate search','',
            f'The binary name search found {len(backup)} project documents containing Subharm/Subharmonicon text, including {sum(r["backup"] for r in backup)} backups, across {len({Path(r["path"]).relative_to(Path("D:/Projects-Bitwig-Studio")).parts[0] for r in backup})} project roots. Among those matching documents, only CharmnonicJam and its backups have stored tempos of at least 170 BPM.','',
            f'The renamed-recording check compared sizes across {duplicate["media_files_checked"]:,} local WAV/FLAC/AIFF files and hashed {duplicate["size_matched_files_hashed"]} matching-size files against {len(duplicate["targets"])} named-recording/CharmnonicJam reference assets.','']
    if duplicate['matches']:
        for match in duplicate['matches']: lines.append(f'- Byte-identical recording: {link(match["path"])} matches '+', '.join(link(p) for p in match['same_as'])+'.')
    else: lines.append('No additional byte-identical copy was found under another file name. This does not exclude edited or converted copies.')
    lines+=['','## Audio comparison','',
            f'{len(audio["results"])} named recordings and existing full renders were compared with the release WAV. There was no strong waveform match in this set. The 172 BPM full renders were not tempo-normalized to 174 BPM, and source recordings may have been edited or stretched; low correlation is not a definitive exclusion.','',
            '| Audio | Kind | Correlation magnitude |','| --- | --- | ---: |']
    for row in audio['results']: lines.append(f'| {link(row["path"])} | {row["kind"]} | {row["waveform_correlation_magnitude"]:.4f} |')
    lines+=['','Scores use whole-file energy normalization. A solo recording in a full mix is not directly comparable with a full-render score. These values are retrieval aids, not confidence probabilities.','',
            '## Evidence','',
            '- inspected.json contains complete-parser results, exact matched strings/field IDs, track context, and current media existence checks.',
            '- backup-name-hits.json contains typed tempo/channel checks for every raw Subharm name hit, including backups.',
            '- recording-duplicates.json contains reference hashes and duplicate-search coverage. audio-comparison.json contains the comparison method and results.',
            '- The preceding broad fast-project inventory and its source files are in ../fast-project-search/. Counts include group, return and master channels.',
            '- All search terms, source records, and limitations are local. No project was loaded, saved, relinked, or restored.','']
    (OUT/'REPORT.md').write_text('\n'.join(lines),encoding='utf-8')
    print('Wrote '+str(OUT/'REPORT.md'))

if __name__=='__main__':
    if '--audio' in sys.argv: compare_audio()
    elif '--duplicates' in sys.argv: duplicates()
    elif '--report' in sys.argv: report()
    else: inspect()
