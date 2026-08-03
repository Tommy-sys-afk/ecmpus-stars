<?php
const SESSION_TIMEOUT_SECONDS = 300;

function mark_session_active(): void
{
    $_SESSION['last_activity'] = time();
}

function has_authenticated_session(): bool
{
    return !empty($_SESSION['admin_logged_in'])
        || !empty($_SESSION['lecturer_logged_in'])
        || !empty($_SESSION['hod_logged_in'])
        || !empty($_SESSION['admission_no'])
        || !empty($_SESSION['user_type']);
}

function enforce_session_timeout(string $login_path = 'login.php'): void
{
    if (!has_authenticated_session()) {
        return;
    }

    $last_activity = (int)($_SESSION['last_activity'] ?? time());

    if ((time() - $last_activity) > SESSION_TIMEOUT_SECONDS) {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        session_destroy();
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        header('Location: ' . $login_path . '?timeout=1');
        exit();
    }

    mark_session_active();
}
?>
