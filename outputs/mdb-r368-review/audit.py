import csv, hashlib, json, math
from collections import Counter, defaultdict
from pathlib import Path

root=Path(__file__).parent
source=Path('C:/Users/sohai/Downloads/synergee_t-1040620014_batch-94_r368.json')
model=json.loads((root/'generated.json').read_text(encoding='utf-8-sig'))
data=json.loads(source.read_text(encoding='utf-8-sig'))
snap=data['snapshot']; transformer=next(t for t in snap['transformers'] if t['id']==data['scope']['transformer_id'])
first_pair=min(r['pair_number'] for r in transformer['entry_rows'])
first_section=next(r['section_id'] for r in transformer['entry_rows'] if r['pair_number']==first_pair and r['designation']=='E')
tables={t['name']:t['rows'] for t in model['tables']}
nodes={n['NodeId']:n for n in tables['Node']}
points={str(p['id']):p for p in snap['waypoints']}
survey={}
for s in transformer['sections']:
    end=[e for e in transformer['entry_rows'] if e.get('designation')=='E' and e.get('section_id')==s['id']]
    if len(end)!=1: raise ValueError(f'Cannot resolve E row for section {s["id"]}')
    survey[str(int(end[0]['composite_identifier']))]=s

rows=[]
for section in tables['InstSection']:
    a,b=nodes[section['FromNodeId']],nodes[section['ToNodeId']]
    horizontal=math.hypot(a['X']-b['X'],a['Y']-b['Y'])
    s=survey.get(section['ToNodeId'],{}) if section['Description']=='Secondary Distribution' else {}
    start=points.get(str(s.get('start_waypoint_id')), {})
    origin='GPX'
    if s and s.get('start_waypoint_id') is None:
        start=transformer['header'].get('starting_pole_coordinates',{})
        origin=start.get('source','missing')
    end=points.get(str(s.get('end_waypoint_id')), {})
    def effective(p):
        return p|p['correction'] if p.get('correction') and p.get('correction_approved_by') and p.get('correction_approved_at') else p
    start,end=effective(start),effective(end)
    original_start_elevation=start.get('elevation')
    level_assumption=False
    verified_zero=original_start_elevation == 0 and start.get('elevation_correction',{}).get('approved_by') and start.get('elevation_correction',{}).get('approved_at')
    if s.get('id')==first_section and origin=='registered_transformer' and original_start_elevation in [0,None] and not verified_zero and isinstance(end.get('elevation'),(int,float)) and -500<=end['elevation']<=9000:
        start=start|{'elevation':end['elevation']};level_assumption=True
    elevations=[start.get('elevation'),end.get('elevation')]
    delta=abs(elevations[1]-elevations[0]) if all(isinstance(v,(int,float)) for v in elevations) else None
    length=section['SectionLength_MUL']
    rows.append({'SectionId':section['SectionId'],'description':section['Description'],'start_reference':s.get('start_reference'),'end_reference':s.get('end_reference'),'from_node':section['FromNodeId'],'to_node':section['ToNodeId'],'stored_length_m':length,'node_distance_m':horizontal,'ratio':length/horizontal if horizontal else None,'start_elevation_m':elevations[0],'end_elevation_m':elevations[1],'vertical_difference_m':delta,'start_source':origin if s else None,'original_start_elevation_m':original_start_elevation,'first_span_level_assumption':level_assumption,'measured_length_m':s.get('measured_length_m'),'geometry_points':len(s.get('geometry') or []),'predicted_3d_using_mdb_xy_m':math.hypot(horizontal,delta) if delta is not None else None})

dist=[r for r in rows if r['description']=='Secondary Distribution']
all_elevations=[p['elevation'] for p in snap['waypoints'] if isinstance(p.get('elevation'),(int,float))]
nonfinite=[]
for tn,items in tables.items():
    for i,row in enumerate(items):
        for field,value in row.items():
            if isinstance(value,float) and not math.isfinite(value): nonfinite.append([tn,i,field,str(value)])
            if isinstance(value,str) and value.strip().lower() in ['nan','-nan','-nan(ind)','inf','infinity']: nonfinite.append([tn,i,field,value])
ids={s['SectionId'] for s in tables['InstSection']}
meterids={m['SectionId'] for m in tables['InstMeterPoints']}
orphans={tn:sorted({r['SectionId'] for r in tables[tn]}-(meterids if tn in ['InstMymMeter','InstMeterDmd'] else ids)) for tn in ['Loads','InstMymLoads','InstMeterPoints','InstMymMeter','InstMeterDmd']}
graph=defaultdict(set)
for s in tables['InstSection']:
    graph[s['FromNodeId']].add(s['ToNodeId']);graph[s['ToNodeId']].add(s['FromNodeId'])
todo=[next(iter(nodes))];seen=set()
while todo:
    n=todo.pop()
    if n in seen: continue
    seen.add(n);todo.extend(graph[n]-seen)
summary={'mdb':model['file'],'sha256':model['sha256'],'source_json':str(source),'source_sha256':hashlib.sha256(source.read_bytes()).hexdigest(),'source_revision':data.get('source'),'scope':data.get('scope'),'counts':{n:len(r) for n,r in tables.items() if r},'matched_distribution_spans':sum(r['end_reference'] is not None for r in dist),'distribution_count':len(dist),'distribution_stored_m':sum(r['stored_length_m'] for r in dist),'distribution_node_distance_m':sum(r['node_distance_m'] for r in dist),'total_stored_m':sum(r['stored_length_m'] for r in rows),'gpx_elevation_min':min(all_elevations),'gpx_elevation_max':max(all_elevations),'gpx_elevation_outside_minus500_to9000':[{'id':p['id'],'name':p['name'],'elevation':p['elevation']} for p in snap['waypoints'] if p.get('elevation') is not None and (p['elevation'] < -500 or p['elevation'] > 9000)],'starting_pole_coordinates':transformer['header'].get('starting_pole_coordinates'),'length_ratios_over2':[r for r in dist if r['ratio']>2],'longest_distribution_spans':sorted(dist,key=lambda r:r['stored_length_m'],reverse=True)[:8],'stored_nonfinite':nonfinite,'orphan_section_references':orphans,'connected_nodes':len(seen),'all_nodes':len(nodes),'is_connected_tree':len(seen)==len(nodes) and len(tables['InstSection'])==len(nodes)-1,'meter_points':tables['InstMeterPoints'],'annual_meter_rows':tables['InstMymMeter'],'load_totals':{q:sum(r.get(f'Phase{i}{q}') or 0 for r in tables['Loads'] for i in [1,2,3]) for q in ['Customers','Kva','Kw','Kvar','Kwh']},'annual_base_load_totals':{q:sum(r.get(f'Phase{i}{q}') or 0 for r in tables['InstMymLoads'] if r['YearNumber']==0 for i in [1,2,3]) for q in ['Customers','Kva','Kw','Kvar','Kwh']},'sag_allowance_percent':snap['configuration'].get('settings',{}).get('engineering',{}).get('sag_allowance_percent')}
(root/'summary.json').write_text(json.dumps(summary,indent=2),encoding='utf-8')
with (root/'section-lengths.csv').open('w',encoding='utf-8',newline='') as f:
    writer=csv.DictWriter(f,fieldnames=list(rows[0]));writer.writeheader();writer.writerows(rows)
for k in ['counts','matched_distribution_spans','distribution_stored_m','distribution_node_distance_m','total_stored_m','gpx_elevation_min','gpx_elevation_max','gpx_elevation_outside_minus500_to9000','length_ratios_over2','longest_distribution_spans','stored_nonfinite','orphan_section_references','is_connected_tree','load_totals','annual_base_load_totals']:
    print(k,json.dumps(summary[k]))
