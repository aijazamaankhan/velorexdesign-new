<?php
require_once 'db.php';
require_once 'security-lib.php';
session_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(['error' => 'Invalid request method'], 405);
}

$identifier = strField($_POST, 'email', 150);
$password = isset($_POST['password']) && is_string($_POST['password']) ? $_POST['password'] : '';

// At most 8 failed admin logins per 15 minutes from one IP address.
if (count(rateLimitHits('admin-login', 900)) >= 8) {
    sec_log_brute_force($conn, $identifier);
}
rateLimitCheck('admin-login', 8, 900);

if ($identifier === '' || $password === '') {
    sendResponse(['error' => 'Username and password are required'], 422);
}

$stmt = $conn->prepare('SELECT id, email, password_hash, name FROM admins WHERE email = ? LIMIT 1');
$stmt->bind_param('s', $identifier);
$stmt->execute();
$result = $stmt->get_result();

$admin = $result->num_rows === 1 ? $result->fetch_assoc() : null;
// Verify against a dummy hash when the user is unknown so both cases take the
// same time and reveal nothing about which usernames exist.
$hash = $admin ? $admin['password_hash'] : '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
if (!password_verify($password, $hash) || !$admin) {
    rateLimitHit('admin-login', 900);
    sec_log_login_failed($conn, $identifier);
    sendResponse(['error' => 'Invalid username or password'], 401);
}

rateLimitClear('admin-login');
sec_log_login_success($conn, $admin['email']);
// New session id on login, so an id planted before login is useless afterwards.
session_regenerate_id(true);

$_SESSION['admin_id'] = $admin['id'];
$_SESSION['admin_email'] = $admin['email'];
$_SESSION['admin_name'] = $admin['name'];
$_SESSION['admin_login_at'] = time();

// Warn (do not block) when the password is short or a well-known one.
$common = ['owner1234', 'admin123', 'admin1234', 'password', 'password123', '12345678', '123456789', 'qwerty123', 'owner123'];
$weak = strlen($password) < 10 || in_array(strtolower($password), $common, true);

sendResponse([
    'success' => true,
    'weakPassword' => $weak,
    'expiresInHours' => ADMIN_SESSION_HOURS,
    'admin' => [
        'id' => $admin['id'],
        'name' => $admin['name'],
        'email' => $admin['email']
    ]
]);
?>
