/* Save only a reviewed, non-secret configuration URL in this browser tab. */
(function () {
    'use strict';
    const wizard = document.querySelector('.blmf-fusion .blmf-integration-wizard, .blmf-fusion .blmf-integration-resume-source');
    if (!wizard) {
        return;
    }
    const key = wizard.getAttribute('data-blmf-resume-key');
    const base = wizard.getAttribute('data-blmf-admin-url');
    const current = wizard.getAttribute('data-blmf-resume-url');
    const resume = wizard.querySelector('.blmf-integration-resume');
    const allowed = new Set(['page', 'blmf_view', 'blmf_integration_review', 'blmf_integration_product', 'blmf_integration_platform', 'blmf_integration_prefix', 'blmf_integration_domain', 'blmf_integration_scope', 'blmf_integration_interval', 'blmf_integration_license']);
    function valid(value) {
        if (!value || value.length > 2000) {
            return false;
        }
        const url = new URL(value);
        const admin = new URL(base);
        if (url.origin !== admin.origin || url.pathname !== admin.pathname || url.username || url.password || url.searchParams.get('page') !== 'blmf' || url.searchParams.get('blmf_view') !== 'integration' || url.searchParams.get('blmf_integration_review') !== '1') {
            return false;
        }
        return Array.from(url.searchParams.keys()).every(function (name) { return allowed.has(name); }) && ['#blmf-integration-review-title', '#blmf-integration-verify'].includes(url.hash);
    }
    try {
        if (current && valid(current)) {
            window.sessionStorage.setItem(key, current);
        } else if (resume) {
            const previous = window.sessionStorage.getItem(key);
            if (valid(previous)) {
                resume.querySelector('a').href = previous;
                resume.hidden = false;
            }
        }
    } catch (error) {
        // Tab storage may be blocked. Explicit review and receipt links still work.
    }
}());
