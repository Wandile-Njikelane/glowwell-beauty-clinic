// assets/js/booking.js
// Booking form helpers (index.php and appointment-edit.php):
//  - when a service is chosen, only list the therapists who offer it
//  - when service, therapist and date are chosen, show the free start times as buttons
document.addEventListener('DOMContentLoaded', function () {
    const service = document.getElementById('service_id');
    const staff   = document.getElementById('staff_id');
    const date    = document.getElementById('appt_date');
    const time    = document.getElementById('appt_time');
    if (!service || !staff || !date || !time) return;

    const form      = time.closest('form');
    const api       = form.dataset.availabilityUrl || 'api/availability.php';
    const excludeId = form.dataset.excludeId || '';

    // Admin edit page only: the booking's own therapist may no longer offer the service.
    // The server marks that option data-legacy; it is kept when the list is refreshed below,
    // so the admin can leave the booking as it is (e.g. just mark it Completed).
    const legacyOption = staff.querySelector('option[data-legacy]');

    // Box under the time field that holds the free-time buttons
    const slotBox = document.createElement('div');
    slotBox.className = 'slot-box';
    slotBox.setAttribute('aria-live', 'polite');
    (time.closest('label') || time).after(slotBox);

    function showNote(text) {
        slotBox.innerHTML = '';
        const p = document.createElement('p');
        p.className = 'slot-note';
        p.textContent = text;
        slotBox.appendChild(p);
    }

    // Rebuild the therapist list for the chosen service
    function loadStaff() {
        if (!service.value) return;
        const keep = staff.value;
        fetch(api + '?action=staff&service_id=' + encodeURIComponent(service.value))
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.ok) return;
                staff.innerHTML = '<option value="">-- choose therapist --</option>';
                data.staff.forEach(function (s) {
                    const opt = document.createElement('option');
                    opt.value = s.staff_id;
                    opt.textContent = s.full_name;
                    staff.appendChild(opt);
                });
                if (legacyOption) {
                    staff.appendChild(legacyOption); // "(no longer offers this service)"
                }
                // Keep the previous choice if it is still in the list
                if (keep !== '' && Array.prototype.some.call(staff.options, function (o) { return String(o.value) === keep; })) {
                    staff.value = keep;
                }
                if (data.staff.length === 0 && !legacyOption) {
                    showNote('No therapist currently offers this service.');
                    return;
                }
                loadTimes();
            })
            .catch(function () { /* the server still validates on submit */ });
    }

    // Show the free start times for the chosen service, therapist and date
    function loadTimes() {
        if (!service.value || !staff.value || !date.value) {
            slotBox.innerHTML = '';
            return;
        }
        if (legacyOption && staff.value === legacyOption.value) {
            showNote('This therapist no longer offers this service. Leave the date and time as they are to keep the booking, '
                   + 'or choose another therapist to see their free times.');
            return;
        }
        showNote('Checking availability...');
        let url = api + '?action=times'
            + '&service_id=' + encodeURIComponent(service.value)
            + '&staff_id='   + encodeURIComponent(staff.value)
            + '&date='       + encodeURIComponent(date.value);
        if (excludeId) url += '&exclude_id=' + encodeURIComponent(excludeId);

        fetch(url)
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.ok) { showNote(data.message || 'Could not check availability.'); return; }
                if (data.times.length === 0) {
                    showNote('No free times on this day. Please try another date or therapist.');
                    return;
                }
                showNote('Free start times (click one to choose it):');
                data.times.forEach(function (t) {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'slot-btn';
                    btn.textContent = t;
                    if (time.value.slice(0, 5) === t) btn.classList.add('selected');
                    btn.addEventListener('click', function () {
                        time.value = t;
                        slotBox.querySelectorAll('.slot-btn').forEach(function (b) { b.classList.remove('selected'); });
                        btn.classList.add('selected');
                    });
                    slotBox.appendChild(btn);
                });
            })
            .catch(function () { showNote('Could not check availability right now.'); });
    }

    service.addEventListener('change', loadStaff);
    staff.addEventListener('change', loadTimes);
    date.addEventListener('change', loadTimes);

    if (service.value) loadStaff(); // e.g. the admin edit page opens with a service already set
});
