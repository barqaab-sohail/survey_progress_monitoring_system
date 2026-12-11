import json
from pathlib import Path
from collections import Counter
p=Path('outputs/cholistan-r949-pole-only-review')
for name in ['generated','approved','previous']:
 d=json.loads((p/(name+'.json')).read_text(encoding='utf-8-sig')); t={v['name']:v for v in d['tables']}
 print('\nFILE', name, 'tables',len(t),'relationships',len(d['relationships']))
 print('COUNTS', {n:v['count'] for n,v in t.items() if v['count']})
 for n in ['SAI_Control','InstFeeders','InstPrimaryTransformers','InstMeterPoints','InstDGens']:
  print(n,json.dumps(t.get(n,{}).get('rows',[]))[:4500])
 print('SECTION descriptions',dict(Counter(r.get('Description') for r in t['InstSection']['rows'])))
 print('load totals',{q:sum(r.get(f'Phase{i}{q}') or 0 for r in t['Loads']['rows'] for i in [1,2,3]) for q in ['Customers','Kva','Kw','Kvar','Kwh']})
 print('phase totals',{q:[sum(r.get(f'Phase{i}{q}') or 0 for r in t['Loads']['rows']) for i in [1,2,3]] for q in ['Customers','Kva']})
 print('section length',sum(r['SectionLength_MUL'] or 0 for r in t['InstSection']['rows']))
 print('nodes',[(r['NodeId'],r.get('Description')) for r in t['Node']['rows']][:15])
a,b=[{v['name']:v for v in json.loads((p/(n+'.json')).read_text(encoding='utf-8-sig'))['tables']} for n in ['generated','approved']]
print('\nONLY generated',sorted(a.keys()-b.keys()));print('ONLY approved',sorted(b.keys()-a.keys()))
for n in a.keys()&b.keys():
 if a[n]['fields']!=b[n]['fields']: print('FIELDS DIFFER',n, [f for f in a[n]['fields'] if f not in b[n]['fields']], [f for f in b[n]['fields'] if f not in a[n]['fields']])
 if a[n]['indexes']!=b[n]['indexes']: print('INDEXES DIFFER',n)
