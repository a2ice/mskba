<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import PersonalNoteEditor from './PersonalNoteEditor.vue';
import './personal-notes.css';

const props = defineProps({
    uid: { type: String, required: true },
    target: { type: Object, required: true },
    record: { type: Object, required: true },
    adapter: { type: Object, required: true },
    mode: { type: String, default: 'card' },
});
const emit = defineEmits(['saved']);
const trigger = ref(null);
const popover = ref(null);
const editButton = ref(null);
const dialog = ref(null);
const open = ref(false);
const loading = ref(false);
const loadError = ref('');
const dialogReady = ref(false);
async function loadRecord() {
    if (!props.adapter.load || loading.value) return;
    loading.value = true;
    loadError.value = '';
    try { await props.adapter.load(props.target, props.record); }
    catch (error) { loadError.value = error?.message || 'Не удалось загрузить заметку.'; }
    finally { loading.value = false; await nextTick(); place(); }
}
const position = ref({ left: '8px', top: '8px', visibility: 'hidden' });

function place() {
    if (!open.value || !trigger.value || !popover.value) return;
    const rect = trigger.value.getBoundingClientRect();
    const box = popover.value.getBoundingClientRect();
    const width = window.innerWidth;
    const height = window.innerHeight;
    if (rect.bottom < 0 || rect.top > height) {
        closePopover(false);
        return;
    }
    const below = height - rect.bottom;
    const above = rect.top;
    const preferred = below >= box.height + 8 || below >= above ? rect.bottom + 8 : rect.top - box.height - 8;
    position.value = {
        left: Math.max(8, Math.min(width - box.width - 8, rect.right - box.width)) + 'px',
        top: Math.max(8, Math.min(height - box.height - 8, preferred)) + 'px',
        visibility: 'visible',
    };
}
async function togglePopover() {
    if (open.value) {
        closePopover();
        return;
    }
    position.value = { left: '8px', top: '8px', visibility: 'hidden' };
    open.value = true;
    await nextTick();
    place();
    await loadRecord();
    if (!open.value) return;
    await nextTick();
    place();
    editButton.value?.focus({ preventScroll: true });
}
function closePopover(returnFocus = true) {
    open.value = false;
    if (returnFocus) trigger.value?.focus({ preventScroll: true });
}
function outside(event) {
    if (open.value && !trigger.value?.contains(event.target) && !popover.value?.contains(event.target)) closePopover(false);
}
function escape(event) {
    if (open.value && event.key === 'Escape') {
        event.preventDefault();
        closePopover();
    }
}
async function edit() {
    if (loading.value || loadError.value || props.record.loaded === false) return;
    closePopover(false);
    dialogReady.value = true;
    await nextTick();
    dialog.value?.showModal();
}
function saved(record) {
    emit('saved', record);
    if (dialog.value?.open) dialog.value.close();
}
onMounted(() => {
    if (props.mode !== 'card') { void loadRecord(); return; }
    document.addEventListener('pointerdown', outside);
    document.addEventListener('focusin', outside);
    document.addEventListener('keydown', escape);
    window.addEventListener('scroll', place, { capture: true, passive: true });
    window.addEventListener('resize', place);
});
onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', outside);
    document.removeEventListener('focusin', outside);
    document.removeEventListener('keydown', escape);
    window.removeEventListener('scroll', place, true);
    window.removeEventListener('resize', place);
});
</script>

<template>
    <template v-if="mode === 'card'">
        <button ref="trigger" type="button" class="venue-catalog-card-icons__item personal-note-trigger"
            :class="{ 'personal-note-trigger--active': record.has_data }"
            :aria-label="record.has_data ? 'Мои заметки — есть записи' : 'Мои заметки'"
            aria-haspopup="dialog" :aria-expanded="open" :aria-controls="open ? uid + '-popover' : undefined"
            @click.stop="togglePopover">
            <!-- Tabler Icons Outline 3.46.0, MIT: tag -->
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M6.5 7.5a1 1 0 1 0 2 0a1 1 0 1 0 -2 0"/>
                <path d="M3 6v5.172a2 2 0 0 0 .586 1.414l7.71 7.71a2.41 2.41 0 0 0 3.408 0l5.592 -5.592a2.41 2.41 0 0 0 0 -3.408l-7.71 -7.71a2 2 0 0 0 -1.414 -.586h-5.172a3 3 0 0 0 -3 3"/>
            </svg>
            <span v-if="record.has_data" class="personal-note-trigger__dot" aria-hidden="true"></span>
        </button>
        <Teleport to="body">
            <div v-if="open" :id="uid + '-popover'" ref="popover" class="personal-note-popover" :class="{ 'personal-note-popover--empty': !record.has_data }" role="dialog" aria-label="Мои заметки" :style="position">
                <p v-if="loading || record.loaded === false && !loadError" class="muted" role="status">Загружаем заметку…</p>
                <p v-if="loadError" role="alert">{{ loadError }}</p>
                <button v-if="loadError" class="button secondary" type="button" @click="loadRecord">Повторить</button>
                <template v-if="!loading && !loadError && record.loaded !== false">
                <div v-if="record.tags.length" class="personal-note-popover__tags mskba-scroll" tabindex="0" aria-label="Мои теги">
                    <span v-for="tag in record.tags" :key="tag" class="badge">{{ tag }}</span>
                </div>
                <p v-if="record.comment" class="personal-note-popover__comment mskba-scroll" tabindex="0">{{ record.comment }}</p>
                <button ref="editButton" type="button" class="button secondary personal-note-popover__edit" @click="edit">
                    {{ record.has_data ? 'Редактировать заметку' : 'Добавить заметку' }}
                </button>
                </template>
            </div>
            <dialog v-if="dialogReady" ref="dialog" class="mskba-modal personal-note-dialog" :aria-labelledby="uid + '-title'" @close="dialogReady = false; trigger?.focus({ preventScroll: true })">
                <header class="mskba-modal__header personal-note-dialog__header">
                    <div>
                        <h2 :id="uid + '-title'">Мои заметки</h2>
                        <p class="muted">{{ target.title }}</p>
                    </div>
                    <button class="icon-button" type="button" autofocus aria-label="Закрыть" @click="dialog.close()">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
                    </button>
                </header>
                <PersonalNoteEditor :uid="uid + '-editor'" :record="record" :adapter="adapter" :target="target" modal @saved="saved"/>
            </dialog>
        </Teleport>
    </template>
    <section v-else class="panel app-venue-block personal-note-section"  :aria-labelledby="uid + '-title'">
        <header class="app-venue-block__header"><h2 :id="uid + '-title'">Мои заметки</h2></header>
        <p v-if="loading || record.loaded === false && !loadError" role="status" class="muted">Загружаем заметку…</p>
        <p v-if="loadError" role="alert">{{ loadError }}</p>
        <button v-if="loadError" class="button secondary" type="button" @click="loadRecord">Повторить</button>
        <PersonalNoteEditor v-if="!loading && !loadError && record.loaded !== false" :uid="uid + '-editor'" :record="record" :adapter="adapter" :target="target" @saved="saved"/>
    </section>
</template>
