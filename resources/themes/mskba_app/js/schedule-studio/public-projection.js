import { clockMinutes, scheduleDates } from './calendar.js';

const statuses = new Set(['available', 'booked', 'requestable', 'unknown', 'unavailable']);
const finiteInteger = value => Number.isSafeInteger(value) && value >= 0;
const text = value => typeof value === 'string' ? value : '';
const count = value => finiteInteger(value) ? value : null;

// Only the existing public event contract is exposed to the grid. Private event
// summaries, renter identity, internal notes and booking URLs are not copied.
function publicEvent(event) {
    if (event?.public !== true) return null;
    return {
        title: text(event.title), description: text(event.description), type: text(event.type),
        status: text(event.status), url: text(event.url),
        confirmedCount: count(event.confirmed_count), maxParticipants: count(event.max_participants),
        canJoin: event.participation?.can_join === true,
        canTentative: event.participation?.can_tentative === true,
        participationState: text(event.participation?.state),
    };
}

export function projectPublicDay(payload, expectedDate, expectedCourtId, expectedScope = null, expectedTimezone = null) {
    if (payload?.date !== expectedDate || String(payload.venue_court_id) !== String(expectedCourtId)
        || (expectedScope !== null && payload.scope !== expectedScope)
        || (expectedTimezone !== null && payload.timezone !== expectedTimezone)
        || !Number.isInteger(payload.step_minutes) || payload.step_minutes < 1
        || 1440 % payload.step_minutes !== 0 || !Array.isArray(payload.slots)) {
        throw new Error('Invalid public schedule response');
    }
    const step = payload.step_minutes;
    const stale = payload.stale === true || ['failed', 'updating'].includes(payload.refresh_state);
    const slots = new Map();
    for (const raw of payload.slots) {
        const start = clockMinutes(raw.starts_at);
        const end = raw.ends_at === '00:00' && start > 0 ? 1440 : clockMinutes(raw.ends_at);
        if (start % step !== 0 || end - start !== step || slots.has(start)) throw new Error('Invalid slot geometry');
        const status = statuses.has(raw.status) ? raw.status : 'unknown';
        const cellStale = payload.freshness_mode==='interval' ? raw.stale!==false : stale;
        const event = status === 'booked' ? publicEvent(raw.booking_group?.event) : null;
        const key = status === 'booked' ? text(raw.booking_group?.key) : '';
        const price = finiteInteger(raw.price_minor) ? raw.price_minor : null;
        slots.set(start, {
            date: expectedDate, start, end, status, stale:cellStale, priceMinor: price,
            selectable: !cellStale && raw.selectable === true && (['available', 'requestable'].includes(status)
                || (payload.price_preview_enabled === true && status === 'unknown' && price !== null)),
            inquiryAllowed: raw.inquiry_allowed === true && ['available','requestable','unknown'].includes(raw.status),
            externalClaimAllowed: status === 'booked' && !cellStale && raw.external_claim_allowed === true,
            groupKey: key ? expectedDate + ':' + key : null, event,
        });
    }
    return {
        date: expectedDate, courtId: expectedCourtId, scope: payload.scope ?? 'whole', courtName: text(payload.venue_court_name),
        step, minimum: count(payload.minimum_minutes), maximum: count(payload.maximum_minutes),
        bookingEnabled: payload.booking_enabled === true, pricePreviewEnabled: payload.price_preview_enabled === true,
        stale, refreshState: text(payload.refresh_state), slots,
    };
}
export function cellCategory(slot) {
    if (!slot) return 'unknown';
    if (slot.status === 'booked') return 'busy';
    if (slot.stale) return 'unknown';
    return slot.status === 'available' ? 'free' : slot.status === 'requestable' ? 'request'
        : slot.status === 'unavailable' ? 'closed' : 'unknown';
}
export const isJoinable = slot => slot?.status === 'booked' && slot.event?.canJoin === true;
export function matchesVisibility(slot, filter) {
    return filter === 'all' || (filter === 'clarify' ? slot?.inquiryAllowed === true : filter === 'join' ? isJoinable(slot) : cellCategory(slot) === filter);
}
export function cellAt(day, row) {
    // Different steps/missing coverage must never be shown as free.
    if (!day || day.step !== row.end - row.start) return null;
    return day.slots.get(row.start) || null;
}

// Page-local display cache. Authoritative selection/quote reads stay uncached.
const calendarCache=new Map();
export function invalidateCalendarCache(){calendarCache.clear();}
if(typeof document!=='undefined')document.addEventListener('mskba:venue-schedule-replaced',invalidateCalendarCache);
if(typeof window!=='undefined'){window.addEventListener('pagehide',invalidateCalendarCache);window.addEventListener('mskba:auth:success',invalidateCalendarCache);}
function calendarKey({dayUrl,courtId,scope='whole',pricePreviewOnly=false,timezone=null,date,baseUrl=globalThis.location?.href}){
    const endpoint=new URL(dayUrl,baseUrl);
    if(endpoint.origin!==new URL(baseUrl).origin||!['http:','https:'].includes(endpoint.protocol))throw new Error('Invalid schedule endpoint');
    return JSON.stringify([endpoint.href,String(courtId),scope??'whole',pricePreviewOnly,timezone,date]);
}
function rememberCalendarEntry(cache,key,raw,started,now){
    const ttl=Number.isFinite(raw.display_cache_seconds)?Math.max(0,Math.min(300,raw.display_cache_seconds)):0;
    if(started+ttl*1000<=now())return;
    cache.delete(key);cache.set(key,{raw,expires:started+ttl*1000});
    let count=[...cache.values()].reduce((sum,value)=>sum+value.raw.slots.length,0);
    while(cache.size>93||count>20000){
        const oldest=cache.keys().next().value;
        count-=cache.get(oldest).raw.slots.length;cache.delete(oldest);
    }
}
export function readCachedCalendarDay(options,{cache=calendarCache,now=Date.now}={}){
    const key=calendarKey(options),entry=cache.get(key);
    if(!entry||entry.expires<=now()){cache.delete(key);return null;}
    return entry.raw;
}
// Seed the same public display cache from the initial single-day response.
// Never store private booking details, owner links, notes, or a quote.
export function rememberPublicCalendarDay(options,raw,{cache=calendarCache,now=Date.now,started=now(),privateClaims=false}={}){
    // Only the calling dialog may opt in to an isolated in-memory private cache.
    if(privateClaims&&cache===calendarCache)throw new Error('Private calendar cache must be isolated');
    projectPublicDay(raw,options.date,options.courtId,options.scope??'whole',options.timezone??null);
    const copy=(obj,keys)=>Object.fromEntries(keys.filter(k=>Object.hasOwn(obj,k)).map(k=>[k,obj[k]]));
    const safe=copy(raw,['date','venue_court_id','scope','venue_court_name','timezone','step_minutes','minimum_minutes','maximum_minutes','booking_enabled','price_preview_enabled','occupancy_requires_confirmation','occupancy_evidence_required','last_updated_at','refresh_interval_seconds','display_cache_seconds','refresh_state','refresh_message','stale','freshness_mode']);
    safe.slots=raw.slots.map(slot=>{
        const item=copy(slot,['starts_at','ends_at','status','selectable','future','stale','inquiry_allowed','external_claim_allowed','price_minor',...(privateClaims?['owned_rental_allowed']:[])]);
        const group=slot.booking_group,event=group?.event;
        item.booking_group=group?{key:group.key,event:event?.public===true?{...copy(event,['public','title','description','type','status','url','confirmed_count','max_participants']),participation:copy(event.participation??{},['can_join','can_tentative','state'])}:null}:null;
        return item;
    });
    if(privateClaims){
        safe.display_cache_seconds=Math.min(60,safe.display_cache_seconds??0);
        safe.external_claims=(Array.isArray(raw.external_claims)?raw.external_claims:[]).map(claim=>copy(claim,['starts_at','ends_at','status','label','mine','conversation_url']));
    }
    rememberCalendarEntry(cache,calendarKey(options),safe,started,now);
}
export async function loadCalendarDays({dayUrl,courtId,dateRange,excludeDates=[],signal,pricePreviewOnly=false,scope=null,timezone=null,fetcher=globalThis.fetch,baseUrl=globalThis.location?.href,cache=calendarCache,now=Date.now,onDay,privateClaims=false,privateCache=null,priorityDate=null}){
    const dates=scheduleDates(dateRange,31).filter(date=>!excludeDates.includes(date));
    const endpoint=new URL(dayUrl,baseUrl),origin=new URL(baseUrl).origin;
    if(endpoint.origin!==origin||!['http:','https:'].includes(endpoint.protocol))throw new Error('Invalid schedule endpoint');
    const key=date=>JSON.stringify([endpoint.href,String(courtId),scope??'whole',pricePreviewOnly,timezone,date]);
    const displayCache=privateClaims?privateCache:cache;
    const days=new Map(),errors=new Map(),missing=[];
    // Cap actual cached slot volume as well as days (5-minute courts have
    // six times more slots than 30-minute courts). Drop expired entries.
    for(const [key,entry] of displayCache??[])if(entry.expires<=now())displayCache.delete(key);
    const assertActive=()=>{if(signal?.aborted)throw signal.reason??new Error('Cancelled');};
    const accept=(date,raw)=>{
        projectPublicDay(raw,date,courtId,scope,timezone);
        const {external_claims,...publicRaw}=raw;
        const data=privateClaims?raw:{...publicRaw,slots:publicRaw.slots.map(({owned_rental_allowed,...slot})=>slot)};
        onDay?.(date,data);days.set(date,data);
    };
    assertActive();
    for(const date of dates){
        if(!displayCache){missing.push(date);continue;}
        const hit=displayCache.get(key(date));
        if(hit&&hit.expires>now()){accept(date,hit.raw);}
        else{displayCache.delete(key(date));missing.push(date);}
    }
    const chunks=[];
    for(const date of missing){
        const last=chunks.at(-1),previous=last?.at(-1);
        if(last&&last.length<9&&Date.parse(date+'T00:00:00Z')-Date.parse(previous+'T00:00:00Z')===86400000)last.push(date);
        else chunks.push([date]);
    }
    if(priorityDate){
        // The columns to the right of the active date are initially visible.
        // Fetch them before distant dates at the start of the month.
        const rank=chunk=>chunk[0]>=priorityDate?Date.parse(chunk[0])-Date.parse(priorityDate):86400000*366+Date.parse(priorityDate)-Date.parse(chunk.at(-1));
        chunks.sort((a,b)=>rank(a)-rank(b));
    }
    let next=0;
    async function worker(){
        while(next<chunks.length){
            assertActive();
            const chunk=chunks[next++],url=new URL(endpoint),started=now();
            url.searchParams.set('date',chunk[0]);url.searchParams.set('calendar_until',chunk.at(-1));
            url.searchParams.set('venue_court_id',String(courtId));
            if(pricePreviewOnly)url.searchParams.set('price_preview_only','1');
            if(privateClaims)url.searchParams.set('claim_details','1');
            if(scope!==null)url.searchParams.set('scope',scope);
            try{
                const response=await fetcher(url,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},signal});
                if(!response.ok)throw new Error('HTTP '+response.status);
                const payload=await response.json();assertActive();
                if(String(payload.venue_court_id)!==String(courtId)||payload.scope!==(scope??'whole')||!Array.isArray(payload.days))throw new Error('Invalid calendar response');
                const byDate=new Map(payload.days.map(raw=>[raw.date,raw]));
                for(const date of chunk){
                    try{
                        const raw=byDate.get(date);accept(date,raw);
                        if(displayCache)rememberPublicCalendarDay({dayUrl,courtId,date,scope:scope??'whole',timezone,pricePreviewOnly,baseUrl},raw,{cache:displayCache,started,now,privateClaims});
                    }catch{errors.set(date,'Не удалось загрузить расписание');}
                }
            }catch(error){
                assertActive();
                for(const date of chunk)if(!days.has(date))errors.set(date,'Не удалось загрузить расписание');
            }
        }
    }
    await Promise.all([worker(),worker()]);
    return {days,errors};
}
export async function loadPublicDays(options){
    const result=await loadCalendarDays(options);
    return {days:new Map([...result.days].map(([date,raw])=>[date,projectPublicDay(raw,date,options.courtId,options.scope??null,options.timezone??null)])),errors:result.errors};
}
