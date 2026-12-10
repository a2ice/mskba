<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';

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
const suggestions = ref([]);
const suggestionsOpen = ref(false);
const highlighted = ref(-1);
const field = ref(null);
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
    if (suggestionsOpen.value) scheduleSuggestions();
});
function addTag(raw = newTag.value) {
    if (saving.value || tags.value.length >= 30) return;
    const value = raw.normalize('NFC').trim().replace(/\s+/gu, ' ');
    if (!value || value.length > 100) return;
    if (!tags.value.some(tag => normalize(tag) === normalize(value))) tags.value.push(value);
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
        if (!suggestionsOpen.value) scheduleSuggestions();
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
onBeforeUnmount(closeSuggestions);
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
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><use href="#close"/></svg>
                        </button>
                    </span>
                </div>
                <div class="personal-note-editor__add" @focusout="leaveSuggestions">
                    <div class="personal-note-editor__input-row">
                        <input :id="uid + '-tag'" ref="field" v-model="newTag" type="text" maxlength="100" placeholder="Добавить тег" :disabled="saving || tags.length >= 30"
                            role="combobox" autocomplete="off" aria-autocomplete="list" :aria-expanded="suggestionsOpen && visibleSuggestions.length > 0"
                            :aria-controls="uid + '-suggestions'" :aria-activedescendant="suggestionsOpen && highlighted >= 0 && visibleSuggestions[highlighted] ? uid + '-option-' + highlighted : undefined"
                            @focus="scheduleSuggestions" @keydown="keydown">
                        <button type="button" class="button secondary" :disabled="!canAdd || saving" @click="addTag()">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                            <span>Добавить</span>
                        </button>
                    </div>
                    <ul v-if="suggestionsOpen && visibleSuggestions.length" :id="uid + '-suggestions'" class="personal-note-editor__suggestions mskba-scroll" role="listbox" aria-label="Мои теги">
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
