// @ts-check
import { trans } from './trans.js';
import { buttonAction } from './button-action.js';
import { refreshMenuCounts } from './menu-counts.js';

function initPlayerClaimActions() {
    document.addEventListener('click', (event) => {
        const linkBtn = /** @type {HTMLElement} */ (event.target).closest('[data-player-claim-link]');
        if (linkBtn) {
            openLinkPanel(linkBtn);
            return;
        }

        const linkCancelBtn = /** @type {HTMLElement} */ (event.target).closest('[data-player-claim-link-cancel]');
        if (linkCancelBtn) {
            const panel = /** @type {HTMLElement|null} */ (linkCancelBtn.closest('[data-claim-link-panel]'));
            if (panel) {
                panel.hidden = true;
            }
            return;
        }

        const approveBtn = /** @type {HTMLElement} */ (event.target).closest('[data-player-claim-approve]');
        if (approveBtn) {
            const id = /** @type {HTMLElement} */ (approveBtn).dataset.playerClaimApprove || '';
            const card = approveBtn.closest('[data-claim-card]');
            /**
             * @param {string} selector
             * @returns {string|null}
             */
            const fieldValue = (selector) => {
                const field = card ? /** @type {HTMLInputElement|null} */ (card.querySelector(selector)) : null;
                return field ? field.value.trim() || null : null;
            };
            // An empty patronymic or town in the table of changes removes it, so the empty string is sent, not null.
            const townInput = /** @type {HTMLInputElement|null} */ (card?.querySelector('[data-claim-town]'));
            const townName = townInput ? townInput.value.trim() : null;
            const patronymicInput = /** @type {HTMLInputElement|null} */ (card?.querySelector('[data-claim-patronymic]'));
            const patronymic = patronymicInput ? patronymicInput.value.trim() : null;
            const lastName = fieldValue('[data-claim-last-name]');
            const firstName = fieldValue('[data-claim-first-name]');
            const countryId = parseInt(fieldValue('[data-claim-country]') || '') || null;
            // Set only on the buttons that link a "new player" claim to an existing player.
            const playerId = parseInt(/** @type {HTMLElement} */ (approveBtn).dataset.playerId || '') || null;

            // The values are applied to an existing player: only the ticked ones, possibly none of them.
            // A claim that creates a new player has no table of changes and sends no selection.
            const scope = approveBtn.closest('[data-claim-link-panel]') ?? card?.querySelector('[data-claim-diff]');
            const diff = scope?.matches('[data-claim-diff]') ? scope : scope?.querySelector('[data-claim-diff]');
            const playerVersion = parseInt(/** @type {HTMLElement|null} */ (diff)?.dataset.playerVersion || '') || null;
            const applyFields = scope
                ? Array.from(scope.querySelectorAll('[data-claim-apply]'))
                    .filter((checkbox) => /** @type {HTMLInputElement} */ (checkbox).checked)
                    .map((checkbox) => /** @type {HTMLElement} */ (checkbox).dataset.claimApply)
                : null;

            buttonAction(
                `/moderator/player-claims/${id}/approve`,
                /** @type {HTMLButtonElement} */ (approveBtn),
                {
                    data: { townName, patronymic, playerId, lastName, firstName, countryId, applyFields, playerVersion },
                    onSuccess: () => removeClaimRow(approveBtn),
                },
            );
            return;
        }

        const rejectBtn = /** @type {HTMLElement} */ (event.target).closest('[data-player-claim-reject]');
        if (rejectBtn) {
            const id = /** @type {HTMLElement} */ (rejectBtn).dataset.playerClaimReject || '';
            buttonAction(
                `/moderator/player-claims/${id}/reject`,
                /** @type {HTMLButtonElement} */ (rejectBtn),
                { onSuccess: () => removeClaimRow(rejectBtn) },
            );
        }
    });
}

/**
 * @param {Element} btn
 */
function removeClaimRow(btn) {
    const card = btn.closest('[data-claim-card]');
    card?.remove();
    refreshMenuCounts();
    if (document.querySelectorAll('[data-claim-card]').length === 0) {
        const list = document.querySelector('[data-claim-list]');
        if (list) {
            const emptyState = document.createElement('p');
            emptyState.textContent = trans('moderator.no_pending_claims');
            list.replaceWith(emptyState);
        }
    }
}

/**
 * Shows the table of changes for linking a "new player" claim to a look-alike, hiding the other ones.
 *
 * @param {Element} linkBtn
 */
function openLinkPanel(linkBtn) {
    const card = linkBtn.closest('[data-claim-card]');
    if (!card) {
        return;
    }
    card.querySelectorAll('[data-claim-link-panel]').forEach((panel) => {
        /** @type {HTMLElement} */ (panel).hidden = panel.getAttribute('data-claim-link-panel')
            !== /** @type {HTMLElement} */ (linkBtn).dataset.playerClaimLink;
    });
    refreshClaimDiffs(card);
}

/**
 * @param {Element} card
 * @param {string} selector
 * @returns {string}
 */
function cardValue(card, selector) {
    const field = /** @type {HTMLInputElement|null} */ (card.querySelector(selector));
    return field ? field.value.trim() : '';
}

/**
 * Recomputes which values of a claim differ from the stored player and keeps the "apply" checkboxes
 * in step: a checkbox is enabled (and ticked when the difference appears) only while its value differs.
 * An empty proposal never counts as a difference, because it does not erase the stored value.
 *
 * @param {Element} card
 */
function refreshClaimDiffs(card) {
    /** @type {Record<string, string>} */
    const proposed = {
        lastName: cardValue(card, '[data-claim-last-name]'),
        firstName: cardValue(card, '[data-claim-first-name]'),
        patronymic: cardValue(card, '[data-claim-patronymic]'),
        town: cardValue(card, '[data-claim-town]'),
    };
    const countryId = cardValue(card, '[data-claim-country]');
    const countryInput = /** @type {HTMLInputElement|null} */ (
        card.querySelector('[data-claim-country]')?.closest('.suggest-wrapper')?.querySelector('[data-suggest-input]')
    );
    proposed.country = countryInput ? countryInput.value.trim() : '';

    card.querySelectorAll('[data-claim-diff] tr[data-diff-row]').forEach((row) => {
        const element = /** @type {HTMLElement} */ (row);
        const field = element.dataset.diffRow || '';
        const mirror = /** @type {HTMLElement|null} */ (row.querySelector('[data-mirror]'));
        if (mirror) {
            mirror.textContent = proposed[field] ?? '';
        }

        const checkbox = /** @type {HTMLInputElement|null} */ (row.querySelector('[data-claim-apply]'));
        if (!checkbox) {
            return;
        }

        const current = element.dataset.current || '';
        // Where the proposal is the person's own data, an empty patronymic or town means "has none" and is a change.
        const clearsEmpty = (field === 'patronymic' || field === 'town')
            && /** @type {HTMLElement|null} */ (row.closest('[data-claim-diff]'))?.dataset.clearsEmpty === 'true';
        let changed = (proposed[field] !== '' || clearsEmpty) && proposed[field] !== current;
        if (field === 'town') {
            // The country is stored only through the town, so a new country is a change of the town row too.
            changed = changed || (countryId !== '' && countryId !== (element.dataset.currentCountryId || ''));
        }

        const wasChanged = element.dataset.changed === 'true';
        element.dataset.changed = String(changed);
        element.classList.toggle('claim-diff-changed', changed);
        checkbox.disabled = !changed;
        if (!changed) {
            checkbox.checked = false;
        } else if (!wasChanged) {
            checkbox.checked = true;
        }
    });
}

function initClaimDiffs() {
    document.querySelectorAll('[data-claim-card]').forEach((card) => {
        refreshClaimDiffs(card);
        card.addEventListener('input', () => refreshClaimDiffs(card));
        card.addEventListener('change', () => refreshClaimDiffs(card));
    });
}

initPlayerClaimActions();

document.addEventListener('turbo:load', initClaimDiffs);
