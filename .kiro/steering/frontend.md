---
inclusion: fileMatch
fileMatchPattern: 'assets/**|templates/**|*.css|*.twig|eslint.config.js|.stylelintrc.json|importmap.php'
---

# Фронтенд: конвенції JS / CSS / Twig

Стек — Symfony AssetMapper + importmap (без webpack/build-кроку), Stimulus + Turbo, vanilla-JS модулі. Загальне правило (єдиний візуальний стиль, українською) — у `conventions.md`.

## Структура assets

- `assets/app.js` — єдиний entrypoint (`importmap.php`). Підключає `stimulus_bootstrap.js`, `styles/app.css` і всі доменні JS-модулі через `import './x.js'`. Додаючи новий модуль — імпортуй його тут.
- Доменні модулі — плаский набір `assets/*.js` (`captain-claim.js`, `session-results.js`, ...), по одному на фічу/сторінку.
- Спільні утиліти: `api.js` (`apiPost`, `showError`, `transError`), `trans.js` (`trans`), `debounce.js`.
- `assets/translations.js` — **згенерований** файл (не редагувати вручну, не лінтується). Стилі — `assets/styles/*.css`, по файлу на компонент/сторінку.

## JavaScript

- **Кожен файл починається з `// @ts-check`** — увімкнений TypeScript-аналіз у JS. Типізуй через JSDoc (`@param`, `@returns`, `@template`) і уточнюй типи DOM через `/** @type {HTMLButtonElement} */ (...)`.
- **ESM-модулі** (`type: module`): іменовані `export function`, імпорти зверху.
- Патерн доменного модуля: `document.addEventListener('turbo:load', ...)` (не `DOMContentLoaded`: Turbo не перезавантажує сторінку при переході за посиланням), дістати елементи за id, **рано вийти якщо їх немає** (`if (!toggle || !form) { return; }`), навісити обробники. Якщо обробники треба навісити на елемент лише раз, познач його у `WeakSet` модуля, а не атрибутом `data-*`: після кнопки «Назад» Turbo показує копію сторінки, де атрибути збереглися, а обробників уже немає.
- **Запити до бекенду — через `apiPost(url, data)`** з `api.js` (сам ставить `Content-Type: application/json`, `X-Requested-With: XMLHttpRequest`, повертає `{ok, body}`). Не дублюй `fetch` вручну.
- **Помилки — через `showError(statusEl, body.error)`**: бекенд повертає `{error: 'translation.key'}`, а `transError` перекладає ключ (або показує backend-текст, якщо це не схоже на ключ). Fallback — `showError(status, null)` у `.catch`.
- **Trim** користувацький ввід перед відправкою (`comment.value.trim()`), блокуй кнопку на час запиту.
- Правила ESLint (`eslint.config.js`): 4 пробіли, одинарні лапки, `semi always`, `eqeqeq`, `curly all`, `comma-dangle always-multiline`, `no-var`, `prefer-const`, `no-console: warn`. Невикористані аргументи — префікс `_`.
- Лінт: `docker compose exec app npx eslint assets/` (повністю, без `| tail`).

## Переклади

- Джерело — `translations/messages.uk.yaml`. Після будь-якої зміни YAML-перекладів **обов'язково** згенеруй JS-версію:
  `docker compose exec app php bin/console app:generate-translations`.
- У JS: `trans('some.key')` або `trans('key', { '%name%': value })` (підстановка через `replaceAll`). Ключі — плаский dot-notation (`squad.hide`, `captain_claim.success`).
- Бекенд у DTO/винятках повертає **ключі** перекладів, не готовий текст (див. `architecture.md`).

## CSS

- Один файл на компонент/сторінку в `assets/styles/`, підключення — в `styles/app.css`.
- Stylelint: `stylelint-config-standard`; вимкнено `selector-class-pattern`, `custom-property-pattern`, `no-descending-specificity` (`.stylelintrc.json`).
- Лінт: `docker compose exec app npx stylelint 'assets/styles/**/*.css'` (повністю).
- Сторінки мають бути візуально в одному стилі — переви­користовуй наявні класи/компоненти (`card`, `table`, `pagination`, `search`, `breadcrumbs`) замість нових.

## Twig

- Шаблони в `templates/`, дзеркалять домени контролерів (`tournament/`, `team/`, `my/`, `moderator/`, `venue/`, `player/`). Спільні партіали — з префіксом `_` (`_pagination.html.twig`, `_player_link.html.twig`, `_contacts_button.html.twig`, `_squad_hint.html.twig`). Базовий — `base.html.twig`.
- Відкриті для анонімів сторінки: склади команд і посилання на профілі гравців показуються лише за `is_granted('ROLE_PLAYER')` (у шаблонах зазвичай `{% set showSquads = is_granted('ROLE_PLAYER') %}`). `_player_link.html.twig` для аноніма виводить ім'я без посилання; замість прихованих складів виводь `_squad_hint.html.twig`. Не кладай залежне від ролі в кешований DTO: приховування робиться у виводі.
- У шаблон передавай **лише DTO**, ніколи Entity чи сирий масив (див. `architecture.md`).
- Інлайн-скрипти потребують CSP-nonce (є Twig-розширення `CspExtension`).
- Лінт: `docker compose exec app vendor/bin/twig-cs-fixer lint` (повністю).

## Stimulus / Turbo

- `controllers.json` — UX-пакети (turbo-core увімкнено). Stimulus-контролери (за потреби) — у `assets/controllers/`, реєструються автоматично через `stimulus_bootstrap.js`. Наявний код переважно на vanilla-модулях; Stimulus додавай лише коли потрібна перевикористовувана поведінка з прив'язкою до розмітки.
## Таблиці на вузьких екранах
- Кожну `<table>` обгортати в `<div class="table-scroll">` (`table.css`): на телефоні широка таблиця гортається всередині картки, а не розтягує сторінку. Виняток — таблиці з власною мобільною розкладкою (`.claim-diff` у `moderation.css` перетворюється на картки при `width <= 640px`).
- При `width <= 640px` комірки `th`/`td` мають менші відступи (`8px 6px`).
- Клас `table-stack` (`table.css`) мають головні списки (турніри, команди, гравці, майданчики), публічні таблиці (результати турніру й відіграшу, відіграші турніру, турніри команди, гравця й майданчика, спірні відповіді, апеляції) таблиці заявки на відіграш (мої заявки, склади, спірні в заявці, відіграші, які я веду) заявки на мої турніри, спірні й апеляції журі по турніру, мої турніри та модерація майданчиків. При `width <= 640px` кожен рядок стає карткою:
  - перший рядок картки — перша комірка або, якщо в рядку є комірки з класом `stack-head`, саме вони (місце, бейджі, назва команди);
  - решта комірок іде нижче в рядок, з підписом із `data-label` (`<td data-label="{{ 'common.town'|trans }}">`); без `data-label` — без підпису (бейджі, кнопки);
  - `stack-full` — комірка на всю ширину (склади, довгі тексти);
  - `stack-actions` — кнопки дій окремим рядком унизу картки;
  - порожні комірки (`:empty`) і комірки, чий єдиний елемент прихований (`hidden`), не показуються — тому в умовному вмісті використовуй whitespace control (`{%- if -%}`);
  - заголовки з посиланням, кнопкою чи чекбоксом (сортування, «показати всі», «вибрати всі») лишаються рядком над картками, решта `thead` ховається; `data-label` на такому `th` показується як його текст (для чекбокса без підпису).
  Для широких таблиць результатів (`results-breakdown`) і адмінських таблиць досить `table-scroll`.
- JS, що будує таблицю чи картку з таблицею (напр. `cloneCardShell` у `session-claim.js`), має клонувати наявну обгортку `.table-scroll` разом із таблицею як DOM-вузол, а не збирати HTML рядком: так зберігаються класи (`table-stack`) і користувацький текст не розбирається як HTML.

## Форми на телефонах і touch-екранах
- `html` має `font-size: 18px`, тож `1rem` = 18px. Поле вводу на touch-екрані (`@media (pointer: coarse)`) не повинне мати шрифт менше 16px (≈`0.89rem`; найменше вживане значення — `0.9375rem`), інакше iOS Safari збільшує сторінку при фокусі. Поля без власного шрифту отримують `1rem` із `base.css`.
- Зони дотику на touch-екранах — не менше 44px заввишки: `.btn`, `.search-btn`, `select` і текстові поля вже мають це правило; нові кнопки й поля роби на їхній основі. Кнопки-посилання в рядках таблиць і тексті (`.btn-toggle-text`, `.btn-link`, `.btn-remove`, `.btn-contacts`) зберігають розмір, а 44px дає їм невидимий `::before` (`base.css`); нову таку кнопку додай до того ж списку селекторів.
- При `width <= 640px` поля й кнопка в `.search-row` займають усю ширину, варіанти `.format-options` стоять стовпчиком, а підписи контактів (`.contacts-row`) — над полями.
- Поля дати й часу (`date`, `datetime-local`, `time`, `month`) в iOS Safari мають власну мінімальну ширину й вилазять за картку. `base.css` дає їм `min-width: 0`, а на touch-екранах — `appearance: none`, `display: block` і висоту 44px. Chrome цієї вади не відтворює: перевіряй такі поля на iPhone.
- Брейкпоінт за шириною (`width <= 640px`) — для розкладки, `pointer: coarse` — для розмірів під палець (стосується й планшетів).

## Підказки `data-tooltip` на touch-екранах
- Підказки — `::after` з `content: attr(data-tooltip)`, що показуються на `:hover` (стилі в `table.css`, `tournament-form.css`). На пристроях без наведення (`@media (hover: none)`) тап по елементу відкриває підказку плашкою внизу екрана, тап деінде, Escape чи навігація Turbo — закриває (`assets/tooltip-tap.js`, стан у класі `.tooltip-open`, стилі в `tooltip.css`). Тап по «?» усередині `<label>` чи посилання не вибирає радіокнопку і не переходить за посиланням.
- Закрита підказка на touch-екрані має `display: none`, тому не розширює сторінку. `tooltip.css` імпортується в `app.css` останнім: його правила мають ту саму специфічність, що й стилі підказок.
- Нову підказку роби так само (`data-tooltip` + `::after` у стилях компонента) — touch-поведінка підхопиться автоматично.

## Шапка й меню
- Розмітка шапки — у `base.html.twig`: бургер `[data-nav-toggle]` + обгортка `.header-menu` (на десктопі `display: contents`, тож розкладка не змінюється). Випадні меню — `.dropdown` із `<button class="dropdown-toggle">` (не `span`: потрібна клавіатура й `aria-expanded`).
- Бургер вмикається при `width <= 1024px` (брейкпоінт лише для шапки: з модераторським меню й іменем гравця десктопна шапка потребує ~970px). Стилі — `header.css`.
- Поведінка (клік по бургеру й меню, Escape, клік поза меню, закриття перед кешем Turbo) — `assets/nav-menu.js`, на делегованих слухачах. Стан зберігається в `aria-expanded` і класі `.open`, а не в JS-змінних.
- Hover відкриває випадне меню лише там, де він є (`@media (hover: hover)`); на touch працює тільки клік.

## Перевірка вигляду (мобільні, ролі)
Зміни розмітки й стилів перевіряй у справжньому браузері: `./bin/preview.sh` рендерить сторінки під ролями й знімає їх на 360/390/768/1280 px (горизонтальний скрол, шрифт полів < 16 px, зони дотику). Деталі й пастки — `docs/PREVIEW.md`. Лінтери не ловлять незастосований клас чи вилізлий за екран елемент.
