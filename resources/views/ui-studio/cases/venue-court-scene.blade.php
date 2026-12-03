<style>{!! file_get_contents(resource_path('views/ui-studio/cases/venue-court-scene.css')) !!}</style>
<main class="vc-demo" data-court-scene-demo>
<section class="vc-hero">
 <div class="vc-copy"><div class="vc-kicker">Создание площадки</div><h1>Добавь свою <span>площадку</span></h1><p>Добавь место, где играют в баскетбол — от одного корта до площадки с несколькими игровыми зонами.</p><div class="vc-summary"><strong>Игровая зона 1</strong><p data-summary>Уличный корт · 2 кольца · 28 × 15 м</p></div><p class="vc-note">Пошаговая настройка · Мгновенный предпросмотр</p></div>
 <div class="vc-stage-wrap"><div class="vc-stage" data-stage><div class="vc-fallback" data-fallback><svg viewBox="0 0 300 170" width="100%" aria-label="Схема площадки"><path d="M22 104 102 151 278 63 198 16Z" fill="#426d76" stroke="#92b3b7" stroke-width="4"/><path d="M36 104 102 142 263 63 198 25Z M117 64 183 103" fill="none" stroke="#fff"/><path d="M36 104 65 122 99 104 70 87Z M263 63 234 46 201 64 230 82Z" fill="#d78b50" stroke="#fff"/></svg><p>Схема · интерактивное 3D недоступно</p></div></div><span class="vc-status" data-scene-status>Загрузка 3D</span><button type="button" class="vc-reset" data-reset title="Вернуть исходный ракурс">↔ Перетащи, чтобы повернуть · Сброс</button></div>
</section>
<section class="vc-panel"><div class="vc-steps"><strong>01 Конфигурация</strong><span>02 Расположение</span><span>03 Детали</span><span>04 Проверка</span></div><h2>Как выглядит игровая зона?</h2><p>Технический прототип 3D. Изменения применяются сразу, данные не отправляются.</p>
<div data-settings><div class="vc-grid">
<label class="vc-field">Тип зоны<select name="environment"><option value="outdoor">Уличный корт</option><option value="indoor">Крытый зал</option></select></label>
<label class="vc-field">Количество колец<select name="hoops"><option value="2">2 кольца</option><option value="1">1 кольцо / стритбол</option></select></label>
<label class="vc-field">Покрытие<select name="surface"><option value="rubber">Резиновое покрытие</option><option value="parquet">Паркет</option><option value="sports_pvc">Спортивный ПВХ</option><option value="rubber_crumb">Резиновая крошка</option><option value="asphalt">Асфальт</option><option value="concrete">Бетон</option><option value="acrylic">Акрил</option><option value="other">Другое</option></select></label>
<label class="vc-field">Размер игровой зоны<select name="dimensions"><option value="28x15">28 × 15 м — FIBA</option></select></label>
</div><div class="vc-custom" data-custom hidden><label class="vc-field">Длина, м<input name="length" type="number" step=".1" min="3" max="60" value="25.5"></label><label class="vc-field">Ширина, м<input name="width" type="number" step=".1" min="3" max="60" value="14"></label></div><p class="vc-error" data-dimension-error hidden>Проверьте размеры: 3–60 м; для двух колец длина должна быть больше ширины.</p>
<div class="vc-checks"><label class="vc-switch">Сетки на кольцах<input name="net" type="checkbox" checked></label><label class="vc-switch" data-fence-option>Ограждение<input name="fence" type="checkbox"></label><label class="vc-switch">Освещение<input name="lights" type="checkbox"></label><label class="vc-switch">Скамейки<input name="bench" type="checkbox"></label></div>
</div></section></main>
@if(is_file(public_path('build/venue-court-scene-r1.js')))
    <script type="module" src="/build/venue-court-scene-r1.js"></script>
@else
    @vite('resources/js/ui-studio/venue-court-scene.js')
@endif
