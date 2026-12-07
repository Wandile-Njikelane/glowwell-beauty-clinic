<?php
// includes/availability.php
// Shared booking rules, used by the booking API, the admin reschedule page
// and api/availability.php. A booking is only allowed when:
//   1. the therapist offers the service (staff_services),
//   2. the whole treatment fits inside one of the therapist's shifts (schedules),
//   3. it does not overlap another active (not cancelled) booking.

const SLOT_STEP_MIN = 30; // free start times are offered every 30 minutes

// "09:30" or "09:30:00" -> minutes since midnight (570)
function time_to_min(string $time): int {
    [$h, $m] = array_map('intval', explode(':', $time));
    return $h * 60 + $m;
}

// 570 -> "09:30"
function min_to_time(int $minutes): string {
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

// Service row (service_id, name, duration_min) or null if it doesn't exist
function get_service(mysqli $conn, int $serviceId): ?array {
    $stmt = $conn->prepare("SELECT service_id, name, duration_min FROM services WHERE service_id = ?");
    $stmt->bind_param('i', $serviceId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

// True when an active therapist is linked to the service
function staff_offers_service(mysqli $conn, int $staffId, int $serviceId): bool {
    $stmt = $conn->prepare(
        "SELECT 1
           FROM staff_services ss
           JOIN staff s ON s.staff_id = ss.staff_id
          WHERE ss.staff_id = ? AND ss.service_id = ? AND s.is_active = 1
          LIMIT 1"
    );
    $stmt->bind_param('ii', $staffId, $serviceId);
    $stmt->execute();
    return $stmt->get_result()->num_rows > 0;
}

// The therapist's shifts on a date, as [[startMin, endMin], ...]
function get_shifts(mysqli $conn, int $staffId, string $date): array {
    $stmt = $conn->prepare(
        "SELECT start_time, end_time FROM schedules
          WHERE staff_id = ? AND work_date = ?
          ORDER BY start_time"
    );
    $stmt->bind_param('is', $staffId, $date);
    $stmt->execute();
    $shifts = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $shifts[] = [time_to_min($row['start_time']), time_to_min($row['end_time'])];
    }
    return $shifts;
}

// Active bookings for the therapist on a date, as [[startMin, endMin], ...].
// $ignoreId skips one appointment (used when rescheduling it).
function get_busy_periods(mysqli $conn, int $staffId, string $date, int $ignoreId = 0): array {
    $stmt = $conn->prepare(
        "SELECT a.appt_time, s.duration_min
           FROM appointments a
           JOIN services s ON s.service_id = a.service_id
          WHERE a.staff_id = ? AND a.appt_date = ?
            AND a.status <> 'Cancelled'
            AND a.appointment_id <> ?"
    );
    $stmt->bind_param('isi', $staffId, $date, $ignoreId);
    $stmt->execute();
    $busy = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $start  = time_to_min($row['appt_time']);
        $busy[] = [$start, $start + (int)$row['duration_min']];
    }
    return $busy;
}

// Checks every booking rule. Returns null when the slot is free,
// otherwise a message that can be shown to the user.
function check_availability(mysqli $conn, int $staffId, int $serviceId, string $date, string $time, int $ignoreId = 0): ?string {
    $service = get_service($conn, $serviceId);
    if (!$service) {
        return 'The selected service could not be found.';
    }
    if (!staff_offers_service($conn, $staffId, $serviceId)) {
        return 'The selected therapist does not offer this service.';
    }

    $start = time_to_min($time);
    $end   = $start + (int)$service['duration_min'];

    if ($date === date('Y-m-d') && $start < time_to_min(date('H:i'))) {
        return 'That time has already passed today. Please choose a later time.';
    }

    // Rule 2: the whole treatment must fit inside one shift
    $shifts = get_shifts($conn, $staffId, $date);
    if (!$shifts) {
        return 'This therapist is not working on ' . date('l j F Y', strtotime($date)) . '. Please choose another date or therapist.';
    }
    $fits = false;
    foreach ($shifts as [$shiftStart, $shiftEnd]) {
        if ($start >= $shiftStart && $end <= $shiftEnd) {
            $fits = true;
            break;
        }
    }
    if (!$fits) {
        $hours = implode(', ', array_map(function ($s) {
            return min_to_time($s[0]) . '–' . min_to_time($s[1]);
        }, $shifts));
        return "This therapist works {$hours} on that day, and the {$service['duration_min']}-minute "
             . "{$service['name']} must finish within those hours. Please choose another time.";
    }

    // Rule 3: no overlap with another active booking.
    // Two bookings overlap when each one starts before the other one ends.
    foreach (get_busy_periods($conn, $staffId, $date, $ignoreId) as [$busyStart, $busyEnd]) {
        if ($start < $busyEnd && $end > $busyStart) {
            return 'This therapist already has a booking from ' . min_to_time($busyStart) . ' to '
                 . min_to_time($busyEnd) . '. Please choose another time or therapist.';
        }
    }

    return null;
}

// ---------- One upcoming booking per service, per customer ----------
// A customer may hold only one upcoming booking (Pending/Confirmed, not yet started) for each service.
// Cancelled and past bookings don't count, so a regular can still book the same service again later.

// Every service the customer has an upcoming booking for: service_id => ['appt_date', 'appt_time', 'appointment_id']
function upcoming_booked_services(mysqli $conn, int $userId): array {
    $stmt = $conn->prepare(
        "SELECT service_id, appointment_id, appt_date, appt_time
           FROM appointments
          WHERE user_id = ? AND status IN ('Pending', 'Confirmed')
            AND TIMESTAMP(appt_date, appt_time) > NOW()
          ORDER BY appt_date, appt_time"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $booked = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $booked[(int)$row['service_id']] ??= $row; // keep the soonest one per service
    }
    return $booked;
}

// Returns a message if the customer already has an upcoming booking for this service, otherwise null.
// $ignoreId skips one booking (the one being restored on the admin Edit page).
function duplicate_service_problem(mysqli $conn, int $userId, int $serviceId, int $ignoreId = 0): ?string {
    $booked = upcoming_booked_services($conn, $userId);
    if (!isset($booked[$serviceId]) || (int)$booked[$serviceId]['appointment_id'] === $ignoreId) {
        return null;
    }
    $service = get_service($conn, $serviceId);
    $when = date('D d M Y', strtotime($booked[$serviceId]['appt_date'])) . ' at ' . substr($booked[$serviceId]['appt_time'], 0, 5);
    return 'There is already an upcoming ' . ($service['name'] ?? 'booking for this service') . " booking on $when. "
         . 'Please choose a different service, or change or cancel that booking first.';
}

// Every free start time ("HH:MM") for this therapist, service and date,
// in SLOT_STEP_MIN steps. Used to show clickable times on the booking form.
function available_start_times(mysqli $conn, int $staffId, int $serviceId, string $date, int $ignoreId = 0): array {
    $service = get_service($conn, $serviceId);
    if (!$service || !staff_offers_service($conn, $staffId, $serviceId)) {
        return [];
    }
    $duration = (int)$service['duration_min'];
    $busy     = get_busy_periods($conn, $staffId, $date, $ignoreId);

    // Nothing earlier than "now" when booking for today
    $earliest = $date === date('Y-m-d') ? time_to_min(date('H:i')) : 0;

    $times = [];
    foreach (get_shifts($conn, $staffId, $date) as [$shiftStart, $shiftEnd]) {
        for ($start = $shiftStart; $start + $duration <= $shiftEnd; $start += SLOT_STEP_MIN) {
            if ($start < $earliest) {
                continue;
            }
            $end  = $start + $duration;
            $free = true;
            foreach ($busy as [$busyStart, $busyEnd]) {
                if ($start < $busyEnd && $end > $busyStart) {
                    $free = false;
                    break;
                }
            }
            if ($free) {
                $times[] = min_to_time($start);
            }
        }
    }
    return $times;
}
