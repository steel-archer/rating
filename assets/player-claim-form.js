// @ts-check
import { trans } from './trans.js';
import { apiPost, transError } from './api.js';
import { debounce } from './debounce.js';

/**
 * Data of a player the user picks as "this is me", taken from the data attributes of the pick button.
 *
 * @typedef {object} PickedPlayer
 * @property {string} id
 * @property {string} fullName
 * @property {string} lastName
 * @property {string} firstName
 * @property {string} patronymic
 * @property {string} countryId
 * @property {string} countryName
 * @property {string} townId
 * @property {string} townName
 */

/**
 * Values of the form fields that describe the person.
 *
 * @typedef {Omit<PickedPlayer, 'id'|'fullName'>} FormValues
 */

const SIMILAR_DELAY_MS = 400;

/**
 * @param {string} name
 * @returns {string|null}
 */
function getContactValue(name) {
    const input = /** @type {HTMLInputElement|null} */ (document.querySelector(`[name="${name}"]`));
    return input ? input.value.trim() || null : null;
}

/**
 * @returns {boolean}
 */
function isTermsAccepted() {
    const checkbox = /** @type {HTMLInputElement|null} */ (document.getElementById('claim-terms'));
    return checkbox ? checkbox.checked : false;
}

/**
 * @param {HTMLElement|null} status
 * @param {string} message
 */
function showStatus(status, message) {
    if (!status) {
        return;
    }
    status.textContent = message;
    status.hidden = false;
}

/**
 * @param {HTMLElement|null} status
 */
function hideStatus(status) {
    if (!status) {
        return;
    }
    status.hidden = true;
}

function initPlayerClaimForm() {
    const form = /** @type {HTMLFormElement|null} */ (document.getElementById('player-claim-form'));
    if (!form) {
        return;
    }

    /**
     * @param {string} selector
     * @returns {HTMLInputElement}
     */
    const field = (selector) => /** @type {HTMLInputElement} */ (form.querySelector(selector));

    const playerIdInput = field('[name="playerId"]');
    const countryHidden = field('[name="countryId"]');
    const countryText = field('[data-suggest-country-input] [data-suggest-input]');
    const townHidden = field('[name="townId"]');
    const townText = field('[data-suggest-town-input] [data-suggest-input]');
    const status = document.getElementById('player-claim-status');
    const banner = document.getElementById('player-claim-selected');
    const similarFrame = /** @type {HTMLElement|null} */ (document.getElementById('claim-similar'));
    const submitButton = /** @type {HTMLButtonElement|null} */ (document.querySelector('button[form="player-claim-form"]'));

    /** @type {PickedPlayer|null} */
    let picked = null;
    /** @type {FormValues|null} */
    let backup = null;

    /**
     * @returns {FormValues}
     */
    const readValues = () => ({
        lastName: field('[name="lastName"]').value.trim(),
        firstName: field('[name="firstName"]').value.trim(),
        patronymic: field('[name="patronymic"]').value.trim(),
        countryId: countryHidden.value,
        countryName: countryText.value.trim(),
        townId: townHidden.value,
        townName: townText.value.trim(),
    });

    /**
     * @param {FormValues} values
     */
    const writeValues = (values) => {
        field('[name="lastName"]').value = values.lastName;
        field('[name="firstName"]').value = values.firstName;
        field('[name="patronymic"]').value = values.patronymic;
        countryText.value = values.countryName;
        countryHidden.value = values.countryId;
        // The change resets and re-locks the town linked to the country, so the town is set afterwards.
        countryHidden.dispatchEvent(new Event('change', { bubbles: true }));
        townText.value = values.townName;
        townHidden.value = values.townId;
    };

    const updateSubmitState = () => {
        if (submitButton) {
            submitButton.disabled = !isTermsAccepted();
        }
    };

    /**
     * Shows under every field the value stored for the picked player when the user changed it.
     */
    const refreshWasHints = () => {
        const current = readValues();
        /** @type {Record<string, [string, string|undefined]>} */
        const pairs = {
            lastName: [current.lastName, picked?.lastName],
            firstName: [current.firstName, picked?.firstName],
            patronymic: [current.patronymic, picked?.patronymic],
            country: [current.countryName, picked?.countryName],
            town: [current.townName, picked?.townName],
        };
        form.querySelectorAll('[data-was]').forEach((hint) => {
            const element = /** @type {HTMLElement} */ (hint);
            const [now, original] = pairs[element.dataset.was || ''] ?? ['', undefined];
            const changed = picked !== null && original !== undefined && now !== original;
            element.hidden = !changed;
            if (changed) {
                element.textContent = trans('player_claim.was', {
                    '%value%': original || trans('player_claim.was_empty'),
                });
            }
        });
    };

    const clearSimilar = () => {
        if (similarFrame) {
            similarFrame.removeAttribute('src');
            similarFrame.innerHTML = '';
        }
    };

    const refreshSimilar = debounce(() => {
        if (picked !== null || !similarFrame) {
            return;
        }
        const values = readValues();
        if (values.lastName.length < 2 || values.firstName.length < 2) {
            clearSimilar();
            return;
        }
        const params = new URLSearchParams({ lastName: values.lastName, firstName: values.firstName });
        if (values.patronymic) {
            params.set('patronymic', values.patronymic);
        }
        if (values.townName) {
            params.set('townName', values.townName);
        }
        similarFrame.setAttribute('src', `${form.dataset.similarUrl}?${params.toString()}`);
    }, SIMILAR_DELAY_MS);

    /**
     * @param {HTMLElement} button
     */
    const pick = (button) => {
        const data = button.dataset;
        backup = readValues();
        picked = {
            id: data.playerClaimPick || '',
            fullName: data.fullName || '',
            lastName: data.lastName || '',
            firstName: data.firstName || '',
            patronymic: data.patronymic || '',
            countryId: data.countryId || '',
            countryName: data.countryName || '',
            townId: data.townId || '',
            townName: data.townName || '',
        };
        playerIdInput.value = picked.id;
        writeValues(picked);
        clearSimilar();
        if (banner) {
            const name = banner.querySelector('[data-selected-name]');
            if (name) {
                name.textContent = picked.fullName;
            }
            banner.hidden = false;
        }
        document.querySelector('.claim-manual-search')?.removeAttribute('open');
        hideStatus(status);
        refreshWasHints();
    };

    const unpick = () => {
        picked = null;
        playerIdInput.value = '';
        if (banner) {
            banner.hidden = true;
        }
        if (backup) {
            writeValues(backup);
        }
        backup = null;
        refreshWasHints();
        refreshSimilar();
    };

    form.addEventListener('input', () => {
        refreshWasHints();
        refreshSimilar();
    });
    form.addEventListener('change', () => {
        refreshWasHints();
        refreshSimilar();
    });

    // Scoped to the card: the card is replaced on every page visit, a document listener would pile up.
    (form.closest('.card') ?? document).addEventListener('click', (event) => {
        const target = /** @type {HTMLElement} */ (event.target);
        const pickButton = /** @type {HTMLElement|null} */ (target.closest('[data-player-claim-pick]'));
        if (pickButton) {
            pick(pickButton);
            return;
        }
        if (target.closest('[data-player-claim-unpick]')) {
            unpick();
        }
    });

    const termsCheckbox = document.getElementById('claim-terms');
    if (termsCheckbox) {
        termsCheckbox.addEventListener('change', updateSubmitState);
    }
    updateSubmitState();

    form.addEventListener('submit', (event) => {
        event.preventDefault();

        const url = /** @type {string} */ (form.dataset.url);
        const values = readValues();
        const townId = parseInt(values.townId) || null;
        const countryId = parseInt(values.countryId) || null;
        // The town name is read directly from the visible input so a manually
        // typed value is not silently dropped when nothing is picked from the list.
        const townName = !townId ? (values.townName || null) : null;

        // A town (picked from the list or typed by hand) always needs a country.
        if ((townId !== null || townName !== null) && countryId === null) {
            showStatus(status, trans('player_claim.country_required'));
            return;
        }

        hideStatus(status);

        const data = {
            playerId: parseInt(playerIdInput.value) || null,
            lastName: values.lastName,
            firstName: values.firstName,
            patronymic: values.patronymic || null,
            townId,
            townName,
            countryId,
            termsAccepted: isTermsAccepted(),
            telegram: getContactValue('telegram'),
            facebook: getContactValue('facebook'),
            phone: getContactValue('phone'),
        };

        apiPost(url, data)
            .then(({ ok, body }) => {
                if (ok) {
                    window.location.href = '/player-claim/submitted';
                } else {
                    showStatus(status, transError(body.error));
                }
            })
            .catch(() => {
                showStatus(status, transError(null));
            });
    });

    // The form is prefilled with the name from the Google account, which may already have look-alikes.
    refreshSimilar();
}

document.addEventListener('turbo:load', initPlayerClaimForm);
