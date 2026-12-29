/* Daily attendance sheet: finding people on the page, and marking everyone left as present. */
(function () {
    var sheet = document.getElementById('attendanceSheet');
    var form = sheet && document.getElementById('attendanceForm');
    if (!form) return;
    var rows = Array.from(sheet.querySelectorAll('.att-row'));
    var search = sheet.querySelector('[data-att-search]');
    var department = sheet.querySelector('[data-att-department]');
    var rest = sheet.querySelector('[data-att-rest]');
    var none = sheet.querySelector('[data-att-none]');
    var changed = false;

    /* Only people on screen, so choosing a department marks that department. */
    function unmarked() {
        return rows.filter(function (row) { return !row.hidden && !row.querySelector('input:checked'); });
    }
    function refresh() {
        var words = search.value.trim().toLowerCase();
        rows.forEach(function (row) {
            row.hidden = row.dataset.find.indexOf(words) === -1 || (department.value !== '' && row.dataset.department !== department.value);
        });
        none.hidden = rows.some(function (row) { return !row.hidden; });
        if (rest) {
            var left = unmarked().length;
            rest.textContent = 'Mark the rest present (' + left + ')';
            rest.disabled = left === 0;
        }
    }

    search.addEventListener('input', refresh);
    department.addEventListener('change', refresh);
    sheet.addEventListener('change', function (event) { if (event.target.type === 'radio') { changed = true; refresh(); } });
    if (rest) rest.addEventListener('click', function () {
        unmarked().forEach(function (row) { row.querySelector('input[value="present"]').checked = true; });
        changed = true;
        refresh();
    });
    form.addEventListener('submit', function () { changed = false; });
    window.addEventListener('beforeunload', function (event) { if (changed) event.preventDefault(); });
    refresh();
})();
