// Only the live 3D scene owns a visit. Preview, disposal and pagehide are not exits.
export function createCourtVisit(root, court, send = post) {
    let queue = Promise.resolve(), current = null;
    function write(payload) {
        const session = current;
        if (!session) return Promise.resolve();
        const result = queue.then(async () => {
            if (payload.op !== 'enter' && !session.id) throw Error('Missing court visit');
            const state = await send(court, {...payload, visit: session.id});
            session.id = state.visit;
            if (session === current) root.dispatchEvent(new CustomEvent('court:state', {detail: state}));
            return state;
        });
        queue = result.catch(error => root.dispatchEvent(new CustomEvent('court:error', {detail: error})));
        return result;
    }
    function enter(via) {
        if (current) return queue;
        current = {};
        return write({op:'enter', via});
    }
    function exit(via) {
        const done = write({op:'exit', via});
        current = null;
        return done;
    }
    function action(op, eventId) {
        return write({op, event_id:eventId ?? undefined});
    }
    return {enter, exit, action, detach(){current=null;}, get id(){return current?.id;}, flush:()=>queue};
}

async function post(court, payload) {
    const response = await fetch('/court-games/'+Number(court)+'/visits', {
        method:'POST', credentials:'same-origin', keepalive:true,
        headers:{'Content-Type':'application/json', Accept:'application/json',
            'X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]')?.content || ''},
        body: JSON.stringify(payload),
    });
    if (!response.ok) throw Error('Court visit HTTP '+response.status);
    return response.json();
}
