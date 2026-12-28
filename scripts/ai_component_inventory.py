"""Regenerate the static AI dependency index from the current ZoloERP tree."""
import csv
import hashlib
from collections import defaultdict
from pathlib import Path
import re
import subprocess

root = Path(__file__).resolve().parents[1]
out = root / 'docs/ai/agent-rollout/ai-components.csv'
files = sorted(set(subprocess.check_output(
    ['git', 'ls-files', '-co', '--exclude-standard', '--', 'app', 'config',
     'bootstrap', 'routes', 'resources', 'database', 'tests', 'public/js', 'public/css', 'scripts'], cwd=root,
    text=True).splitlines()))
refs = defaultdict(set)
tokens = {}
hashes = defaultdict(list)
areas = {}
gates = {}
for file in files:
    path = root / file
    if not path.is_file() or path.suffix not in {'.php', '.js', '.ts', '.vue', '.json', '.css', '.sh'}:
        continue
    if file.startswith('public/') and not re.search(r'/(?:ai|copilot|mcp)[-_.]', file.lower()):
        continue
    data = path.read_bytes()
    source = data.decode('utf-8', 'replace')
    words = set(re.findall(r'[A-Za-z_]\w*', source))
    for word in words:
        if word[0].isupper():
            refs[word].add(file)
    if file.startswith('tests/'):
        continue
    if file.startswith('app/Ai/'):
        area = file.split('/')[2]
    elif (re.search(r'(?:^|/|_)(?:ai|copilot|erp_ai|mcp)(?:[._/-]|$)', file.lower())
          or re.search(r'(?:Ai|Mcp|Copilot)(?:[A-Z]|\.)', file)
          or 'App\\Ai\\' in source or 'erp_ai.' in source
          or re.search(r"""['"]ai[._](?:chat|actions|business_knowledge|infrastructure|runtime_skills|runs|credits|multimodal)""", source)):
        area = '/'.join(file.split('/')[:2]) if file.startswith('app/') else file.split('/')[0]
    else:
        continue
    areas[file] = area
    tokens[file] = words
    gates[file] = sorted(set(re.findall(r"""(?:erp_ai|ai_[a-z_]+)\.[a-z_.]*enabled\b""", source)))
    hashes[hashlib.sha256(data).hexdigest()].append(file)

names = {Path(f).stem for f in areas if f.startswith('app/') and f.endswith('.php')}
with out.open('w', newline='', encoding='utf-8') as stream:
    writer = csv.writer(stream, lineterminator='\n')
    writer.writerow(['area', 'file', 'AI class references', 'referenced by outside tests',
                     'test reference count', 'direct switches', 'identical files'])
    for f, area in areas.items():
        name = Path(f).stem
        callers = refs[name] - {f} if name in names else set()
        writer.writerow([area, f, ' '.join(sorted((tokens[f] & names) - {name})),
                         ' '.join(sorted(c for c in callers if not c.startswith('tests/'))),
                         sum(c.startswith('tests/') for c in callers), ' '.join(gates[f]),
                         ' '.join(c for group in hashes.values() if f in group for c in group if c != f)])
print(len(areas), 'files.', sum(len(v) > 1 for v in hashes.values()), 'duplicate groups.')

