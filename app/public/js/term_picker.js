// The semester picker on the Workload pages (views/components/term_picker.php):
// choosing a term reloads the page for it (?term=<id>). Without JS the
// form's Show button does the same.
(function () {
    'use strict';
    const select = document.getElementById('termSelect');
    if (select) {
        select.addEventListener('change', () => select.form.submit());
    }
})();
