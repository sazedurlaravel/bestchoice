{{-- Include once per page after any .credential-field blocks (see credential-field.blade.php). --}}
<script>
(function () {
    document.querySelectorAll('.credential-field').forEach(function (field) {
        var view = field.querySelector('.credential-view');
        var edit = field.querySelector('.credential-edit');
        var pending = field.querySelector('.credential-pending-delete');
        var input = field.querySelector('.credential-edit input');
        var clearFlag = field.querySelector('[data-credential-clear-flag]');
        var replaceBtn = field.querySelector('[data-credential-replace]');
        var deleteBtn = field.querySelector('[data-credential-delete]');
        var cancelBtn = field.querySelector('[data-credential-cancel]');
        var undoBtn = field.querySelector('[data-credential-undo]');

        function show(el) { if (el) { el.hidden = false; } }
        function hide(el) { if (el) { el.hidden = true; } }

        function showView() { show(view); hide(edit); hide(pending); }
        function showEdit() { hide(view); show(edit); hide(pending); if (input) { input.focus(); } }
        function showPendingDelete() { hide(view); hide(edit); show(pending); }

        if (replaceBtn) {
            replaceBtn.addEventListener('click', showEdit);
        }
        if (cancelBtn) {
            cancelBtn.addEventListener('click', function () {
                if (input) { input.value = ''; }
                showView();
            });
        }
        if (deleteBtn) {
            deleteBtn.addEventListener('click', function () {
                if (! window.confirm('Delete the saved value? This cannot be undone once you save.')) {
                    return;
                }
                if (clearFlag) { clearFlag.value = '1'; }
                if (input) { input.value = ''; }
                showPendingDelete();
            });
        }
        if (undoBtn) {
            undoBtn.addEventListener('click', function () {
                if (clearFlag) { clearFlag.value = '0'; }
                showView();
            });
        }
    });
})();
</script>
