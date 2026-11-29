<?php
// Login sessions (FR-01) -- cookie only has the session id, user id stays on the server

class Auth
{
    const ROLES = ['admin', 'front_desk', 'doctor', 'general_staff', 'pharmacist', 'cashier'];

    private static $user = null;
    private static $checked = false;

    // Only start a session if the browser already has our cookie
    public static function resumeSession()
    {
        if (isset($_COOKIE['BRIGIDSESSID'])) {
            self::startSession();
        }
    }

    public static function startSession()
    {
        if (session_status() == PHP_SESSION_ACTIVE) {
            return;
        }
        session_name('BRIGIDSESSID');
        session_set_cookie_params(['path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }

    public static function login($email, $password)
    {
        $row = DB::one('SELECT id, password_hash, is_active FROM users WHERE email = ?', [$email]);

        if (!$row || !password_verify($password, $row['password_hash'])) {
            throw new ApiError(401, 'INVALID_CREDENTIALS', 'Email or password is incorrect.');
        }
        if ($row['is_active'] != 1) {
            throw new ApiError(403, 'ACCOUNT_INACTIVE', 'This account is deactivated. Ask the admin.');
        }

        self::startSession();
        session_regenerate_id(true); // New session id on login so an old one cant be reused
        $_SESSION['user_id'] = $row['id'];
        $_SESSION['last_seen'] = time();

        self::$checked = false;
        return self::user();
    }

    public static function logout()
    {
        if (session_status() == PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            setcookie('BRIGIDSESSID', '', time() - 3600, '/');
            session_destroy();
        }
        self::$user = null;
        self::$checked = true;
    }

    // Logged in user or null. Loaded from db every request so deactivated accounts get kicked right away
    public static function user($recordActivity = true)
    {
        if (self::$checked) {
            return self::$user;
        }
        self::$checked = true;

        if (empty($_SESSION['user_id'])) {
            return null;
        }

        $idleLimit = Env::int('SESSION_IDLE_MINUTES', 120) * 60;
        if (time() - $_SESSION['last_seen'] > $idleLimit) {
            self::logout();
            return null;
        }
        if ($recordActivity) {
            $_SESSION['last_seen'] = time();
        }

        $row = DB::one('SELECT id, full_name, email, role, is_active FROM users WHERE id = ?', [$_SESSION['user_id']]);
        if (!$row || $row['is_active'] != 1) {
            self::logout();
            return null;
        }

        // Dont send password_hash
        $user = [
            'id' => (int) $row['id'],
            'full_name' => $row['full_name'],
            'email' => $row['email'],
            'role' => $row['role'],
        ];
        if ($row['role'] == 'doctor') {
            $doctor = DB::one('SELECT id FROM doctors WHERE user_id = ?', [$row['id']]);
            $user['doctor_id'] = $doctor ? (int) $doctor['id'] : null;
        }
        if ($row['role'] == 'general_staff') {
            $staff = DB::one('SELECT id FROM staff_profiles WHERE user_id = ?', [$row['id']]);
            $user['staff_profile_id'] = $staff ? (int) $staff['id'] : null;
        }

        self::$user = $user;
        return $user;
    }
}
