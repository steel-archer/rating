// @ts-check
/**
 * Header navigation: the burger button (small screens) and the click-driven
 * dropdowns (hover does not exist on touch devices).
 *
 * Everything is delegated from the document, so it keeps working after Turbo
 * replaces the page body. The open state lives in aria-expanded / .open and is
 * styled in header.css.
 */
const NAV_TOGGLE = '[data-nav-toggle]';
const DROPDOWN = '.dropdown';
const DROPDOWN_TOGGLE = '.dropdown-toggle';
/**
 * @param {Element} toggle
 * @param {boolean} expanded
 */
function setNavExpanded(toggle, expanded) {
    toggle.setAttribute('aria-expanded', String(expanded));
}
/**
 * @param {Element} dropdown
 * @param {boolean} open
 */
function setDropdownOpen(dropdown, open) {
    dropdown.classList.toggle('open', open);
    dropdown.querySelector(DROPDOWN_TOGGLE)?.setAttribute('aria-expanded', String(open));
}
function closeDropdowns() {
    document.querySelectorAll(DROPDOWN).forEach(dropdown => setDropdownOpen(dropdown, false));
}
function closeNav() {
    document.querySelectorAll(NAV_TOGGLE).forEach(toggle => setNavExpanded(toggle, false));
}
document.addEventListener('click', (event) => {
    const target = /** @type {HTMLElement} */ (event.target);
    const navToggle = target.closest(NAV_TOGGLE);
    if (navToggle) {
        setNavExpanded(navToggle, navToggle.getAttribute('aria-expanded') !== 'true');
        return;
    }
    const dropdownToggle = target.closest(DROPDOWN_TOGGLE);
    if (dropdownToggle) {
        const dropdown = /** @type {Element} */ (dropdownToggle.closest(DROPDOWN));
        const willOpen = !dropdown.classList.contains('open');
        closeDropdowns();
        setDropdownOpen(dropdown, willOpen);
        return;
    }
    if (!target.closest(DROPDOWN)) {
        closeDropdowns();
    }
    if (!target.closest('header')) {
        closeNav();
    }
});
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
        return;
    }
    const openToggle = document.querySelector(`${NAV_TOGGLE}[aria-expanded="true"]`);
    closeDropdowns();
    closeNav();
    if (openToggle instanceof HTMLElement) {
        openToggle.focus();
    }
});
// Do not let Turbo cache the page with an open menu.
document.addEventListener('turbo:before-cache', () => {
    closeDropdowns();
    closeNav();
});
