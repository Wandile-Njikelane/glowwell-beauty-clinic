<?php
// api/availability.php
// Read-only JSON used by assets/js/booking.js:
//   ?action=staff&service_id=1                                -> therapists who offer the service
//   ?action=times&service_id=1&staff_id=2&date=2026-11-20     -> free start times on that day
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/availability.php';

header('Content-Type: application/json; charset=utf-8');

function json_out(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

$action    = $_GET['action'] ?? '';
$serviceId = filter_input(INPUT_GET, 'service_id', FILTER_VALIDATE_INT);

if (empty($serviceId)) {
    json_out(['ok' => false, 'message' => 'Please choose a service.'], 400);
}

if ($action === 'staff') {
    $stmt = $conn->prepare(
        "SELECT s.staff_id, s.full_name
           FROM staff s
           JOIN staff_services ss ON ss.staff_id = s.staff_id
          WHERE ss.service_id = ? AND s.is_active = 1
          ORDER BY s.full_name"
    );
    $stmt->bind_param('i', $serviceId);
    $stmt->execute();
    json_out(['ok' => true, 'staff' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
}

if ($action === 'times') {
    $staffId = filter_input(INPUT_GET, 'staff_id', FILTER_VALIDATE_INT);
    $date    = trim($_GET['date'] ?? '');

    if (empty($staffId)) {
        json_out(['ok' => false, 'message' => 'Please choose a therapist.'], 400);
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
        || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) {
        json_out(['ok' => false, 'message' => 'Please choose a valid date.'], 400);
    }
    if ($date < date('Y-m-d')) {
        json_out(['ok' => false, 'message' => 'Please choose today or a future date.'], 400);
    }

    // Only an admin rescheduling a booking may ignore that booking's own slot
    $ignoreId = 0;
    if (($_SESSION['role'] ?? '') === 'admin') {
        $ignoreId = (int)(filter_input(INPUT_GET, 'exclude_id', FILTER_VALIDATE_INT) ?: 0);
    }

    json_out(['ok' => true, 'times' => available_start_times($conn, $staffId, $serviceId, $date, $ignoreId)]);
}

json_out(['ok' => false, 'message' => 'Unknown action.'], 400);
