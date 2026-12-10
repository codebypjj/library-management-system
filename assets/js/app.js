/* Library Management System - shared behaviour (no framework). */
(function () {
    'use strict';

    document.documentElement.classList.add('js');

    /* ---- Mobile navigation ---- */
    var body = document.body;
    var menuBtn = document.querySelector('[data-nav-toggle]');
    var overlay = document.querySelector('.sidebar-overlay');

    function setNav(open) {
        body.classList.toggle('nav-open', open);
        if (menuBtn) { menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    }

    if (menuBtn) {
        menuBtn.addEventListener('click', function () { setNav(!body.classList.contains('nav-open')); });
    }
    if (overlay) { overlay.addEventListener('click', function () { setNav(false); }); }
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') { setNav(false); }
    });

    /* ---- Confirmation dialogs for destructive actions ----
       Usage: <form data-confirm="Archive this book?" data-confirm-title="Archive book"
                    data-confirm-button="Archive"> ... </form>
       The form still submits normally, so CSRF tokens and POST fields are untouched.
       Without <dialog> support it falls back to window.confirm(). */
    var forms = document.querySelectorAll('form[data-confirm]');
    var dlg = null;

    function buildDialog() {
        dlg = document.createElement('dialog');
        dlg.className = 'modal';
        dlg.innerHTML =
            '<div class="modal-body"><h2></h2><p></p></div>' +
            '<div class="modal-actions">' +
            '<button type="button" class="btn btn-secondary" data-cancel>Cancel</button>' +
            '<button type="button" class="btn btn-danger" data-ok>Confirm</button></div>';
        document.body.appendChild(dlg);
        return dlg;
    }

    /* Submit the form after confirmation while keeping the clicked button's
       name/value (some forms send their action through the button itself). */
    function submitConfirmed(form, submitter) {
        form.dataset.confirmed = '1';
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(submitter || undefined);
            return;
        }
        if (submitter && submitter.name) {
            var hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = submitter.name;
            hidden.value = submitter.value;
            form.appendChild(hidden);
        }
        form.submit();
    }

    Array.prototype.forEach.call(forms, function (form) {
        form.addEventListener('submit', function (ev) {
            if (form.dataset.confirmed === '1') { return; }
            ev.preventDefault();
            var submitter = ev.submitter || null;

            var message = form.getAttribute('data-confirm');
            if (typeof HTMLDialogElement === 'undefined') {
                if (window.confirm(message)) { submitConfirmed(form, submitter); }
                return;
            }

            var d = dlg || buildDialog();
            d.querySelector('h2').textContent = form.getAttribute('data-confirm-title') || 'Please confirm';
            d.querySelector('p').textContent = message;
            d.querySelector('[data-ok]').textContent = form.getAttribute('data-confirm-button') || 'Confirm';
            d.querySelector('[data-ok]').className = 'btn ' + (form.getAttribute('data-confirm-tone') === 'primary' ? '' : 'btn-danger');

            var ok = d.querySelector('[data-ok]');
            var cancel = d.querySelector('[data-cancel]');
            function close() { d.close(); ok.onclick = null; cancel.onclick = null; }
            cancel.onclick = close;
            ok.onclick = function () { close(); submitConfirmed(form, submitter); };
            d.showModal();
        });
    });

    /* ---- Prevent accidental double submits ---- */
    document.addEventListener('submit', function (ev) {
        var form = ev.target;
        if (ev.defaultPrevented || !(form instanceof HTMLFormElement)) { return; }
        if (form.method.toLowerCase() !== 'post') { return; }
        window.setTimeout(function () {
            Array.prototype.forEach.call(form.querySelectorAll('button[type="submit"]'), function (b) {
                b.disabled = true;
            });
        }, 0);
    });

    /* Re-enable buttons if the page is restored from the back/forward cache. */
    window.addEventListener('pageshow', function (ev) {
        if (!ev.persisted) { return; }
        Array.prototype.forEach.call(document.querySelectorAll('button[type="submit"]:disabled'), function (b) {
            b.disabled = false;
        });
        Array.prototype.forEach.call(document.querySelectorAll('form[data-confirmed]'), function (f) {
            delete f.dataset.confirmed;
        });
    });
})();
