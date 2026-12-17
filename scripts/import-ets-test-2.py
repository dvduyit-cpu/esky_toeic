"""Read supplied DOCX content as data; validate all 200 questions before import."""
import html
import io
import json
import re
import zipfile
from pathlib import Path
from xml.etree import ElementTree as ET
import subprocess

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'storage/app/imports/ets-2026-test-2'
MEDIA = ROOT / 'storage/app/public/exam-media/ets-2026-test-2'
OUT.mkdir(parents=True, exist_ok=True)
MEDIA.mkdir(parents=True, exist_ok=True)
NS = {'w': 'http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'a': 'http://schemas.openxmlformats.org/drawingml/2006/main', 'r': 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'}
questions, groups = [], {}

def part_for(n):
    return next(p for end, p in [(6, 1), (31, 2), (70, 3), (100, 4), (130, 5), (146, 6), (200, 7)] if n <= end)

def listening_group(n):
    if n <= 6: return (n, n)
    if n <= 31: return None
    first = (32 + (n - 32) // 3 * 3) if n <= 70 else (71 + (n - 71) // 3 * 3)
    return (first, first + 2)

for kind, folder in [('listening', 'L'), ('reading', 'R')]:
    source = next(Path('C:/Users/dvduy/Downloads/TEST02', folder).glob('*.docx'))
    with zipfile.ZipFile(source) as archive:
        rels = {r.attrib['Id']: r.attrib['Target'] for r in ET.fromstring(archive.read('word/_rels/document.xml.rels'))}
        rows = []
        for p in ET.fromstring(archive.read('word/document.xml')).findall('.//w:p', NS):
            text = ''.join(t.text or '' for t in p.findall('.//w:t', NS)).strip()
            images = []
            for blip in p.findall('.//a:blip', NS):
                target = rels.get(blip.attrib.get('{'+NS['r']+'}embed'))
                if target:
                    images.append((target, archive.read('word/'+target)))
            rows.append((text, images))

    number = 1 if kind == 'listening' else 101
    current, pending, current_group = None, [], None
    for text, images in rows:
        if re.match(r'^PART\s+[1-7]', text):
            pending = []
            current_group = None
            continue
        heading = re.match(r'^Questions\s+(\d+)[–-](\d+)', text)
        if heading:
            current_group = (int(heading[1]), int(heading[2]))
            groups.setdefault(current_group, {'part': part_for(number), 'title': text, 'passage': [], 'images': []})
            pending = []
            continue
        start = re.match(r'^Question\s+(\d+)\s*:\s*(.*)', text)
        if start:
            assert current is None and int(start[1]) == number, (number, text)
            key = listening_group(number) if kind == 'listening' else current_group
            if key:
                group = groups.setdefault(key, {'part': part_for(number), 'title': f'Questions {key[0]}-{key[1]}', 'passage': [], 'images': []})
                if kind == 'reading': group['passage'].extend(pending)
            pending = []
            current = {'number': number, 'part': part_for(number), 'content': start[2], 'options': {}, 'group': f'{key[0]}-{key[1]}' if key else None}
            continue
        if images and not (kind == 'listening' and number == 1 and current is None):
            key = listening_group(number) if kind == 'listening' else current_group
            if key:
                group = groups.setdefault(key, {'part': part_for(number), 'title': f'Questions {key[0]}-{key[1]}', 'passage': [], 'images': []})
                group['images'].extend(images)
        answer = re.fullmatch(r'Đáp án đúng:\s*([ABCD])', text)
        if answer:
            assert current, (number, text)
            current['correct_option'] = answer[1]
            expected = list('ABC' if current['part'] == 2 else 'ABCD')
            assert list(current['options']) == expected, current
            if number <= 31:
                current['content'] = current['content'] or 'Listen and choose the correct answer.'
                current['options'] = {k: v or f'({k})' for k, v in current['options'].items()}
            assert current['content'] and all(current['options'].values()) and answer[1] in current['options'], current
            questions.append(current)
            current = None
            number += 1
            continue
        option = re.match(r'^\(([ABCD])\)\s*(.*)', text)
        if current:
            if option:
                assert option[1] not in current['options'], current
                current['options'][option[1]] = option[2]
            elif text:
                if current['options']:
                    last = next(reversed(current['options']))
                    current['options'][last] += '\n'+text
                else: current['content'] += '\n'+text
        elif text and not text.startswith(('Directions:', 'Statement (C)', 'Example Question:')):
            pending.append(text)
    assert number == (101 if kind == 'listening' else 201), number

result_groups = {}
for key, group in groups.items():
    assets, seen = [], set()
    for target, blob in group.pop('images'):
        if target in seen: continue
        seen.add(target)
        name = f'source-{key[0]}-{key[1]}-{len(assets)}'+Path(target).suffix
        (MEDIA / name).write_bytes(blob)
        assets.append(str(MEDIA / name))
    path = None
    if assets:
        name = f'group-{key[0]}-{key[1]}.webp'
        subprocess.run(['php', str(ROOT / 'scripts/stack-import-images.php'), str(MEDIA / name), *assets], check=True)
        path = 'exam-media/ets-2026-test-2/'+name
    result_groups[f'{key[0]}-{key[1]}'] = {**group, 'passage': ''.join('<p>'+html.escape(line)+'</p>' for line in group['passage']), 'media_path': path}
assert [q['number'] for q in questions] == list(range(1, 201))
for q in questions:
    assert not q['group'] or q['group'] in result_groups
    if q['part'] in [1, 6, 7]: assert q['group'], q
payload = {'title': 'ETS TOEIC 2026 - Đề 2', 'questions': questions, 'groups': result_groups, 'missing_audio': True}
(OUT / 'parsed.json').write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding='utf-8')
print(json.dumps({'questions': len(questions), 'groups': len(groups), 'parts': {p: sum(q['part']==p for q in questions) for p in range(1,8)}, 'images': sum(bool(g['media_path']) for g in result_groups.values())}))
