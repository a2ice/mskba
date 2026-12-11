import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const path = 'resources/themes/mskba_app/';
const load = name => readFileSync(new URL('../../' + path + name, import.meta.url), 'utf8');
const page = load('views/pages/account/partials/player-profile-workspace.blade.php');
const generation = load('views/pages/account/partials/player-generation-fields.blade.php');
const generationOptions = load('js/player-generation-options.js');
const generationStyles = load('css/player-generation-options.css');
const controller = readFileSync(new URL('../../app/Modules/Identity/Presentation/Http/Controllers/UpdatePlayerProfileController.php',import.meta.url),'utf8');
const client = load('js/player-profile-workspace.js');


test('avatar generation runs directly with sequential status and clear failures',()=>{
    assert.match(client,/mutation:'generation_quote'/);
    assert.doesNotMatch(client,/window.confirm\(/);
    assert.match(client,/Проверяем стоимость и баланс/);
    assert.match(client,/Генерация аватара/);
    assert.match(client,/Готово! Аватар создан/);
    assert.match(client,/Ошибка генерации/);
    assert.match(client,/payload.set\('mutation','generate_2d'\)/);
    assert.match(client,/mutation:'generation_primary'/);
    assert.match(client,/target.origin !== location.origin/);
    assert.match(client,/response.status/);
    assert.match(client,/workspace.dispatchEvent\(new CustomEvent\('mskba:avatar-generated'\)\)/);
});



test('avatar starts with scaled default character and never runs generation on input alone',()=>{
    assert.match(page,/data-player-stage/);
    assert.match(page,/body-'.\$gender.'.webp/);
    assert.match(client,/function updateFigure\(\)/);
    assert.match(client,/--figure-height/);
    assert.match(client,/--figure-width/);
    assert.match(client,/generate\?\.addEventListener\('click'/);
    assert.match(load('css/player-profile-workspace.css'),/app-player-workspace__stage/);
});

