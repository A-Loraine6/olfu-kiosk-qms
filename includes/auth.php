<?php
require_once __DIR__ . '/request_validation.php';

session_name(SESSION_NAME);
$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

function rotateCsrfToken(): string
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['csrf_token_issued_at'] = time();
    return $_SESSION['csrf_token'];
}

if (empty($_SESSION['csrf_session_initialized'])) {
    $_SESSION['csrf_session_initialized'] = true;
    rotateCsrfToken();
}

function getCsrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        return rotateCsrfToken();
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(string $submitted): bool
{
    $stored = $_SESSION['csrf_token'] ?? '';
    return $stored !== '' && hash_equals($stored, $submitted);
}


function bindSessionFingerprint(): bool
{
    $fp = hash('sha256', ($_SERVER['HTTP_USER_AGENT'] ?? '') . ($_SERVER['REMOTE_ADDR'] ?? ''));

    if (!isset($_SESSION['fp'])) {
        $_SESSION['fp'] = $fp;
        return true;
    }

    $valid = hash_equals($_SESSION['fp'], $fp);
    if (!$valid) {
        logout();
    }
    return $valid;
}

function validateLoginInputs(string $csrf, string $email, string $password, $db): string
{
    if (!verifyCsrfToken($csrf)) {
        return 'Invalid request. Please refresh and try again.';
    }

    if (empty($email) || empty($password)) {
        return 'Please enter both email and password.';
    }

    return '';
}

function getLoginAttemptIdentifiers(string $email): array
{
    return [
        strtolower(trim($email)),
        'ip:' . trim((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0')),
    ];
}

function getLoginLockoutSeconds($db, array $identifiers): int
{
    $stmt = $db->prepare(
        'SELECT attempt_count, last_attempt_at
         FROM login_attempts
         WHERE identifier = ? LIMIT 1'
    );
    if (!$stmt) return 0;

    $remaining = 0;
    foreach ($identifiers as $identifier) {
        $stmt->bind_param('s', $identifier);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row || (int) $row['attempt_count'] < MAX_LOGIN_ATTEMPTS) continue;

        $elapsed = time() - strtotime($row['last_attempt_at']);
        if ($elapsed < LOCKOUT_WINDOW) {
            $remaining = max($remaining, LOCKOUT_WINDOW - $elapsed);
        }
    }
    $stmt->close();
    return $remaining;
}

function recordLoginFailure($db, array $identifiers): int
{
    $cutoff = date('Y-m-d H:i:s', time() - LOCKOUT_WINDOW);
    $upsert = $db->prepare(
        'INSERT INTO login_attempts (identifier, attempt_count, last_attempt_at)
         VALUES (?, 1, NOW())
         ON DUPLICATE KEY UPDATE
            attempt_count = IF(last_attempt_at < ?, 1, attempt_count + 1),
            last_attempt_at = NOW()'
    );
    $countStmt = $db->prepare('SELECT attempt_count FROM login_attempts WHERE identifier = ? LIMIT 1');
    if (!$upsert || !$countStmt) {
        if ($upsert) $upsert->close();
        if ($countStmt) $countStmt->close();
        return 0;
    }

    $highest = 0;
    foreach ($identifiers as $identifier) {
        $upsert->bind_param('ss', $identifier, $cutoff);
        $upsert->execute();
        $countStmt->bind_param('s', $identifier);
        $countStmt->execute();
        $row = $countStmt->get_result()->fetch_assoc();
        $highest = max($highest, (int) ($row['attempt_count'] ?? 0));
    }
    $countStmt->close();
    $upsert->close();
    return $highest;
}

function resetLoginAttempts($db, array $identifiers): void
{
    $stmt = $db->prepare('DELETE FROM login_attempts WHERE identifier = ?');
    if (!$stmt) return;
    foreach ($identifiers as $identifier) {
        $stmt->bind_param('s', $identifier);
        $stmt->execute();
    }
    $stmt->close();
}

function login($db, string $email, string $password, string $csrf): array
{
    $inputError = validateLoginInputs($csrf, $email, $password, $db);
    if ($inputError !== '') {
        return ['success' => false, 'message' => $inputError];
    }

    $identifiers = getLoginAttemptIdentifiers($email);
    $lockoutSeconds = getLoginLockoutSeconds($db, $identifiers);
    if ($lockoutSeconds > 0) {
        logFailedLogin($db, 'Login blocked by rate limit.');
        return ['success' => false, 'message' => 'Too many failed attempts. Please try again in ' . (int) ceil($lockoutSeconds / 60) . ' minutes.'];
    }

    $user = fetchUserByEmail($db, $email);

    if (!$user || !password_verify($password, $user['password'])) {
        $attemptCount = recordLoginFailure($db, $identifiers);
        logFailedLogin($db, 'Invalid credentials.');
        if ($attemptCount >= MAX_LOGIN_ATTEMPTS) {
            logFailedLogin($db, 'Repeated login failures triggered a lockout.');
        }
        return ['success' => false, 'message' => 'Invalid email or password.'];
    }

    if (!$user['is_active']) {
        $attemptCount = recordLoginFailure($db, $identifiers);
        logFailedLogin($db, 'Login rejected: account is inactive.', (int) $user['id']);
        if ($attemptCount >= MAX_LOGIN_ATTEMPTS) {
            logFailedLogin($db, 'Repeated login failures triggered a lockout.', (int) $user['id']);
        }
        return ['success' => false, 'message' => 'Your account has been deactivated. Please contact your administrator.'];
    }

    resetLoginAttempts($db, $identifiers);
    rehashPasswordIfNeeded($db, $user, $password);

    establishSession($user);

    logActivity(
        $db,
        'LOGIN',
        'user',
        $user['id'],
        'User logged in successfully'
    );

    return ['success' => true, 'message' => ''];
}

function fetchUserByEmail($db, string $email): ?array
{
    $stmt = $db->prepare(
        "SELECT id, full_name, email, password, role, role_id, office_id, window_number, is_active, must_change_password
            FROM users WHERE email = ? LIMIT 1"
    );

    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('s', $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $user ?: null;
}

function rehashPasswordIfNeeded($db, array $user, string $plainPassword): void
{
    $algo    = (int) PASSWORD_HASH_ALGO;
    $options = defined('PASSWORD_HASH_OPTIONS') ? (array) PASSWORD_HASH_OPTIONS : ['cost' => 12];

    if (!password_needs_rehash($user['password'], $algo, $options)) {
        return;
    }

    $newHash = hashPassword($plainPassword);
    $stmt    = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
    if ($stmt) {
        $stmt->bind_param('si', $newHash, $user['id']);
        $stmt->execute();
        $stmt->close();
    }
}

function establishSession(array $user): void
{
    session_regenerate_id(true);

    $_SESSION['user_id']       = $user['id'];
    $_SESSION['full_name']     = $user['full_name'];
    $_SESSION['email']         = $user['email'];
    $_SESSION['role']          = $user['role'];
    $_SESSION['role_id']       = $user['role_id'];
    $_SESSION['office_id']     = $user['office_id'] ?? null;
    $_SESSION['window_number'] = $user['window_number'] ?? null;
    $_SESSION['must_change_password'] = (bool) ($user['must_change_password'] ?? false);
    $_SESSION['login_time']    = time();
    $_SESSION['last_activity'] = time();

    $_SESSION['permissions']   = fetchPermissionsForRole($user['role_id']);

    bindSessionFingerprint();
    rotateCsrfToken();
}

function fetchPermissionsForRole(?int $roleId): array
{
    if (!$roleId) return [];

    global $db;
    $stmt = $db->prepare("
        SELECT p.key
        FROM role_permissions rp
        JOIN permissions p ON p.id = rp.permission_id
        WHERE rp.role_id = ?
    ");
    if (!$stmt) return [];

    $stmt->bind_param('i', $roleId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return array_column($rows, 'key');
}

function validateRegistrationInputs(
    string $csrf,
    string $full_name,
    string $email,
    string $password,
    string $confirm_password
): string {
    if (!verifyCsrfToken($csrf)) {
        return 'Invalid request. Please refresh and try again.';
    }

    if (validFullName($full_name) === null) {
        return 'Full name must be 3 to 100 characters and use only letters, spaces, periods, hyphens, or apostrophes.';
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
        return 'Please enter a valid email address.';
    }

    if (mb_strlen($password) < 8) {
        return 'Password must be at least 8 characters long.';
    }

    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[\d\W]/', $password)) {
        return 'Password must contain at least one letter and one number or symbol.';
    }

    if ($password !== $confirm_password) {
        return 'Passwords do not match.';
    }

    return '';
}

function register($db, string $full_name, string $email, string $password, string $confirm_password, string $csrf): array
{
    $full_name = trim($full_name);
    $email     = strtolower(trim($email));

    $inputError = validateRegistrationInputs($csrf, $full_name, $email, $password, $confirm_password);
    if ($inputError !== '') {
        return ['success' => false, 'message' => $inputError];
    }

    $full_name = validFullName($full_name) ?? $full_name;
    $dbError = insertNewUser($db, $full_name, $email, $password);
    if ($dbError !== '') {
        return ['success' => false, 'message' => $dbError];
    }

    return ['success' => true, 'message' => 'Account created! You can now sign in.'];
}

function insertNewUser($db, string $full_name, string $email, string $password): string
{
    $checkStmt = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    if (!$checkStmt) {
        return 'A database error occurred.';
    }

    $checkStmt->bind_param('s', $email);
    $checkStmt->execute();
    $checkStmt->store_result();
    $exists = $checkStmt->num_rows > 0;
    $checkStmt->close();

    if ($exists) {
        return 'That email is already registered. Please sign in instead.';
    }

    $hashed   = hashPassword($password);
    $insStmt  = $db->prepare(
        "INSERT INTO users (full_name, email, password, role) VALUES (?, ?, ?, 'admin')"
    );

    if (!$insStmt) {
        return 'A database error occurred.';
    }

    $insStmt->bind_param('sss', $full_name, $email, $hashed);
    $ok = $insStmt->execute();
    $insStmt->close();

    return $ok ? '' : 'Registration failed. Please try again.';
}

function logout(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
                'path'     => $p['path'],
                'domain'   => $p['domain'],
                'secure'   => true,
                'httponly' => true,
                'samesite' => 'Lax',
            ]
        );
    }

    session_destroy();
}

function isLoggedIn(): bool
{
    if (empty($_SESSION['user_id'])) {
        return false;
    }

    if (!bindSessionFingerprint()) {
        return false;
    }

    $absoluteTimeout = (int) SESSION_TIMEOUT;
    $absoluteTimedOut = isset($_SESSION['login_time']) && (time() - $_SESSION['login_time']) > $absoluteTimeout;

    $inactivityTimeout = (int) SESSION_TIMEOUT;
    $inactivityTimedOut = isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $inactivityTimeout;

    if ($absoluteTimedOut || $inactivityTimedOut) {
        logout();
        return false;
    }

    $scriptPath = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    if (
        !empty($_SESSION['must_change_password'])
        && !str_ends_with($scriptPath, '/profile.php')
        && !str_contains($scriptPath, '/api/')
    ) {
        header('Location: ' . BASE_URL . 'profile.php?section=security');
        exit;
    }

    $_SESSION['last_activity'] = time();
    return true;
}

function getCurrentUser(): ?array
{
    if (!isLoggedIn()) {
        return null;
    }

    return [
        'id'        => (int) $_SESSION['user_id'],
        'full_name' => $_SESSION['full_name'],
        'email'     => $_SESSION['email'],
        'role'      => $_SESSION['role'],
        'office_id' => isset($_SESSION['office_id']) ? (int) $_SESSION['office_id'] : null,
        'window_number' => isset($_SESSION['window_number']) ? (int) $_SESSION['window_number'] : null,
        'role_id'     => isset($_SESSION['role_id']) ? (int) $_SESSION['role_id'] : null,
        'must_change_password' => !empty($_SESSION['must_change_password']),
        'permissions' => $_SESSION['permissions'] ?? [],
    ];
}

function hasPermission(string $key): bool
{
    if (($_SESSION['role_id'] ?? null) === 1 || ($_SESSION['role'] ?? '') === 'admin') {
        return true;
    }
    return in_array($key, $_SESSION['permissions'] ?? [], true);
}

if (!function_exists('e')) {
    function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

function hashPassword(string $password): string
{
    $algo    = defined('PASSWORD_HASH_ALGO')    ? (int) PASSWORD_HASH_ALGO    : PASSWORD_BCRYPT;
    $options = defined('PASSWORD_HASH_OPTIONS') ? (array) PASSWORD_HASH_OPTIONS : ['cost' => 12];

    return password_hash($password, $algo, $options);
}
