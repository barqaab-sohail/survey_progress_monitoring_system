import json, math
from pathlib import Path
from collections import Counter,defaultdict
p=Path('outputs/cholistan-r949-pole-only-review')
ds={n:json.loads((p/(n+'.json')).read_text(encoding='utf-8-sig')) for n in ['generated','approved','previous']}
ts={n:{v['name']:v for v in d['tables']} for n,d in ds.items()}
for name,t in ts.items():
 s=t['InstSection']['rows']; nodes={r['NodeId']:r for r in t['Node']['rows']}; ids={r['SectionId'] for r in s}; adj=defaultdict(set)
 bad=[]
 for r in s:
  a,b=r['FromNodeId'],r['ToNodeId'];adj[a].add(b);adj[b].add(a)
  if a not in nodes or b not in nodes or a==b:bad.append(r['SectionId'])
 seen=set(); components=[]
 for n in nodes:
  if n in seen:continue
  todo=[n]; comp=set()
  while todo:
   v=todo.pop()
   if v in comp:continue
   comp.add(v);todo.extend(adj[v]-comp)
  seen.update(comp);components.append(len(comp))
 print('\n',name,'components',components,'bad endpoints',bad,'duplicate sections',len(s)-len(ids),'duplicate nodes',t['Node']['count']-len(nodes))
 print('orphan section references',{n:sum(r.get('SectionId') not in ids for r in v['rows']) for n,v in t.items() if v['rows'] and 'SectionId' in v['rows'][0]})
 print('longest',[(r['SectionId'],r['FromNodeId'],r['ToNodeId'],round(r['SectionLength_MUL'] or 0,2),r['SectionPhases']) for r in sorted(s,key=lambda r:r['SectionLength_MUL'] or 0,reverse=True)[:8]])
 print('years',dict(Counter(r['YearNumber'] for r in t['InstMymLoads']['rows'])))
 print('annual totals',{y:{q:sum((r.get(f'Phase{i}{q}') or 0) for r in t['InstMymLoads']['rows'] if r['YearNumber']==y for i in [1,2,3]) for q in ['Customers','Kva']} for y in sorted(set(r['YearNumber'] for r in t['InstMymLoads']['rows']))})
 print('zero customer poles',sum(sum(r.get(f'Phase{i}Customers') or 0 for i in [1,2,3])==0 for r in t['Loads']['rows']))
 print('null demand fields',{q:sum(r.get(f'Phase{i}{q}') is None for r in t['Loads']['rows'] for i in [1,2,3]) for q in ['Kva','Kw','Kvar']})
 if name=='generated':
  for r in s[:3]:print('first section', {k:r[k] for k in ['SectionId','FromNodeId','ToNodeId','Description','SectionLength_MUL','SectionPhases']})
  print('nonpole loads',[(r['SectionId'],sum(r.get(f'Phase{i}Customers') or 0 for i in [1,2,3])) for r in t['Loads']['rows'] if r['SectionId'].endswith('.1')])
a,b=ts['generated'],ts['approved']
for n in a:
 aa={x['name']:x for x in a[n]['indexes']};bb={x['name']:x for x in b[n]['indexes']}
 if aa!=bb:print('index differences',n,'only gen',{k:v for k,v in aa.items() if k not in bb},'only ref',{k:v for k,v in bb.items() if k not in aa},'changed',[k for k in aa.keys()&bb.keys() if aa[k]!=bb[k]])
print('extra reference relationships',[(r['name'],r['table'],r['foreign_table']) for r in ds['approved']['relationships'] if r not in ds['generated']['relationships']])
for n in ['SAI_Control','InstFeeders','InstPrimaryTransformers','InstMeterPoints','InstMymMeter','InstMymSwDevPos','InstMeterDmd']:
 print('same previous',n,a[n]['rows']==ts['previous'][n]['rows'])
old={r['SectionId']:r for r in ts['previous']['InstSection']['rows']}; new=a['InstSection']['rows']; print('base section changes',[(r['SectionId'],[k for k in r if r[k]!=old[r['SectionId']][k]]) for r in new if r!=old.get(r['SectionId'])])
print('transformer node distance',math.hypot(a['Node']['rows'][1]['X']-a['Node']['rows'][2]['X'],a['Node']['rows'][1]['Y']-a['Node']['rows'][2]['Y']))
