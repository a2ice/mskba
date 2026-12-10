<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    uid: { type: String, required: true },
    record: { type: Object, required: true },
    adapter: { type: Object, required: true },
    target: { type: Object, required: true },
    modal: Boolean,
});
const emit = defineEmits(['saved']);
const tags = ref([]);
const comment = ref('');
const newTag = ref('');
const duplicateTag = ref(false);
const suggestions = ref([]);
const suggestionsOpen = ref(false);
const highlighted = ref(-1);
const field = ref(null);
const suggestionHost = ref(null);
const suggestionList = ref(null);
const suggestionPosition = ref({ above: false, maxHeight: 176 });
const saving = ref(false);
const error = ref('');
const status = ref('');
const normalize = value => value.normalize('NFC').trim().replace(/\s+/gu, ' ').toLocaleLowerCase('ru');
const snapshot = () => JSON.stringify([tags.value.map(normalize).sort(), comment.value.trim()]);
const baseline = ref('');
const dirty = computed(() => snapshot() !== baseline.value);
const canAdd = computed(() => tags.value.length < 30 && normalize(newTag.value) !== '');
const visibleSuggestions = computed(() => suggestions.value.filter(value => !tags.value.some(tag => normalize(tag) === normalize(value))));
let sequence = 0;
let timer;

function reset(record) {
    tags.value = [...(record.tags || [])];
    comment.value = record.comment || '';
    baseline.value = snapshot();
    duplicateTag.value = false;
    newTag.value = '';
    closeSuggestions();
}
reset(props.record);
watch(() => props.record, record => {
    if (!dirty.value || saving.value) reset(record);
}, { deep: true });

function closeSuggestions() {
    suggestionsOpen.value = false;
    highlighted.value = -1;
    clearTimeout(timer);
    sequence++;
}
function positionSuggestions() {
    if (!suggestionsOpen.value || !suggestionHost.value) return;
    const rect = suggestionHost.value.getBoundingClientRect();
    const viewport = window.visualViewport;
    const viewportTop = viewport?.offsetTop ?? 0;
    const viewportBottom = viewportTop + (viewport?.height ?? window.innerHeight);
    const body = props.modal ? suggestionHost.value.closest('.personal-note-editor__fields')?.getBoundingClientRect() : null;
    const top = Math.max(viewportTop, body?.top ?? viewportTop);
    const bottom = Math.min(viewportBottom, body?.bottom ?? viewportBottom);
    const below = Math.max(0, bottom - rect.bottom - 8);
    const above = Math.max(0, rect.top - top - 8);
    const needed = Math.min(176, suggestionList.value?.scrollHeight || 176);
    const openAbove = below < needed && above > below;
    suggestionPosition.value = { above: openAbove, maxHeight: Math.min(176, Math.floor(openAbove ? above : below)) };
}

function openSuggestions() {
    if (!duplicateTag.value && !suggestionsOpen.value) scheduleSuggestions();
}

watch([suggestionsOpen, visibleSuggestions], positionSuggestions, { flush: 'post' });

function scheduleSuggestions() {
    clearTimeout(timer);
    const current = ++sequence;
    suggestionsOpen.value = true;
    highlighted.value = -1;
    timer = setTimeout(async () => {
        try {
            const values = await props.adapter.suggest(newTag.value);
            if (sequence === current) suggestions.value = values;
        } catch {
            if (sequence === current) suggestions.value = [];
        }
    }, 180);
}
watch(newTag, () => {
    const hadError = duplicateTag.value;
    duplicateTag.value = false;
    if (suggestionsOpen.value || (hadError && document.activeElement === field.value)) scheduleSuggestions();
});
function addTag(raw = newTag.value) {
    if (saving.value || tags.value.length >= 30) return;
    const value = raw.normalize('NFC').trim().replace(/\s+/gu, ' ');
    if (!value || value.length > 100) return;
    if (tags.value.some(tag => normalize(tag) === normalize(value))) {
        duplicateTag.value = true;
        closeSuggestions();
        field.value?.focus({ preventScroll: true });
        return;
    }
    tags.value.push(value);
    duplicateTag.value = false;
    newTag.value = '';
    closeSuggestions();
    field.value?.focus({ preventScroll: true });
}
function keydown(event) {
    if (event.isComposing) return;
    if (event.key === 'Escape' && suggestionsOpen.value) {
        event.preventDefault();
        event.stopPropagation();
        closeSuggestions();
    } else if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
        event.preventDefault();
        if (!duplicateTag.value && !suggestionsOpen.value) scheduleSuggestions();
        const length = visibleSuggestions.value.length;
        if (length) highlighted.value = (highlighted.value + (event.key === 'ArrowDown' ? 1 : length - 1) + length) % length;
    } else if (event.key === 'Enter') {
        event.preventDefault();
        addTag(suggestionsOpen.value && highlighted.value >= 0 ? visibleSuggestions.value[highlighted.value] : newTag.value);
    }
}
function leaveSuggestions(event) {
    if (!event.currentTarget.contains(event.relatedTarget)) closeSuggestions();
}
async function submit() {
    if (!dirty.value || saving.value) return;
    saving.value = true;
    error.value = '';
    status.value = '';
    try {
        const saved = await props.adapter.save(props.target, { tags: [...tags.value], comment: comment.value.trim() || null });
        reset(saved);
        emit('saved', saved);
        status.value = 'Изменения сохранены';
    } catch (exception) {
        error.value = exception?.message || 'Не удалось сохранить изменения. Попробуй ещё раз.';
    } finally {
        saving.value = false;
    }
}
onMounted(() => {
    window.addEventListener('resize', positionSuggestions);
    window.addEventListener('scroll', positionSuggestions, { capture: true, passive: true });
    window.visualViewport?.addEventListener('resize', positionSuggestions);
    window.visualViewport?.addEventListener('scroll', positionSuggestions);
});
onBeforeUnmount(() => {
    closeSuggestions();
    window.removeEventListener('resize', positionSuggestions);
    window.removeEventListener('scroll', positionSuggestions, true);
    window.visualViewport?.removeEventListener('resize', positionSuggestions);
    window.visualViewport?.removeEventListener('scroll', positionSuggestions);
});
</script>

<template>
    <form class="personal-note-editor" :class="{ 'personal-note-editor--modal': modal }" @submit.prevent="submit" :aria-busy="saving">
        <div class="personal-note-editor__fields" :class="{ 'mskba-modal__body mskba-scroll': modal }">
            <div class="field-group">
                <label :for="uid + '-tag'">Теги</label>
                <div v-if="tags.length" class="personal-note-editor__tags">
                    <span v-for="(tag, index) in tags" :key="tag" class="badge personal-note-editor__tag">
                        <span>{{ tag }}</span>
                        <button type="button" :disabled="saving" :aria-label="'Удалить тег «' + tag + '»'" @click="tags.splice(index, 1)">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
                        </button>
                    </span>
                </div>
                <div ref="suggestionHost" class="personal-note-editor__add" @focusout="leaveSuggestions">
                    <div class="personal-note-editor__input-row">
                        <input :id="uid + '-tag'" ref="field" v-model="newTag" type="text" maxlength="100" placeholder="Добавить тег" :disabled="saving || tags.length >= 30"
                            role="combobox" :aria-invalid="duplicateTag" :aria-describedby="duplicateTag ? uid + '-duplicate' : undefined" :title="duplicateTag ? 'Этот тег уже добавлен' : undefined" autocomplete="off" aria-autocomplete="list" :aria-expanded="suggestionsOpen && visibleSuggestions.length > 0"
                            :aria-controls="uid + '-suggestions'" :aria-activedescendant="suggestionsOpen && highlighted >= 0 && visibleSuggestions[highlighted] ? uid + '-option-' + highlighted : undefined"
                            @focus="openSuggestions" @click="openSuggestions" @input="openSuggestions" @keydown="keydown">
                        <button type="button" class="button secondary personal-note-editor__add-button" aria-label="Добавить тег" title="Добавить тег" :disabled="!canAdd || saving" @click="addTag()">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                        </button>
                    </div>
                    <span v-if="duplicateTag" :id="uid + '-duplicate'" class="personal-note-editor__sr-only" role="alert">Этот тег уже добавлен</span>
                    <ul v-if="suggestionsOpen && visibleSuggestions.length" :id="uid + '-suggestions'" ref="suggestionList" class="personal-note-editor__suggestions mskba-scroll" :class="{ 'personal-note-editor__suggestions--above': suggestionPosition.above }" :style="{ maxHeight: suggestionPosition.maxHeight + 'px' }" role="listbox" aria-label="Мои теги">
                        <li v-for="(suggestion, index) in visibleSuggestions" :id="uid + '-option-' + index" :key="suggestion" role="option"
                            :aria-selected="highlighted === index" @pointerdown.prevent @click="addTag(suggestion)">{{ suggestion }}</li>
                    </ul>
                </div>
                <span v-if="tags.length >= 30" class="muted">До 30 тегов на одну сущность.</span>
            </div>
            <div class="field-group">
                <label :for="uid + '-comment'">Личный комментарий</label>
                <textarea :id="uid + '-comment'" v-model="comment" rows="4" maxlength="5000" placeholder="Оставь заметку для себя" :disabled="saving"></textarea>
            </div>
            <p class="personal-note-editor__private muted"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 3l8 3v6c0 5-3 8-8 9-5-1-8-4-8-9V6l8-3z"/><rect x="9" y="11" width="6" height="5" rx="1"/><path d="M10 11V9a2 2 0 0 1 4 0v2"/></svg> Только для тебя</p>
            <p v-if="error" class="personal-note-editor__error" role="alert">{{ error }}</p>
            <p v-if="status && !modal" role="status" class="personal-note-editor__status">{{ status }}</p>
        </div>
        <footer class="personal-note-editor__actions" :class="{ 'mskba-modal__footer': modal }">
            <button type="submit" class="button primary" :disabled="!dirty || saving">
                <span v-if="saving" class="spinner" aria-hidden="true"></span>
                Применить
            </button>
        </footer>
    </form>
</template>
