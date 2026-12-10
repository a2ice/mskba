import './studio-card-snapshot.css';
import { createApp, h, reactive } from 'vue';
import PersonalNoteWidget from './PersonalNoteWidget.vue';

const fixture = document.querySelector('[data-personal-notes-studio]');
if (fixture && fixture.dataset.state !== 'guest') {
    const state = fixture.dataset.state;
    const blank = () => ({ tags: [], comment: null, has_data: false });
    const main = reactive(state === 'empty' ? blank() : {
        tags: state === 'long' ? ['Удобное расположение', 'Хорошее покрытие', 'Вечерние игры', 'Пригласить друзей', 'Очень длинный личный тег для проверки горизонтальной прокрутки'] : ['Удобное расположение', 'Хороший зал', 'Вечерние игры'],
        comment: state === 'long' ? ('Удобно добираться после работы. Договориться с друзьями и уточнить время аренды.\n').repeat(12) : 'Удобно добираться после работы. Можно собирать команду по средам.',
        has_data: true,
    });
    const second = reactive(blank());
    const dictionary = new Map([...main.tags, 'Позвать друзей', 'Проверить расписание', 'Хочу посетить'].map(tag => [tag.toLocaleLowerCase('ru'), tag]));
    const normalize = value => value.normalize('NFC').trim().replace(/\s+/gu, ' ').toLocaleLowerCase('ru');
    const adapter = {
        async suggest(prefix) {
            return [...dictionary.values()].filter(tag => normalize(tag).startsWith(normalize(prefix))).slice(0, 20);
        },
        async save(target, payload) {
            if (state === 'loading') await new Promise(resolve => setTimeout(resolve, 1400));
            if (state === 'error') throw new Error('Не удалось сохранить изменения. Попробуй ещё раз.');
            const tags = [...new Set(payload.tags.map(tag => {
                const key = normalize(tag);
                if (!dictionary.has(key)) dictionary.set(key, tag);
                return dictionary.get(key);
            }))].sort((a, b) => a.localeCompare(b, 'ru'));
            return { tags, comment: payload.comment, has_data: tags.length > 0 || !!payload.comment };
        },
    };
    const targets = [
        { type: 'venue', id: 101, title: 'Кампус на Яхромской' },
        { type: 'venue', id: 102, title: 'Баскетбольный зал' },
    ];
    function mount(root, index, mode) {
        const record = index === 0 ? main : second;
        createApp({
            setup() {
                return () => h(PersonalNoteWidget, {
                    uid: 'studio-' + mode + '-' + index, mode, target: targets[index],
                    record, adapter, onSaved: value => Object.assign(record, value),
                });
            },
        }).mount(root);
    }
    targets.forEach((target, index) => {
        const group = fixture.querySelector('[data-venue-id="' + target.id + '"] .venue-catalog-card-icons');
        if (!group) return;
        const separator = document.createElement('span');
        separator.className = 'venue-catalog-card-icons__separator';
        separator.setAttribute('aria-hidden', 'true');
        separator.textContent = '|';
        group.append(separator);
        const root = document.createElement('div');
        root.className = 'venue-catalog-card-icons__group';
        group.append(root);
        mount(root, index, 'card');
    });
    const section = fixture.querySelector('[data-personal-note-section]');
    if (section) mount(section, 0, 'section');
}
