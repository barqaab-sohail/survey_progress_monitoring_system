import csv, json, math
from pathlib import Path
root=Path(__file__).parent
paths=sorted(Path('C:/Users/sohai/Downloads').glob('*1190117021*949*.json'))
summary=[]
for path in paths:
    data=json.loads(path.read_text(encoding='utf-8-sig'))
    snapshot=data['snapshot']
    points={str(w['id']):w for w in snapshot['waypoints']}
    record={'source_json':str(path),'revision':data.get('source'),'scope':data.get('scope'),'length_assumptions':snapshot['configuration'].get('settings',{}).get('engineering',{}),'spans':[]}
    for transformer in snapshot['transformers']:
        for s in transformer['sections']:
            start=points.get(str(s['start_waypoint_id']),{}); end=points.get(str(s['end_waypoint_id']),{})
            record['spans'].append({'id':s['id'],'start_reference':s['start_reference'],'end_reference':s['end_reference'],'start_elevation_m':start.get('elevation'),'end_elevation_m':end.get('elevation'),'vertical_difference_m':abs((start.get('elevation') or 0)-(end.get('elevation') or 0)),'measured_length_m':s.get('measured_length_m'),'geometry_points':len(s.get('geometry') or [])})
    summary.append(record)
    print(path.name,'scope',data.get('scope'),'bad_span_examples',[s for s in record['spans'] if str(s['end_reference']) in ['417','287','257','233','254']])
(root/'source-diagnostics.json').write_text(json.dumps(summary,indent=2),encoding='utf-8')
data=json.loads((root/'generated.json').read_text(encoding='utf-8-sig'))
tables={t['name']:t['rows'] for t in data['tables']}
nodes={r['NodeId']:r for r in tables['Node']}
rows=[]
for section in tables['InstSection']:
    a,b=nodes[section['FromNodeId']],nodes[section['ToNodeId']]
    horizontal=math.hypot(a['X']-b['X'],a['Y']-b['Y'])
    stored=section['SectionLength_MUL']
    rows.append({'SectionId':section['SectionId'],'FromNodeId':section['FromNodeId'],'ToNodeId':section['ToNodeId'],'Description':section['Description'],'stored_length_m':stored,'horizontal_distance_m':horizontal,'length_ratio':stored/horizontal if horizontal else None})
with (root/'section-lengths.csv').open('w',newline='',encoding='utf-8') as f:
    writer=csv.DictWriter(f,fieldnames=list(rows[0]));writer.writeheader();writer.writerows(rows)
print('Distribution horizontal metres',sum(r['horizontal_distance_m'] for r in rows if r['Description']=='Secondary Distribution'))
