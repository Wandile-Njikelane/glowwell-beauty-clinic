// assets/js/validate.js
// Client-side validation for the registration form (register.php).
// Shows a message under each field as soon as the user leaves it, and checks
// everything again on submit. register.php repeats every check on the server.
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('regForm');
    if (!form) return;

    // Each field with the rule it must pass; check() returns an error message or ''
    const rules = [
        {
            input: document.getElementById('r_name'),
            check: function (v) { return v.trim() === '' ? 'Please enter your full name.' : ''; }
        },
        {
            input: document.getElementById('r_email'),
            check: function (v) {
                return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim()) ? '' : 'Please enter a valid email address, e.g. name@example.com.';
            }
        },
        {
            input: document.getElementById('r_phone'),
            check: function (v) {
                return /^[0-9+\s-]{7,20}$/.test(v.trim()) ? '' : 'Please enter a valid phone number (7-20 digits; spaces, + and - allowed).';
            }
        },
        {
            input: document.getElementById('r_pass'),
            check: function (v) { return v.length < 8 ? 'Your password must be at least 8 characters.' : ''; }
        }
    ];

    // Shows (or clears) the message under one field
    function showFieldError(input, message) {
        let note = input.parentNode.querySelector('.field-error');
        if (!note) {
            note = document.createElement('small');
            note.className = 'field-error';
            note.setAttribute('aria-live', 'polite');
            input.after(note);
        }
        note.textContent = message;
        input.classList.toggle('invalid', message !== '');
        input.setAttribute('aria-invalid', message !== '' ? 'true' : 'false');
    }

    function validate(rule) {
        const message = rule.check(rule.input.value);
        showFieldError(rule.input, message);
        return message === '';
    }

    rules.forEach(function (rule) {
        // Check a field when the user leaves it...
        rule.input.addEventListener('blur', function () { validate(rule); });
        // ...and clear the message as soon as it becomes valid while typing
        rule.input.addEventListener('input', function () {
            if (rule.input.classList.contains('invalid')) validate(rule);
        });
    });

    form.addEventListener('submit', function (e) {
        let firstInvalid = null;
        rules.forEach(function (rule) {
            if (!validate(rule) && !firstInvalid) firstInvalid = rule.input;
        });
        if (firstInvalid) {
            e.preventDefault();
            firstInvalid.focus();
        }
    });
});
