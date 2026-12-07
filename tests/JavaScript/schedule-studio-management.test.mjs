import test from 'node:test';
import assert from 'node:assert/strict';
import {projectManagement,planManagementSelection} from '../../resources/themes/mskba_app/js/schedule-studio/management-projection.js';
import {scheduleDates,scheduleRows} from '../../resources/themes/mskba_app/js/schedule-studio/calendar.js';
const expected={venueId:1,courtId:2,from:'2026-12-07',to:'2026-12-20'};
const raw=()=>({venue_id:1,court_id:2,from:expected.from,to:expected.to,step:30,
    version:'a'.repeat(64),currency:'RUB',currency_exponent:2,timezone:'Europe/Moscow',permissions:{hours:true,prices:true},
    days:scheduleDates(expected,31).map(date=>({date,slots:scheduleRows(30).map(row=>({...row,status:'available',hours_open:true,hours_level:'venue',hours_source:'configured',
        protected:date===expected.from&&row.start===600,protection:'booking',
        tariffs:{whole:{minor:350000,level:'venue',source:'configured',rule:'venue_base'},
            half:{minor:190000,level:'court',source:'manual',rule:'manual_date'}}}))}))});
test('management projection preserves independent sources and supports more than nine days',()=>{
    const model=projectManagement(raw(),expected);assert.equal(model.dates.length,14);
    const slot=model.days.get(expected.from).slots.get(600);
    assert.equal(slot.tariffs.whole.level,'venue');assert.equal(slot.tariffs.half.source,'manual');assert(slot.protected);assert(slot.courtContext);
});
test('date, court, geometry and permissions validated before rendering',()=>{
    assert.throws(()=>projectManagement(raw(),{...expected,courtId:3}));
    const broken=raw();broken.days[0].slots.pop();assert.throws(()=>projectManagement(broken,expected));
    const masked=raw();masked.permissions.prices=false;const slot=projectManagement(masked,expected).days.get(expected.from).slots.get(600);
    assert.equal(slot.priceMinor,null);assert.deepEqual(slot.tariffs,{});
});
test('mass selection calculates selected, protected and eligible within exact range',()=>{
    const model=projectManagement(raw(),expected);
    const selection={day:'2026-12-07',fromDay:'2026-12-07',toDay:'2026-12-07',start:600,end:660};
    const plan=planManagementSelection(model,{from:'09:00',to:'22:00'},selection,'workday','period');
    assert.equal(plan.selected.length,20);assert.equal(plan.eligible.length,19);assert.equal(plan.protected.length,1);
    assert.equal(planManagementSelection(model,{from:'09:00',to:'22:00'},selection,'column','week').selected.length,26);
});

test('occupancy planning respects independent permission, booking protection and actual hours',()=>{
    const payload=raw();payload.permissions.occupancy=true;
    const slots=payload.days[0].slots;
    for(const slot of slots){slot.occupancy_editable=!slot.protected;slot.occupancy_free_allowed=true;}
    slots[21].occupancy_free_allowed=false;
    slots[22].occupancy_status='unknown';slots[22].occupancy_source='manual';slots[22].occupancy_observed_at='2026-12-07T08:00:00Z';
    const selection={day:expected.from,fromDay:expected.from,toDay:expected.from,start:600,end:690};
    const plan=(model,operation)=>planManagementSelection(model,{from:'09:00',to:'22:00'},selection,'slot','week','occupancy',operation);
    const model=projectManagement(payload,expected);
    assert.deepEqual(plan(model,'available').eligible.map(s=>s.start),[660]);
    assert.deepEqual(plan(model,'unknown').eligible.map(s=>s.start),[630,660]);
    assert.equal(model.days.get(expected.from).slots.get(660).occupancySource,'manual');
    payload.permissions.occupancy=false;
    assert.equal(plan(projectManagement(payload,expected),'unknown').eligible.length,0);
});
