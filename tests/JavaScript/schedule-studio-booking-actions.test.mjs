import test from 'node:test';
import assert from 'node:assert/strict';
import {bookingActions, createBookingDrawerClient} from '../../resources/themes/mskba_app/js/schedule-studio/booking-actions.js';
const booking = {booking_id:'b1', version:7, status:'requested', actions:{accept:{allowed:true}, reject:{allowed:false,reason:'BOOKING_FORBIDDEN'}}};
const uuid = () => '12345678-1234-4123-8123-123456789abc';
function fixture() {
    const requests = []; let fail = null, result = booking;
    const options = {bookingId:'b1', baseUrl:'https://dev.mskba.ru/account', csrf:'csrf', uuid,
        urls:{status:'/status', actions:{accept:'/accept',cancel:'/cancel'}, conversation:{index:'/dialog',store:'/messages'}},
        fetcher:async (url, opts) => {
            requests.push({url:url.href,opts});
            if (fail === 'network') throw new Error('offline');
            return {ok:!fail,status:fail || 200,json:async()=>fail?{code:'BOOKING_VERSION_CONFLICT',current_state:{private:'not returned'}}:
                url.pathname==='/dialog'?{messages:[]}:url.pathname==='/messages'?{message_id:'m1'}:result};
        }};
    return {options, requests, client:createBookingDrawerClient(options), fail:value=>{fail=value;}, result:value=>{result=value;}};
}
test('manager actions follow server permission and lifecycle, not schedule rights',()=>{
    assert.deepEqual(bookingActions(booking),[]);
    assert.deepEqual(bookingActions(booking,{manager:true}).map(x=>[x.action,x.allowed]),[['accept',true],['reject',false]]);
    const held={...booking,status:'held',actions:{confirm:{allowed:false,reason:'PAYMENT_NOT_CONFIRMED'},cancel:{allowed:true}}};
    assert.equal(bookingActions(held,{manager:true})[0].reason,'Не подтверждена оплата');
    assert.match(bookingActions({...held,status:'confirmed'},{manager:true})[0].warning,/мероприятие/);
    assert.deepEqual(bookingActions({...booking,status:'cancelled'},{manager:true}),[]);
    assert.throws(()=>fixture().client.prepare(held,'cancel',{manager:true}),/причину/);
});
test('prepare is read-only, exact version and idempotency key survive uncertain result',async()=>{
    const f=fixture(), details=await f.client.load();
    assert.throws(()=>f.client.prepare(details,'accept'));
    assert.throws(()=>f.client.prepare(details,'reject',{manager:true}));
    const command=f.client.prepare(details,'accept',{manager:true});
    assert.equal(f.requests.length,1);
    assert(Object.isFrozen(command.body));
    await assert.rejects(f.client.execute({...command}));
    f.fail('network'); await assert.rejects(f.client.execute(command),e=>e.uncertain);
    f.fail(null); await f.client.execute(command);
    assert.equal(f.requests[1].opts.body,'{"version":7}');
    assert.equal(f.requests[1].opts.body,f.requests[2].opts.body);
    assert.equal(f.requests[1].opts.headers['Idempotency-Key'],f.requests[2].opts.headers['Idempotency-Key']);
    assert.equal(f.requests[2].opts.headers['X-CSRF-TOKEN'],'csrf');
});
test('conflict, revoked rights, wrong booking and external URLs fail safely',async()=>{
    const f=fixture(),command=f.client.prepare(booking,'accept',{manager:true});
    f.fail(409); await assert.rejects(f.client.execute(command),e=>e.status===409&&!e.uncertain&&!('current_state' in e));
    f.fail(403); await assert.rejects(f.client.load(),e=>e.status===403);
    f.fail(null); f.result({...booking,booking_id:'b2'});
    await assert.rejects(f.client.load(),/Некорректные данные/);
    await assert.rejects(f.client.execute(command),e=>e.uncertain);
    const unsafe=createBookingDrawerClient({...f.options,urls:{status:'https://other.example/status'}});
    await assert.rejects(unsafe.load(),/Недопустимый адрес/);
});
test('dialog uses dedicated read/write capability and stable client message ID',async()=>{
    const f=fixture();
    await f.client.loadConversation({beforeId:12});
    assert.equal(f.requests[0].url,'https://dev.mskba.ru/dialog?before_id=12');
    assert.throws(()=>f.client.prepareMessage('Вопрос'));
    assert.throws(()=>f.client.prepareMessage(' ',{canWrite:true}));
    const message=f.client.prepareMessage(' Уточните время ',{canWrite:true});
    await f.client.sendMessage(message);
    assert.deepEqual(JSON.parse(f.requests[1].opts.body),{client_id:uuid(),body:'Уточните время'});
    await assert.rejects(f.client.sendMessage({...message}));
});
