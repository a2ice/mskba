import {createApp, h, reactive} from 'vue';
import PersonalNoteWidget from './PersonalNoteWidget.vue';

const selector = '[data-personal-note-mount]';
const mounted = new Map();
const records = new Map();
const requests = new Map();
const pending = new Map();
let uid = 0;
let scheduled = false;
let running = false;
const key = target => target.type + ':' + target.id;
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content;
async function api(path, {method = 'GET', query = {}, body} = {}) {
    const url = new URL('/account/personal-notes/' + path, location.origin);
    for (const [name, value] of Object.entries(query)) url.searchParams.set(name, value);
    const response = await fetch(url, {
        method, credentials: 'same-origin', cache: 'no-store',
        headers: {Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
            ...(body ? {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() || ''} : {})},
        ...(body ? {body: JSON.stringify(body)} : {}),
    });
    if (!response.ok) {
        const error = new Error(response.status === 401 || response.status === 419
            ? 'Войди в аккаунт заново.' : response.status === 403 || response.status === 404
                ? 'Заметка недоступна.' : 'Не удалось выполнить запрос. Попробуй ещё раз.');
        error.status = response.status;
        throw error;
    }
    return response.json();
}
const identity = ({type, id}) => ({type, id});
const adapter = {
    async suggest(q) { return (await api('tags', {query: {q}})).tags; },
    async save(target, payload) {
        const saved = await api('note', {method: 'PUT', body: {...identity(target), ...payload}});
        void refreshFilterOptions();
        return saved;
    },
    async load(target, record) {
        const id = key(target);
        if (!requests.has(id)) {
            const promise = api('note', {query: identity(target)})
                .then(value => Object.assign(record, value, {loaded: true}))
                .catch(error => {
                    if ([401,403,404,419].includes(error.status)) Object.assign(record, {tags: [], comment: null, has_data: false, loaded: false});
                    throw error;
                }).finally(() => requests.delete(id));
            requests.set(id, promise);
        }
        await requests.get(id);
    },
};
let optionsRevision = 0;
async function refreshFilterOptions() {
    if (!document.querySelector('[data-personal-tag-options]')) return;
    const revision = ++optionsRevision;
    try {
        const {tags} = await api('tag-options');
        if (revision !== optionsRevision) return;
        for (const root of document.querySelectorAll('[data-personal-tag-options]')) {
            const selected = new Set([...root.querySelectorAll('input:checked')].map(input => input.value));
            const rows = tags.map(tag => {
                const label = document.createElement('label');
                label.className = 'check-label';
                const input = document.createElement('input');
                input.type = 'checkbox'; input.name = 'personal_tag_ids[]'; input.value = String(tag.id);
                input.checked = selected.has(input.value);
                const name = document.createElement('span'); name.textContent = tag.name;
                label.append(input, name); return label;
            });
            if (rows.length === 0) {
                const empty = document.createElement('span'); empty.className = 'muted';
                empty.textContent = 'У тебя пока нет тегов.'; rows.push(empty);
            }
            root.replaceChildren(...rows);
        }
    } catch { /* Saved record remains successful; dictionary refresh can be retried by navigation. */ }
}
function enqueue(target) {
    pending.set(key(target), target);
    if (!scheduled && !running) {
        scheduled = true;
        queueMicrotask(flush);
    }
}
async function flush() {
    scheduled = false;
    if (running) return;
    running = true;
    try {
        while (pending.size) {
            const batch = [...pending.entries()].slice(0,100);
            batch.forEach(([id]) => pending.delete(id));
            try {
                const data = await api('statuses', {method: 'POST', body: {targets: batch.map(([, target]) => identity(target))}});
                const marked = new Set(data.marked.map(key));
                for (const [id] of batch) {
                    const record = records.get(id);
                    if (record && !record.loaded) record.has_data = marked.has(id);
                }
            } catch { /* On-demand reads remain usable when the indicator request fails. */ }
        }
    } finally { running = false; }
}
function mount(root) {
    if (mounted.has(root)) return;
    const target = {type: root.dataset.noteType, id: Number(root.dataset.noteId), title: root.dataset.noteTitle || ''};
    if (!target.type || !Number.isSafeInteger(target.id) || target.id < 1) return;
    const id = key(target);
    let record = records.get(id);
    if (!record) {
        record = reactive({tags: [], comment: null, has_data: false, loaded: false});
        records.set(id, record);
    }
    const mode = root.dataset.noteMode || 'card';
    const app = createApp({setup: () => () => h(PersonalNoteWidget, {
        uid: 'personal-note-' + root.dataset.noteUid, mode, target, record, adapter,
        onSaved: value => Object.assign(record, value, {loaded: true}),
    })});
    root.dataset.noteUid = String(++uid);
    mounted.set(root, {app, id});
    app.mount(root);
    if (mode === 'card' && !record.loaded) enqueue(target);
}
function visit(root) {
    if (root.nodeType !== 1) return;
    if (root.matches(selector)) mount(root);
    root.querySelectorAll(selector).forEach(mount);
}
export function initPersonalNotes() {
    document.querySelectorAll(selector).forEach(mount);
    new MutationObserver(changes => {
        for (const change of changes) for (const node of change.addedNodes) visit(node);
        for (const [root, {app, id}] of mounted) {
            if (root.isConnected) continue;
            app.unmount(); mounted.delete(root);
            if (![...mounted.values()].some(entry => entry.id === id)) records.delete(id);
        }
    }).observe(document.body, {childList: true, subtree: true});
}
