<?php
// contact.php — "Contact Us" for visitors and customers: clinic details, opening hours,
// services with prices, and a message form that is emailed to the clinic.
// Not shown to the admin (the admin is sent to the dashboard).
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/mailer.php';

if (($_SESSION['role'] ?? '') === 'admin') {
    header('Location: dashboard.php');
    exit;
}

// Clinic details (sample details for the assignment; change them here)
const CLINIC = [
    'address' => '12 Rose Avenue, Rosebank, Johannesburg, 2196',
    'phone'   => '011 555 0000',
    'email'   => 'info@glowwell.co.za',
];
const OPENING_HOURS = [
    'Monday – Friday' => '08:00 – 17:00',
    'Saturday'        => '08:00 – 17:00',
    'Sunday'          => 'Closed',
];
const TOPICS = ['Booking question', 'Prices and services', 'Feedback', 'Other'];

$services = $conn->query("SELECT name, category, price, duration_min, description FROM services ORDER BY category, name")
                 ->fetch_all(MYSQLI_ASSOC);

// Logged-in customers don't have to type their name and email again
$account = null;
if (!empty($_SESSION['user_id'])) {
    $stmt = $conn->prepare("SELECT full_name, email, phone FROM users WHERE user_id = ?");
    $uid = (int)$_SESSION['user_id'];
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
}

$errors = [];
$sent   = false;
$form   = [
    'name'    => $account['full_name'] ?? '',
    'email'   => $account['email'] ?? '',
    'phone'   => $account['phone'] ?? '',
    'topic'   => TOPICS[0],
    'message' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = [
        'name'    => trim($_POST['name'] ?? ''),
        'email'   => trim($_POST['email'] ?? ''),
        'phone'   => trim($_POST['phone'] ?? ''),
        'topic'   => in_array($_POST['topic'] ?? '', TOPICS, true) ? $_POST['topic'] : '',
        'message' => trim($_POST['message'] ?? ''),
    ];

    // Hidden "website" field: people never see it, spam bots fill it in. Pretend it worked.
    if (trim($_POST['website'] ?? '') !== '') {
        $sent = true;
    } else {
        if ($form['name'] === '' || strlen($form['name']) > 100) {
            $errors[] = 'Please enter your name.';
        }
        if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address so we can reply.';
        }
        if ($form['phone'] !== '' && !preg_match('/^[0-9+\s-]{7,20}$/', $form['phone'])) {
            $errors[] = 'Please enter a valid phone number, or leave it empty.';
        }
        if ($form['topic'] === '') {
            $errors[] = 'Please choose what your message is about.';
        }
        if (strlen($form['message']) < 10) {
            $errors[] = 'Please write a message of at least 10 characters.';
        } elseif (strlen($form['message']) > 2000) {
            $errors[] = 'Your message can be at most 2000 characters.';
        }

        if (!$errors) {
            send_notification(
                CLINIC['email'],
                'Website message: ' . $form['topic'],
                "New message from the GlowWell website\n\n"
                . "Name:  {$form['name']}\n"
                . "Email: {$form['email']}\n"
                . 'Phone: ' . ($form['phone'] !== '' ? $form['phone'] : '(not given)') . "\n"
                . 'Customer account: ' . ($account ? 'yes' : 'no') . "\n"
                . "Topic: {$form['topic']}\n\n"
                . $form['message'] . "\n"
            );
            $sent = true;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Contact Us - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<main class="container">
    <h1>Contact Us</h1>
    <p class="muted">Questions about a treatment, your booking or our prices? Get in touch, or <a href="index.php">book online</a>.</p>

    <div class="contact-grid">
        <section>
            <h2>Visit or call us</h2>
            <table class="details">
                <tr><th>Address</th><td><?= e(CLINIC['address']) ?></td></tr>
                <tr><th>Phone</th><td><a href="tel:<?= e(preg_replace('/\s+/', '', CLINIC['phone'])) ?>"><?= e(CLINIC['phone']) ?></a></td></tr>
                <tr><th>Email</th><td><a href="mailto:<?= e(CLINIC['email']) ?>"><?= e(CLINIC['email']) ?></a></td></tr>
            </table>

            <h2 class="section-gap">Opening hours</h2>
            <table class="details">
                <?php foreach (OPENING_HOURS as $days => $hours): ?>
                    <tr><th><?= e($days) ?></th><td><?= e($hours) ?></td></tr>
                <?php endforeach; ?>
            </table>
        </section>

        <section>
            <h2>Send us a message</h2>
            <?php if ($sent): ?>
                <p class="success">Thank you<?= $form['name'] !== '' ? ', ' . e($form['name']) : '' ?>. We've received your message and will reply by email within one working day.</p>
                <a class="btn secondary" href="contact.php">Send another message</a>
            <?php else: ?>
                <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>
                <form method="post" id="contactForm" novalidate>
                    <label>Your name <input name="name" id="c_name" value="<?= e($form['name']) ?>" maxlength="100" required></label>
                    <label>Email <input type="email" name="email" id="c_email" value="<?= e($form['email']) ?>" maxlength="120" required></label>
                    <label>Phone <small class="muted">(optional)</small> <input type="tel" name="phone" id="c_phone" value="<?= e($form['phone']) ?>" maxlength="20"></label>
                    <label>What is it about?
                        <select name="topic">
                            <?php foreach (TOPICS as $t): ?>
                                <option <?= $t === $form['topic'] ? 'selected' : '' ?>><?= e($t) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Message
                        <textarea name="message" id="c_message" rows="6" maxlength="2000" required><?= e($form['message']) ?></textarea>
                    </label>
                    <small class="muted" id="c_count">0 / 2000</small>
                    <?php // Spam trap: hidden from people, so it stays empty for real visitors ?>
                    <label class="trap" aria-hidden="true">Website <input name="website" tabindex="-1" autocomplete="off"></label>
                    <div><button class="btn">Send message</button></div>
                </form>
            <?php endif; ?>
        </section>
    </div>

    <h2 class="section-gap">Our services</h2>
    <div class="table-scroll">
    <table>
        <thead><tr><th>Service</th><th>Category</th><th>Duration</th><th>Price</th></tr></thead>
        <tbody>
        <?php foreach ($services as $s): ?>
            <tr>
                <td><strong><?= e($s['name']) ?></strong><br><small class="muted"><?= e((string)($s['description'] ?? '')) ?></small></td>
                <td><?= e($s['category']) ?></td>
                <td><?= (int)$s['duration_min'] ?> min</td>
                <td>R<?= number_format((float)$s['price'], 2) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</main>

<script>
// Character counter and checks before sending (the server checks everything again)
(function () {
    const form = document.getElementById('contactForm');
    if (!form) return;
    const message = document.getElementById('c_message'), count = document.getElementById('c_count');
    function updateCount() { count.textContent = message.value.length + ' / 2000'; }
    message.addEventListener('input', updateCount);
    updateCount();

    form.addEventListener('submit', function (e) {
        const errors = [];
        if (document.getElementById('c_name').value.trim() === '') errors.push('Please enter your name.');
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(document.getElementById('c_email').value.trim())) errors.push('Please enter a valid email address so we can reply.');
        const phone = document.getElementById('c_phone').value.trim();
        if (phone !== '' && !/^[0-9+\s-]{7,20}$/.test(phone)) errors.push('Please enter a valid phone number, or leave it empty.');
        if (message.value.trim().length < 10) errors.push('Please write a message of at least 10 characters.');
        if (errors.length) {
            e.preventDefault();
            alert(errors.join('\n'));
        }
    });
})();
</script>
</body>
</html>
