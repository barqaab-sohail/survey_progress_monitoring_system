import json, math
from pathlib import Path
from collections import Counter
root = Path(__file__).parent
def load(p):
    return json.loads(p.read_text(encoding='utf-8-sig'))
reports = {n: load(root / f'{n}.json') for n in ('generated','approved')}
for name, report in reports.items():
    tables = {t['name']: t for t in report['tables']}
    print('\nFILE', name, report['sha256'])
    print('COUNTS', {n:t['count'] for n,t in tables.items() if t['count']})
    for tn in ['InstMeterPoints','InstMymMeter']:
        print(tn, json.dumps(tables[tn]['rows'],ensure_ascii=False))
    for tn in ['Loads','InstMymLoads']:
        rows=tables[tn]['rows']
        stats={f:{'sum':sum(r.get(f) or 0 for r in rows), 'null':sum(r.get(f) is None for r in rows),'positive':sum((r.get(f) or 0)>0 for r in rows)} for f in rows[0] if f.startswith('Phase')}
        print(tn, json.dumps(stats))
    for tn in ['InstSection','InstPrimaryTransformers','InstFeeders','SAI_Control']:
        rows=tables[tn]['rows']
        stats={f:dict(Counter(json.dumps(r.get(f)) for r in rows)) for f in rows[0] if f not in ['SectionId','FromNodeId','ToNodeId','FeederId','UniqueDeviceId','Description'] and (tn!='InstSection' or any(s in f.lower() for s in ['load','dist','phase','voltage','kva','length','conductor']))}
        print(tn,json.dumps(stats))
    bad=[]
    for tn,t in tables.items():
        for i,row in enumerate(t['rows']):
            for field,v in row.items():
                if isinstance(v,float) and not math.isfinite(v): bad.append([tn,i,field,str(v)])
                if isinstance(v,str) and v.strip().lower() in ['nan','-nan','-nan(ind)','inf','infinity']: bad.append([tn,i,field,v])
    print('STORED_NONFINITE',bad)
    nodes={r['NodeId']:r for r in tables['Node']['rows']}
    print('LONGEST_SECTIONS')
    for r in sorted(tables['InstSection']['rows'],key=lambda r:r.get('SectionLength_MUL') or 0,reverse=True)[:10]:
        a,b=nodes.get(r['FromNodeId'],{}),nodes.get(r['ToNodeId'],{})
        horizontal=math.hypot((a.get('X') or 0)-(b.get('X') or 0),(a.get('Y') or 0)-(b.get('Y') or 0))
        print(json.dumps({k:r.get(k) for k in ['SectionId','FromNodeId','ToNodeId','SectionLength_MUL','Description','PhaseConductorId']}|{'node_distance_m':horizontal,'from_xy':[a.get('X'),a.get('Y')],'to_xy':[b.get('X'),b.get('Y')]}))
    print('YEAR0_TOTALS', {f:sum(r.get(f) or 0 for r in tables['InstMymLoads']['rows'] if r.get('YearNumber')==0) for f in ['Phase1Kva','Phase2Kva','Phase3Kva','Phase1Kw','Phase2Kw','Phase3Kw']})
    print('SECTION_LENGTH_TOTAL_M',sum(r.get('SectionLength_MUL') or 0 for r in tables['InstSection']['rows']))
    print('MISSING_PHASE_DEMAND',[(r['SectionId'],p,r.get('Phase'+str(i)+q)) for r in tables['Loads']['rows'] for i,p in enumerate('RYB',1) for q in ['Kva','Kw','Kvar','Customers'] if p not in next(s['SectionPhases'] for s in tables['InstSection']['rows'] if s['SectionId']==r['SectionId']) and (r.get('Phase'+str(i)+q) or 0)>0])
    sids={r['SectionId'] for r in tables['InstSection']['rows']}
    mids={r['SectionId'] for r in tables['InstMeterPoints']['rows']}
    for tn in ['Loads','InstMymLoads','InstMeterPoints','InstMymMeter','InstMeterDmd']:
        allowed=mids if tn in ['InstMymMeter','InstMeterDmd'] else sids
        print('ORPHANS',tn,sorted({r['SectionId'] for r in tables[tn]['rows']}-allowed))
oldroot=root.parent.parent/'tmp'/'synergi-nan-9c20607f'
for n,oldn in [('generated','generated'),('approved','accepted')]:
    p=oldroot/f'{oldn}.json'
    if p.exists():
        old=load(p)
        print('PRIOR_REVIEW',n,old.get('sha256'), 'same_hash',old.get('sha256')==reports[n]['sha256'])
