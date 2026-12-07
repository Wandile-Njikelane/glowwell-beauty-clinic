<?php
// profile.php — logged-in users update their name, email and phone, or change their password.
// Changing the email or the password requires the current password.
require_once __DIR__ . '/includes/auth.php';
require_login();

$userId = (int)$_SESSION['user_id'];
$errors = [];

function load_user(mysqli $conn, int $userId): ?array {
    $stmt = $conn->prepare("SELECT full_name, email, phone, password_hash, created_at FROM users WHERE user_id = ?");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

$user = load_user($conn, $userId);
if (!$user) {
    // Account no longer exists: end the session
    session_destroy();
    header('Location: login.php');
    exit;
}

// Values shown in the details form (kept after a failed save)
$form = ['full_name' => $user['full_name'], 'email' => $user['email'], 'phone' => $user['phone']];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action'] ?? '';
    $current = $_POST['current_password'] ?? '';

    // ---------- Update details ----------
    if ($action === 'details') {
        $form = [
            'full_name' => trim($_POST['full_name'] ?? ''),
            'email'     => trim($_POST['email'] ?? ''),
            'phone'     => trim($_POST['phone'] ?? ''),
        ];
        $emailChanged = strcasecmp($form['email'], $user['email']) !== 0;

        if ($form['full_name'] === '') {
            $errors[] = 'Please enter your full name.';
        } elseif (strlen($form['full_name']) > 100) {
            $errors[] = 'Your name can be at most 100 characters.';
        }
        if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL) || strlen($form['email']) > 120) {
            $errors[] = 'Please enter a valid email address.';
        }
        if (!preg_match('/^[0-9+\s-]{7,20}$/', $form['phone'])) {
            $errors[] = 'Please enter a valid phone number (7-20 digits; spaces, + and - allowed).';
        }
        if (!$errors && $emailChanged) {
            if ($current === '') {
                $errors[] = 'Please enter your current password to change your email address.';
            } elseif (!password_verify($current, $user['password_hash'])) {
                $errors[] = 'Your current password is incorrect.';
            } else {
                $chk = $conn->prepare("SELECT 1 FROM users WHERE email = ? AND user_id <> ?");
                $chk->bind_param('si', $form['email'], $userId);
                $chk->execute();
                if ($chk->get_result()->num_rows > 0) {
                    $errors[] = 'That email address is already used by another account.';
                }
            }
        }

        if (!$errors) {
            if ($form['full_name'] === $user['full_name'] && !$emailChanged && $form['phone'] === $user['phone']) {
                set_flash('success', 'Nothing changed. Your details are up to date.');
            } else {
                $upd = $conn->prepare("UPDATE users SET full_name = ?, email = ?, phone = ? WHERE user_id = ?");
                $upd->bind_param('sssi', $form['full_name'], $form['email'], $form['phone'], $userId);
                try {
                    $upd->execute();
                    $_SESSION['full_name'] = $form['full_name']; // header shows the new name straight away
                    set_flash('success', 'Your details have been saved.');
                } catch (mysqli_sql_exception $e) {
                    error_log('Profile update failed: ' . $e->getMessage());
                    $errors[] = $e->getCode() === 1062
                        ? 'That email address is already used by another account.'
                        : 'Sorry, your details could not be saved. Please try again.';
                }
            }
            if (!$errors) {
                header('Location: profile.php');
                exit;
            }
        }
    }

    // ---------- Change password ----------
    if ($action === 'password') {
        $new     = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if ($current === '' || $new === '' || $confirm === '') {
            $errors[] = 'Please fill in all three password fields.';
        } elseif (!password_verify($current, $user['password_hash'])) {
            $errors[] = 'Your current password is incorrect.';
        } elseif (strlen($new) < 8) {
            $errors[] = 'Your new password must be at least 8 characters.';
        } elseif ($new !== $confirm) {
            $errors[] = 'The new passwords do not match.';
        } elseif (password_verify($new, $user['password_hash'])) {
            $errors[] = 'Your new password must be different from your current one.';
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $upd = $conn->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?");
            $upd->bind_param('si', $hash, $userId);
            $upd->execute();

            // Old reset links must stop working once the password changes
            $del = $conn->prepare("DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL");
            $del->bind_param('i', $userId);
            $del->execute();

            session_regenerate_id(true); // new session ID after a credential change
            set_flash('success', 'Your password has been changed.');
            header('Location: profile.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>My Profile - GlowWell</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css">
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>

<section class="card">
    <h2>My Profile</h2>

    <?php show_flash(); ?>
    <?php foreach ($errors as $err): ?><p class="error"><?= e($err) ?></p><?php endforeach; ?>

    <h3>Your details</h3>
    <form method="post" id="detailsForm" novalidate>
        <input type="hidden" name="action" value="details">
        <label>Full name <input name="full_name" id="p_name" value="<?= e($form['full_name']) ?>" maxlength="100" required></label>
        <label>Email <input type="email" name="email" id="p_email" value="<?= e($form['email']) ?>" maxlength="120" required
                            data-original="<?= e($user['email']) ?>"></label>
        <label>Phone <input type="tel" name="phone" id="p_phone" value="<?= e($form['phone']) ?>" maxlength="20" required></label>
        <label id="emailPwLabel" hidden>Current password <small class="muted">(needed to change your email)</small>
            <input type="password" name="current_password" id="p_current_email" autocomplete="current-password">
        </label>
        <button class="btn">Save details</button>
    </form>

    <h3 class="section-gap">Change password</h3>
    <form method="post" id="passwordForm" novalidate>
        <input type="hidden" name="action" value="password">
        <label>Current password <input type="password" name="current_password" id="pw_current" autocomplete="current-password" required></label>
        <label>New password <input type="password" name="new_password" id="pw_new" minlength="8" autocomplete="new-password" required></label>
        <label>Confirm new password <input type="password" name="confirm_password" id="pw_confirm" minlength="8" autocomplete="new-password" required></label>
        <p class="muted" id="pwHint">At least 8 characters.</p>
        <button class="btn">Change password</button>
    </form>
</section>

<script>
// Client-side checks for both forms (the server checks everything again)
(function () {
    function showErrors(form, messages) {
        let box = form.querySelector('.js-errors');
        if (!box) {
            box = document.createElement('div');
            box.className = 'js-errors';
            form.prepend(box);
        }
        box.innerHTML = '';
        messages.forEach(function (m) {
            const p = document.createElement('p');
            p.className = 'error';
            p.textContent = m;
            box.appendChild(p);
        });
    }

    // Details: only ask for the current password when the email changes
    const details = document.getElementById('detailsForm');
    const email = document.getElementById('p_email');
    const emailPw = document.getElementById('emailPwLabel');
    function toggleEmailPassword() {
        emailPw.hidden = email.value.trim().toLowerCase() === email.dataset.original.toLowerCase();
    }
    email.addEventListener('input', toggleEmailPassword);
    toggleEmailPassword();

    details.addEventListener('submit', function (e) {
        const errors = [];
        if (document.getElementById('p_name').value.trim() === '') errors.push('Please enter your full name.');
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) errors.push('Please enter a valid email address.');
        if (!/^[0-9+\s-]{7,20}$/.test(document.getElementById('p_phone').value.trim())) errors.push('Please enter a valid phone number.');
        if (!emailPw.hidden && document.getElementById('p_current_email').value === '') {
            errors.push('Please enter your current password to change your email address.');
        }
        if (errors.length) { e.preventDefault(); showErrors(details, errors); }
    });

    // Password: live hint while typing
    const pwForm = document.getElementById('passwordForm');
    const pwNew = document.getElementById('pw_new'), pwConfirm = document.getElementById('pw_confirm'), hint = document.getElementById('pwHint');
    function checkNew() {
        if (pwNew.value && pwNew.value.length < 8) { hint.textContent = 'At least 8 characters.'; return; }
        if (pwConfirm.value && pwNew.value !== pwConfirm.value) { hint.textContent = 'The new passwords do not match yet.'; return; }
        hint.textContent = pwNew.value ? 'Looks good.' : 'At least 8 characters.';
    }
    pwNew.addEventListener('input', checkNew);
    pwConfirm.addEventListener('input', checkNew);

    pwForm.addEventListener('submit', function (e) {
        const errors = [];
        if (!document.getElementById('pw_current').value) errors.push('Please enter your current password.');
        if (pwNew.value.length < 8) errors.push('Your new password must be at least 8 characters.');
        if (pwNew.value !== pwConfirm.value) errors.push('The new passwords do not match.');
        if (errors.length) { e.preventDefault(); showErrors(pwForm, errors); }
    });
})();
</script>
</body>
</html>
