import csv
import hashlib
import json
import math
from collections import Counter, defaultdict
from pathlib import Path

root = Path(__file__).parent
model = json.loads((root / 'generated.json').read_text(encoding='utf-8-sig'))
source = json.loads((root / 'source-validation.json').read_text(encoding='utf-8'))
tables = {t['name']: t['rows'] for t in model['tables']}
nodes = {n['NodeId']: n for n in tables['Node']}
reviews = {r['section_id']: r for r in source['span_reviews']}
provenance = {p['section_id']: p for p in source['provenance']}
old = json.loads((root.parent / 'mdb-nan-review/generated.json').read_text(encoding='utf-8-sig'))
old_sections = {s['SectionId']: s for t in old['tables'] if t['name'] == 'InstSection' for s in t['rows']}
rows = []
graph = defaultdict(set)
for section in tables['InstSection']:
    a, b = nodes[section['FromNodeId']], nodes[section['ToNodeId']]
    distance = math.hypot(a['X'] - b['X'], a['Y'] - b['Y'])
    length = section['SectionLength_MUL']
    span = reviews.get(provenance.get(section['SectionId'], {}).get('survey_section_id'), {})
    rows.append({'section_id': section['SectionId'], 'description': section['Description'],
                 'start': span.get('start_reference'), 'end': span.get('end_reference'),
                 'stored_length_m': length, 'node_distance_m': distance,
                 'ratio_to_node_distance': length / distance if distance else None,
                 'old_r949_length_m': old_sections.get(section['SectionId'], {}).get('SectionLength_MUL')})
    graph[section['FromNodeId']].add(section['ToNodeId'])
    graph[section['ToNodeId']].add(section['FromNodeId'])
distribution = [r for r in rows if r['description'] == 'Secondary Distribution']
nonfinite = [[name, index, field, str(value)] for name, entries in tables.items()
             for index, entry in enumerate(entries) for field, value in entry.items()
             if (isinstance(value, float) and not math.isfinite(value))
             or (isinstance(value, str) and value.strip().lower() in ['nan', '-nan', '-nan(ind)', 'inf', 'infinity'])]
seen, pending = set(), [next(iter(nodes))]
while pending:
    node = pending.pop()
    if node in seen:
        continue
    seen.add(node)
    pending.extend(graph[node] - seen)
summary = {'mdb': model['file'], 'mdb_sha256': model['sha256'],
           'source_json_sha256': source['source_sha256'], 'source_unchanged': source['source_unchanged'],
           'transformer': source['selected_transformer'], 'length_method': source['length_method'],
           'section_counts': dict(Counter(r['description'] for r in rows)),
           'distribution_count': len(distribution),
           'distribution_total_m': sum(r['stored_length_m'] for r in distribution),
           'distribution_min_m': min(r['stored_length_m'] for r in distribution),
           'distribution_max_m': max(r['stored_length_m'] for r in distribution),
           'all_sections_total_m': sum(r['stored_length_m'] for r in rows),
           'longest_spans': sorted(distribution, key=lambda r: r['stored_length_m'], reverse=True)[:8],
           'examples': [r for r in distribution if (r['start'], r['end']) in [('225', '233'), ('233', '244'), ('224', '417'), ('233', '287')]],
           'ratios_above_2': [r for r in distribution if r['ratio_to_node_distance'] is not None and r['ratio_to_node_distance'] > 2],
           'lengths_over_2000m': [r for r in distribution if r['stored_length_m'] > 2000],
           'stored_nonfinite': nonfinite, 'connected_nodes': len(seen), 'node_count': len(nodes),
           'connected_tree': len(seen) == len(nodes) and len(rows) == len(nodes) - 1,
           'duplicate_section_ids': len(rows) - len({r['section_id'] for r in rows}),
           'payload_length_differences': source['length_differences'],
           'source_validation_issues': source['issues']}
mdb_path = Path('C:/Users/sohai/Downloads') / model['file']
summary['mdb_unchanged'] = hashlib.sha256(mdb_path.read_bytes()).hexdigest() == model['sha256']
(root / 'summary.json').write_text(json.dumps(summary, indent=2), encoding='utf-8')
with (root / 'section-lengths.csv').open('w', newline='', encoding='utf-8') as output:
    writer = csv.DictWriter(output, fieldnames=list(rows[0]))
    writer.writeheader()
    writer.writerows(rows)
for key in ['distribution_count', 'distribution_total_m', 'distribution_min_m', 'distribution_max_m',
            'examples', 'ratios_above_2', 'stored_nonfinite', 'connected_tree', 'mdb_unchanged']:
    print(key, json.dumps(summary[key]))
