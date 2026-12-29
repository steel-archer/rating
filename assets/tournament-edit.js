// @ts-check
import { trans } from './trans.js';
import { apiPost, showError } from './api.js';
import { buttonAction } from './button-action.js';
import { refreshMenuCounts } from './menu-counts.js';

function initTournamentCreateForm() {
    const form = /** @type {HTMLFormElement|null} */ (document.getElementById('tournament-create-form'));
    if (!form) {
        return;
    }

    const formatRadios = form.querySelectorAll('input[name="format"]');
    const mixedRadio = /** @type {HTMLInputElement} */ (form.querySelector('input[name="onlineMode"][value="mixed"]'));
    const offlineRadio = /** @type {HTMLInputElement} */ (form.querySelector('input[name="onlineMode"][value="offline"]'));

    formatRadios.forEach((radio) => {
        radio.addEventListener('change', () => {
            const isCentralized = /** @type {HTMLInputElement} */ (radio).value === 'centralized';
            mixedRadio.disabled = isCentralized;
            if (isCentralized && mixedRadio.checked) {
                offlineRadio.checked = true;
            }
            const mixedOption = mixedRadio.closest('.format-option');
            if (mixedOption) {
                mixedOption.classList.toggle('format-option-disabled', isCentralized);
            }
        });
    });

    form.addEventListener('submit', (event) => {
        event.preventDefault();

        const url = /** @type {string} */ (form.dataset.url);
        const status = /** @type {HTMLElement} */ (document.getElementById('save-status'));
        const data = {
            name: /** @type {HTMLInputElement} */ (form.querySelector('[name="name"]')).value,
            format: /** @type {HTMLInputElement} */ (form.querySelector('[name="format"]:checked')).value,
            onlineMode: /** @type {HTMLInputElement} */ (form.querySelector('[name="onlineMode"]:checked')).value,
        };

        apiPost(url, data)
            .then(({ok, body}) => {
                if (ok) {
                    window.location.href = `/my/tournaments/${body.id}/edit`;
                } else {
                    showError(status, body.error);
                }
            })
            .catch(() => {
                showError(status, null);
            });
    });
}

function initTournamentEditForm() {
    const form = /** @type {HTMLFormElement|null} */ (document.getElementById('tournament-edit-form'));
    if (!form) {
        return;
    }

    initCustomQuestionsToggle(form);
    initDefaults(form);

    form.addEventListener('submit', (event) => {
        event.preventDefault();

        const url = /** @type {string} */ (form.dataset.url);
        const status = /** @type {HTMLElement} */ (document.getElementById('save-status'));
        const format = form.dataset.format;

        const customToggle = /** @type {HTMLInputElement} */ (document.getElementById('custom_questions_toggle'));
        const isCustom = customToggle?.checked ?? false;

        const data = {
            name: /** @type {HTMLInputElement} */ (form.querySelector('[name="name"]')).value,
            startedAt: /** @type {HTMLInputElement} */ (form.querySelector('[name="startedAt"]')).value || null,
            endedAt: /** @type {HTMLInputElement} */ (form.querySelector('[name="endedAt"]')).value || null,
            resultsHiddenUntil: null,
            registrationDeadline: null,
            detailsHiddenUntil: null,
            submissionDeadline: null,
            appealDeadline: null,
            toursCount: /** @type {HTMLInputElement} */ (form.querySelector('[name="toursCount"]')).value
                ? parseInt(/** @type {HTMLInputElement} */ (form.querySelector('[name="toursCount"]')).value)
                : null,
            customQuestionsPerTour: isCustom,
            questionsPerTour: null,
            questionsPerTourMap: null,
            difficulty: /** @type {HTMLInputElement} */ (form.querySelector('[name="difficulty"]')).value
                ? parseFloat(/** @type {HTMLInputElement} */ (form.querySelector('[name="difficulty"]')).value)
                : null,
            discussionLink: /** @type {HTMLInputElement} */ (form.querySelector('[name="discussionLink"]')).value || null,
            organizers: getOfficials('organizers'),
            editors: getOfficials('editors'),
            gameJury: getOfficials('gameJury'),
            appealJury: getOfficials('appealJury'),
        };

        if (isCustom) {
            const inputs = form.querySelectorAll('#custom-questions-group input[name="questionsPerTourMap[]"]');
            data.questionsPerTourMap = Array.from(inputs).map(
                input => parseInt(/** @type {HTMLInputElement} */ (input).value) || 0,
            );
        } else {
            const qptInput = /** @type {HTMLInputElement} */ (form.querySelector('[name="questionsPerTour"]'));
            data.questionsPerTour = qptInput?.value ? parseInt(qptInput.value) : null;
        }

        if (format === 'distributed') {
            const resultsInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="resultsHiddenUntil"]'));
            const registrationInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="registrationDeadline"]'));
            const detailsInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="detailsHiddenUntil"]'));
            const submissionInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="submissionDeadline"]'));
            const appealInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="appealDeadline"]'));

            data.resultsHiddenUntil = resultsInput?.value || null;
            data.registrationDeadline = registrationInput?.value || null;
            data.detailsHiddenUntil = detailsInput?.value || null;
            data.submissionDeadline = submissionInput?.value || null;
            data.appealDeadline = appealInput?.value || null;
        }

        apiPost(url, data)
            .then(({ok, body}) => {
                if (ok) {
                    window.location.reload();
                } else {
                    showError(status, body.error);
                }
            })
            .catch(() => {
                showError(status, null);
            });
    });
}

/**
 * Prefills default field values once the organizer fills in the tournament
 * end date. All prefills are a convenience only: they touch empty fields,
 * leave them editable, and the backend still enforces required fields on
 * submit.
 *
 * On end date change (distributed format only):
 *   - "results hidden until" / "details hidden until" -> end date + 1 day
 *   - "registration deadline" -> the end date itself (the last day)
 * On end date change (any format):
 *   - "tours count" -> 3
 *   - "questions per tour" -> 12
 *
 * @param {HTMLFormElement} form
 */
function initDefaults(form) {
    const endedInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="endedAt"]'));
    if (!endedInput) {
        return;
    }

    const isDistributed = form.dataset.format === 'distributed';
    const resultsInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="resultsHiddenUntil"]'));
    const detailsInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="detailsHiddenUntil"]'));
    const registrationInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="registrationDeadline"]'));
    const toursInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="toursCount"]'));
    const questionsInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="questionsPerTour"]'));

    endedInput.addEventListener('change', () => {
        // Skip readonly (disabled) forms: their inputs cannot be edited anyway.
        if (endedInput.disabled) {
            return;
        }

        // Tours and questions per tour exist for every format.
        if (toursInput && !toursInput.value) {
            toursInput.value = '3';
        }
        if (questionsInput && !questionsInput.value) {
            questionsInput.value = '12';
        }

        // The remaining defaults are derived from the end date.
        if (!/^\d{4}-\d{2}-\d{2}$/.test(endedInput.value)) {
            return;
        }

        // The deadline fields below are only rendered for the distributed format.
        if (!isDistributed) {
            return;
        }

        // Registration closes on the last day of the tournament.
        if (registrationInput && !registrationInput.value) {
            registrationInput.value = endedInput.value;
        }

        const nextDay = addOneDay(endedInput.value);
        if (nextDay === null) {
            return;
        }

        if (resultsInput && !resultsInput.value) {
            resultsInput.value = nextDay;
        }
        if (detailsInput && !detailsInput.value) {
            detailsInput.value = nextDay;
        }
    });
}

/**
 * Returns the given YYYY-MM-DD date shifted by one day, or null when the input
 * is empty or malformed. Uses UTC to avoid time zone drift.
 *
 * @param {string} value
 * @returns {string|null}
 */
function addOneDay(value) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
        return null;
    }

    const date = new Date(`${value}T00:00:00Z`);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    date.setUTCDate(date.getUTCDate() + 1);

    return date.toISOString().slice(0, 10);
}

/**
 * @param {HTMLFormElement} form
 */
function initCustomQuestionsToggle(form) {
    const toggle = /** @type {HTMLInputElement|null} */ (document.getElementById('custom_questions_toggle'));
    const uniformGroup = document.getElementById('uniform-questions-group');
    const customGroup = document.getElementById('custom-questions-group');
    const toursInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="toursCount"]'));

    if (!toggle || !uniformGroup || !customGroup) {
        return;
    }

    toggle.addEventListener('change', () => {
        uniformGroup.hidden = toggle.checked;
        customGroup.hidden = !toggle.checked;
        if (toggle.checked) {
            rebuildCustomFields(form);
        }
    });

    toursInput?.addEventListener('change', () => {
        if (toggle.checked) {
            rebuildCustomFields(form);
        }
    });
}

/**
 * @param {HTMLFormElement} form
 */
function rebuildCustomFields(form) {
    const customGroup = /** @type {HTMLElement} */ (document.getElementById('custom-questions-group'));
    const toursInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="toursCount"]'));
    const toursCount = toursInput?.value ? parseInt(toursInput.value) : 0;

    // Preserve existing values
    const existingInputs = customGroup.querySelectorAll('input[name="questionsPerTourMap[]"]');
    const existingValues = Array.from(existingInputs).map(input => /** @type {HTMLInputElement} */ (input).value);

    // Get default value from uniform field
    const uniformInput = /** @type {HTMLInputElement|null} */ (form.querySelector('[name="questionsPerTour"]'));
    const defaultValue = uniformInput?.value || '';

    customGroup.innerHTML = '';
    for (let i = 0; i < toursCount; i++) {
        const value = existingValues[i] ?? defaultValue;
        const div = document.createElement('div');
        div.className = 'form-group custom-tour-questions';
        div.innerHTML = `<label>${trans('tournament.my.questions_in_tour', {'%tour%': i + 1})}</label>`
            + `<input type="number" name="questionsPerTourMap[]" min="1" max="50" step="1" value="${value}">`;
        customGroup.appendChild(div);
    }
}

/**
 * Collects the officials of a role as a list of objects: either an existing
 * player ({id}) or a brand new player described inline ({lastName, ...}).
 *
 * @param {string} role
 * @returns {Array<object>}
 */
function getOfficials(role) {
    const group = document.querySelector(`.officials-group[data-role="${role}"]`);
    if (!group) {
        return [];
    }

    return Array.from(group.querySelectorAll('.official-entry')).map(entry => {
        const el = /** @type {HTMLElement} */ (entry);
        if (el.dataset.newPlayer === '1') {
            return {
                id: null,
                lastName: el.dataset.lastName || null,
                firstName: el.dataset.firstName || null,
                patronymic: el.dataset.patronymic || null,
                townId: el.dataset.townId ? parseInt(el.dataset.townId) : null,
                townName: el.dataset.townName || null,
                countryId: el.dataset.countryId ? parseInt(el.dataset.countryId) : null,
            };
        }

        const hidden = /** @type {HTMLInputElement|null} */ (el.querySelector('input[type="hidden"]'));
        return { id: hidden ? parseInt(hidden.value) : null };
    });
}

function initTournamentActions() {
    document.addEventListener('click', (event) => {
        const submitBtn = /** @type {HTMLElement} */ (event.target).closest('[data-tournament-submit]');
        if (submitBtn) {
            buttonAction(
                `/my/tournaments/${/** @type {HTMLElement} */ (submitBtn).dataset.tournamentSubmit}/submit`,
                /** @type {HTMLButtonElement} */ (submitBtn),
            );
            return;
        }

        const publishBtn = /** @type {HTMLElement} */ (event.target).closest('[data-tournament-publish]');
        if (publishBtn) {
            buttonAction(
                `/my/tournaments/${/** @type {HTMLElement} */ (publishBtn).dataset.tournamentPublish}/publish`,
                /** @type {HTMLButtonElement} */ (publishBtn),
            );
            return;
        }

        const deleteBtn = /** @type {HTMLElement} */ (event.target).closest('[data-tournament-delete]');
        if (deleteBtn) {
            const confirmMessage = /** @type {HTMLElement} */ (deleteBtn).dataset.confirm || trans('tournament.my.delete_confirm');
            if (!confirm(confirmMessage)) {
                return;
            }
            buttonAction(
                `/my/tournaments/${/** @type {HTMLElement} */ (deleteBtn).dataset.tournamentDelete}/delete`,
                /** @type {HTMLButtonElement} */ (deleteBtn),
                { onSuccess: () => { window.location.href = '/my/tournaments'; } },
            );
            return;
        }

        const approveBtn = /** @type {HTMLElement} */ (event.target).closest('[data-tournament-approve]');
        if (approveBtn) {
            const id = /** @type {HTMLElement} */ (approveBtn).dataset.tournamentApprove || '';
            buttonAction(
                `/moderator/tournaments/${id}/approve`,
                /** @type {HTMLButtonElement} */ (approveBtn),
                { onSuccess: () => removeModerationCard(approveBtn) },
            );
            return;
        }

        const rejectBtn = /** @type {HTMLElement} */ (event.target).closest('[data-tournament-reject]');
        if (rejectBtn) {
            const id = /** @type {HTMLElement} */ (rejectBtn).dataset.tournamentReject || '';
            const commentInput = /** @type {HTMLInputElement|null} */ (document.querySelector(`[data-tournament-reject-comment="${id}"]`));
            const comment = commentInput ? commentInput.value.trim() : '';
            if (!comment) {
                alert(trans('moderator.reject_comment_required'));
                commentInput?.focus();
                return;
            }
            buttonAction(
                `/moderator/tournaments/${id}/reject`,
                /** @type {HTMLButtonElement} */ (rejectBtn),
                { data: {comment}, onSuccess: () => removeModerationCard(rejectBtn) },
            );
        }
    });
}

/**
 * @param {Element} btn
 */
function removeModerationCard(btn) {
    const card = btn.closest('.moderation-card');
    card?.remove();
    refreshMenuCounts();
    if (document.querySelectorAll('.moderation-card').length === 0) {
        const container = document.querySelector('h1')?.parentElement;
        if (container && !container.querySelector('.empty-state')) {
            const emptyState = document.createElement('p');
            emptyState.className = 'empty-state';
            emptyState.textContent = trans('moderator.no_tournament_claims_pending');
            container.appendChild(emptyState);
        }
    }
}

initTournamentActions();

document.addEventListener('turbo:load', () => {
    initTournamentCreateForm();
    initTournamentEditForm();
    initDocumentActions();
});

/** Mirrors the server-side limit in TournamentDocumentService. */
const MAX_DOCUMENT_SIZE_BYTES = 10 * 1024 * 1024;

function initDocumentActions() {
    document.querySelectorAll('[data-document-block]').forEach((block) => {
        initDocumentBlock(/** @type {HTMLElement} */ (block));
    });
}

/**
 * One block handles one kind of documents (closed or open), see data-visibility.
 *
 * @param {HTMLElement} block
 */
function initDocumentBlock(block) {
    const uploadBtn = /** @type {HTMLButtonElement|null} */ (block.querySelector('[data-document-upload]'));
    const fileInput = /** @type {HTMLInputElement|null} */ (block.querySelector('[data-document-file]'));
    const list = /** @type {HTMLElement|null} */ (block.querySelector('[data-document-list]'));
    const uploadGroup = /** @type {HTMLElement|null} */ (block.querySelector('[data-document-upload-group]'));
    const status = /** @type {HTMLElement|null} */ (block.querySelector('[data-document-status]'));

    if (!list) {
        return;
    }

    const tournamentId = block.dataset.tournamentId;
    const visibility = block.dataset.visibility ?? 'closed';
    const downloadBase = block.dataset.downloadBase;

    uploadBtn?.addEventListener('click', () => {
        const file = fileInput?.files?.[0];
        if (!file || !fileInput) {
            return;
        }

        if (file.size > MAX_DOCUMENT_SIZE_BYTES) {
            if (status) {
                showError(status, 'tournament.document.error.too_large');
            }
            return;
        }

        const formData = new FormData();
        formData.append('file', file);
        formData.append('visibility', visibility);

        uploadBtn.disabled = true;

        fetch(`/my/tournaments/${tournamentId}/documents`, {
            method: 'POST',
            body: formData,
        })
            .then(response => response.json()
                // The body is not JSON when a proxy or PHP rejects an oversized request before the app runs.
                .catch(() => ({error: response.status === 413 ? 'tournament.document.error.too_large' : null}))
                .then(body => ({ok: response.ok, body})))
            .then(({ok, body}) => {
                uploadBtn.disabled = false;
                if (ok) {
                    const entry = document.createElement('div');
                    entry.className = 'document-entry';
                    entry.dataset.documentId = String(body.document.id);
                    const linkAttributes = visibility === 'closed'
                        ? 'class="document-link package-link"'
                        : 'class="document-link" data-turbo="false"';
                    entry.innerHTML = `<a href="${downloadBase}${body.document.id}/download" ${linkAttributes}>${escapeHtml(body.document.originalName)}</a>`
                        + ` <span class="document-size">(${Math.round(body.document.size / 1024)} KB)</span>`
                        + ` <button type="button" class="btn-remove" data-document-delete="${body.document.id}">\u00d7</button>`;
                    list.appendChild(entry);
                    fileInput.value = '';
                    if (status) {
                        status.hidden = true;
                    }
                    if (uploadGroup && list.querySelectorAll('.document-entry').length >= 3) {
                        uploadGroup.hidden = true;
                    }
                } else {
                    if (status) {
                        showError(status, body.error);
                    }
                }
            })
            .catch(() => {
                uploadBtn.disabled = false;
                if (status) {
                    showError(status, null);
                }
            });
    });

    list.addEventListener('click', (event) => {
        const deleteBtn = /** @type {HTMLElement} */ (event.target).closest('[data-document-delete]');
        if (!deleteBtn) {
            return;
        }

        const documentId = /** @type {HTMLElement} */ (deleteBtn).dataset.documentDelete;
        fetch(`/my/tournaments/documents/${documentId}`, {method: 'DELETE'})
            .then(response => {
                if (response.ok) {
                    const entry = deleteBtn.closest('.document-entry');
                    entry?.remove();
                    if (uploadGroup) {
                        uploadGroup.hidden = false;
                    }
                }
            });
    });
}

/**
 * @param {string} text
 * @returns {string}
 */
function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}
