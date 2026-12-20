/* Copy reviewed examples and track temporary developer confirmations. No network; only non-secret checklist booleans in tab storage. */
(function () {
    'use strict';
    const wizard = document.querySelector('.blmf-fusion .blmf-integration-wizard');
    if (!wizard) {
        return;
    }
    const checklist = wizard.querySelector('.blmf-integration-checklist');
    const checklistStatus = wizard.querySelector('.blmf-integration-checklist-status');
    if (checklist && checklistStatus) {
        const boxes = Array.from(checklist.querySelectorAll('input[type="checkbox"]'));
        const key = 'blmf-integration-checklist-' + checklist.getAttribute('data-blmf-checklist-key');
        const reset = wizard.querySelector('.blmf-integration-checklist-reset');
        function announce() {
            checklistStatus.textContent = boxes.length && boxes.every(function (box) {
                return box.checked;
            }) ? checklistStatus.getAttribute('data-blmf-complete') : '';
        }
        function save() {
            try {
                window.sessionStorage.setItem(key, JSON.stringify(boxes.map(function (box) { return box.checked; })));
            } catch (error) {
                // Storage may be disabled; confirmations still work on this page.
            }
            announce();
        }
        try {
            const previous = JSON.parse(window.sessionStorage.getItem(key));
            if (Array.isArray(previous) && previous.length === boxes.length) {
                boxes.forEach(function (box, index) { box.checked = previous[index] === true; });
            }
        } catch (error) {
            // No saved checklist or unavailable storage.
        }
        announce();
        checklist.addEventListener('change', save);
        if (reset) {
            reset.hidden = false;
            reset.addEventListener('click', function () {
                boxes.forEach(function (box) { box.checked = false; });
                save();
            });
        }
    }
    if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
        return;
    }
    const status = wizard.querySelector('.blmf-integration-copy-status');
    if (!status) {
        return;
    }
    wizard.querySelectorAll('.blmf-integration-copy').forEach(function (button) {
        const id = button.getAttribute('data-blmf-copy');
        if (!['blmf-integration-loader', 'blmf-integration-guard', 'blmf-integration-rest', 'blmf-integration-ajax', 'blmf-integration-cron'].includes(id)) {
            return;
        }
        const code = wizard.querySelector('#' + id);
        if (!code) {
            return;
        }
        const label = button.textContent;
        let timer;
        button.hidden = false;
        button.addEventListener('click', async function () {
            clearTimeout(timer);
            status.textContent = '';
            button.textContent = label;
            try {
                await navigator.clipboard.writeText(code.textContent);
                button.textContent = status.getAttribute('data-blmf-copied-label');
                status.textContent = status.getAttribute('data-blmf-copied');
            } catch (error) {
                status.textContent = status.getAttribute('data-blmf-copy-failed');
            }
            timer = setTimeout(function () {
                button.textContent = label;
            }, 2000);
        });
    });
}());
