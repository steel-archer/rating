// @ts-check
/**
 * Tooltips on touch screens.
 *
 * The [data-tooltip] hints are CSS ::after boxes shown on :hover, which touch
 * screens do not have. On such screens a tap toggles the .tooltip-open class
 * (styled in tooltip.css as a bar at the bottom of the screen); a tap
 * elsewhere, Escape or a Turbo visit closes it. Mouse users keep the hover.
 */
const touchScreen = window.matchMedia('(hover: none)');
const OPEN = 'tooltip-open';
/**
 * @param {Element|null} except
 */
function closeTooltips(except) {
    document.querySelectorAll(`.${OPEN}`).forEach((tooltip) => {
        if (tooltip !== except) {
            tooltip.classList.remove(OPEN);
        }
    });
}
document.addEventListener('click', (event) => {
    if (!touchScreen.matches) {
        return;
    }
    const tooltip = /** @type {HTMLElement} */ (event.target).closest('[data-tooltip]');
    if (!tooltip) {
        closeTooltips(null);
        return;
    }
    // A hint inside a label (format options) or a link must not pick the radio or navigate.
    event.preventDefault();
    closeTooltips(tooltip);
    tooltip.classList.toggle(OPEN);
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        closeTooltips(null);
    }
});
document.addEventListener('turbo:before-cache', () => closeTooltips(null));
