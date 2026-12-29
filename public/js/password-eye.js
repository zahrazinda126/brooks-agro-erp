/* An eye button inside every password box: press to see what you typed, press again to hide it. */
(function () {
    var OPEN = '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>';
    var SHUT = OPEN + '<path d="M4 4l16 16"/>';

    document.querySelectorAll('input[type="password"]').forEach(function (input) {
        var label = input.labels && input.labels[0] ? input.labels[0].textContent.replace('*', '').trim().toLowerCase() : 'password';
        var box = document.createElement('span');
        var eye = document.createElement('button');
        box.className = 'pass-box';
        eye.className = 'pass-eye';
        eye.type = 'button';
        input.parentNode.insertBefore(box, input);
        box.appendChild(input);
        box.appendChild(eye);

        function show(visible) {
            input.type = visible ? 'text' : 'password';
            eye.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true">' + (visible ? SHUT : OPEN) + '</svg>';
            eye.setAttribute('aria-label', (visible ? 'Hide ' : 'Show ') + label);
            eye.title = visible ? 'Hide' : 'Show';
        }

        // Keeps the cursor in the box while pressing the eye.
        eye.addEventListener('mousedown', function (event) { event.preventDefault(); });
        eye.addEventListener('click', function () { show(input.type === 'password'); });
        // Hidden again before sending, so the browser never remembers it as ordinary text.
        if (input.form) input.form.addEventListener('submit', function () { show(false); });
        show(false);
        if (input.autofocus) input.focus();
    });
})();
