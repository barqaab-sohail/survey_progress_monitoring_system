import json, math
from pathlib import Path
p=Path('outputs/cholistan-r949-pole-only-review'); a=json.loads((p/'generated.json').read_text(encoding='utf-8-sig'));t={v['name']:v for v in a['tables']}; nodes={r['NodeId']:r for r in t['Node']['rows']}
for s in sorted(t['InstSection']['rows'], key=lambda r:r['SectionLength_MUL'] or 0,reverse=True)[:7]:
 n1,n2=nodes[s['FromNodeId']],nodes[s['ToNodeId']];print(s['SectionId'],'stored',round(s['SectionLength_MUL'],2),'xy_distance',round(math.hypot(n1['X']-n2['X'],n1['Y']-n2['Y']),2))
for fn in Path('C:/Users/sohai/Downloads').glob('*1190117021*949*.json'):
 d=json.loads(fn.read_text(encoding='utf-8-sig'));snap=d['snapshot'];tr=snap['transformers'][0];print('\nJSON',fn.name,'mode',d['scope'].get('survey_node_mode'),'phase assumption',snap['configuration'].get('load_assumptions'))
 from collections import Counter
 counts=Counter()
 for s in tr['sections']:
  for c in s['consumers']:counts[c['category']]+=c['count'] or 0
 print('category_counts',dict(counts),'PV',len(tr.get('pv_records',[])),'cables',len(tr.get('service_cables',[])))
 print('phase recorded rows',sum(bool(r.get('consumer_phases')) for r in tr['entry_rows']))
 points={w['id']:w for w in snap['waypoints']}
 for s in tr['sections']:
  if str(s.get('end_reference')) in ['417','287','257','233','254']:
   print('source span',{k:s.get(k) for k in ['start_reference','end_reference','length_m','measured_length_m','geometry']}, 'ends',[{k:points.get(s.get(side+'_waypoint_id'),{}).get(k) for k in ['latitude','longitude','elevation','correction']} for side in ['start','end']])
 break
