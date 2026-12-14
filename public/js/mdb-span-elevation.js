// Review thresholds request source checking; they never rewrite elevations or conductor lengths.
const effectiveElevationPoint=p=>p?.correction && p.correction_approved_by && p.correction_approved_at && p.correction.reason ? {...p,...p.correction} : p;
export function modelStartingElevation(registered,firstEnd,limits={}) {
    if(!registered || !firstEnd)return registered;
    const value=registered.elevation,verifiedZero=Number(value)===0 && value!==null && value!==undefined
        && registered.elevation_correction?.approved_by && registered.elevation_correction?.approved_at;
    if(verifiedZero || (value!==null && value!==undefined && (value==='' || !Number.isFinite(Number(value)) || Number(value)!==0)))return registered;
    const end=effectiveElevationPoint(firstEnd),z=end.elevation;
    if(z===null || z===undefined || z==='' || !Number.isFinite(Number(z)) || z<(limits.minElevation ?? -500) || z>(limits.maxElevation ?? 9000))return registered;
    return {...registered,elevation:Number(z),elevation_assumption:{method:'first_e_level_first_span_v1',original_start_elevation_m:value ?? null,
        assumed_elevation_m:Number(z),source_waypoint_id:end.id ?? null,source_waypoint_name:end.name ?? null}};
}
export function reviewElevationRoute(route, limits = {}) {
    const {minElevation=-500,maxElevation=9000,minVerticalChange=3,maxLengthRatio=2}=limits;
    const method=limits.lengthMethod ?? 'elevation',horizontalOnly=method==='horizontal';
    route=route.map(effectiveElevationPoint);
    const numeric=v=>v!==null && v!==undefined && v!=='' && Number.isFinite(Number(v));
    let horizontal=0,calculated=0,complete=route.length>=2;const messages=[];
    route.forEach((point,index)=>{
        const z=point.elevation;
        if(z!==null && z!==undefined && (!numeric(z) || z<minElevation || z>maxElevation)) messages.push(`Elevation ${z} m is outside the survey review range (${minElevation} to ${maxElevation} m).`);
        if(!index)return;
        const previous=route[index-1],old=previous.elevation;
        if(![point.latitude,point.longitude,previous.latitude,previous.longitude].every(numeric)){complete=false;return;}
        const rad=n=>Number(n)*Math.PI/180,lat1=rad(previous.latitude),lat2=rad(point.latitude);
        const a=Math.sin((lat2-lat1)/2)**2+Math.cos(lat1)*Math.cos(lat2)*Math.sin(rad(point.longitude-previous.longitude)/2)**2;
        const distance=6371008.8*2*Math.asin(Math.sqrt(Math.min(1,Math.max(0,a))));horizontal+=distance;
        if(horizontalOnly)calculated+=distance;
        if(!numeric(z) || !numeric(old)){if(!horizontalOnly)complete=false;return;}
        const change=Math.abs(z-old),length=Math.hypot(distance,change);if(!horizontalOnly)calculated+=length;
        if(change>=minVerticalChange && length>maxLengthRatio*distance) messages.push(horizontalOnly
            ? `Recorded elevation changes from ${Number(old).toFixed(2)} m to ${Number(z).toFixed(2)} m over approximately ${distance.toFixed(2)} m horizontally. Elevation is excluded from the configured horizontal length.`
            : `Elevation changes from ${Number(old).toFixed(2)} m to ${Number(z).toFixed(2)} m over approximately ${distance.toFixed(2)} m horizontally, producing ${length.toFixed(2)} m of conductor. Check the elevation source/units; a KMZ altitude of zero may be unrecorded.`);
    });
    return {messages:[...new Set(messages)],horizontal_m:horizontal,calculated_m:complete ? calculated : null,length_method:method,blocking:!horizontalOnly};
}

export function entrySpanReview(transformer, points, draft, rowId, matches, registered, limits, savedReviews = []) {
    if(!transformer || !draft)return null;
    const rows=(transformer.rows || []).filter(row=>row.id!==rowId);
    rows.push(draft);
    const pair=rows.filter(row=>Number(row.pair_number)===Number(draft.pair_number));
    const starts=pair.filter(row=>row.designation==='S'),ends=pair.filter(row=>row.designation==='E');
    if(starts.length!==1 || ends.length!==1)return null;
    const first=Math.min(...rows.map(row=>Number(row.pair_number)));
    const endMatches=matches(ends[0],points),startMatches=matches(starts[0],points);
    const end=endMatches.length===1 ? endMatches[0] : null;
    const start=Number(draft.pair_number)===first ? (modelStartingElevation(registered,end,limits) || end) : (startMatches.length===1 ? startMatches[0] : null);
    if(!start || !end)return null;
    const saved=savedReviews.find(span=>span.transformer_id===transformer.id && Number(span.pair_number)===Number(draft.pair_number));
    return {...reviewElevationRoute([start,...(saved?.geometry || []),end],limits),start_reference:starts[0].waypoint_reference,end_reference:ends[0].waypoint_reference,
        start_elevation_m:effectiveElevationPoint(start).elevation ?? null,end_elevation_m:effectiveElevationPoint(end).elevation ?? null,elevation_assumption:start.elevation_assumption ?? null};
}
