import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { webcrypto } from 'node:crypto';

test('contextual action retains request identity on retry and rejects foreign redirects', async () => {
    const source = await readFile(new URL('../../resources/themes/mskba_app/js/contextual-action.js', import.meta.url), 'utf8');
    const requests = [], redirects = [];
    globalThis.document = {querySelectorAll: () => [], querySelector: () => ({content: 'csrf'})};
    globalThis.location = {href: 'https://mskba.test/events/1', origin: 'https://mskba.test', assign: url => redirects.push(url)};
    if (!globalThis.crypto) globalThis.crypto = webcrypto;
    let reply = null;
    globalThis.fetch = async (target, options) => {
        requests.push({target: target.href, payload: JSON.parse(options.body), options});
        if (!reply) throw new Error('network');
        return {ok: true, json: async () => reply};
    };
    const {stageContextualAction} = await import('data:text/javascript;base64,' + Buffer.from(source).toString('base64'));
    const pane = {dataset: {contextualActionUrl: '/events/1/contextual-action'}};
    const payload = {kind: 'event_question', body: 'Вопрос'};
    await assert.rejects(stageContextualAction(pane, payload), /network/);
    reply = {url: 'https://other.test/contextual-action/1'};
    await assert.rejects(stageContextualAction(pane, payload), /Некорректный адрес/);
    reply = {url: '/contextual-action/abc'};
    await stageContextualAction(pane, payload);
    assert.equal(requests[0].payload.client_request_id, requests[1].payload.client_request_id);
    assert.equal(requests[1].payload.client_request_id, requests[2].payload.client_request_id);
    assert.equal(requests[2].options.credentials, 'same-origin');
    assert.deepEqual(redirects, ['https://mskba.test/contextual-action/abc']);
    await stageContextualAction(pane, {...payload, body: 'Другой вопрос'});
    assert.notEqual(requests[2].payload.client_request_id, requests[3].payload.client_request_id);
    await assert.rejects(stageContextualAction({dataset: {contextualActionUrl: 'https://other.test/action'}}, payload), /Недоступный адрес/);
    assert.equal(requests.length, 4);
});
