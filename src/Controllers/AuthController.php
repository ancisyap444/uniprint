<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;
use UniPrint\Core\Jwt;
use UniPrint\Core\Request;
use UniPrint\Core\Response;
use UniPrint\Core\Validator;
use UniPrint\Middleware\AuthMiddleware;
use UniPrint\Services\Audit;
use UniPrint\Services\GoogleAuth;
use UniPrint\Services\Sessions;

/** /api/auth/* — register, login (all roles), Google sign-in, refresh, logout, current user, signed-in devices. */
final class AuthController
{
    private const MAX_FAILED = 5;
    private const LOCK_MINUTES = 10;

    /** POST /api/auth/register  -> 201 { token, user } */
    public function register(Request $r): Response
    {
        $d = Validator::check($r->body(), [
            'name'       => 'required|string|min:2|max:100',
            'email'      => 'required|email|max:160',
            'password'   => 'required|string|min:8|max:72',
            'student_no' => 'string|max:20',
            'department' => 'string|max:60',
        ]);
        $email = strtolower($d['email']);

        if (Database::value('SELECT id FROM users WHERE email = ?', [$email])) {
            throw new ApiException(409, 'email_taken', 'An account with this email already exists. Try signing in.', ['email' => 'This email is already registered.']);
        }

        $id = Database::insert('users', [
            'role' => 'student',
            'name' => $d['name'],
            'email' => $email,
            'password_hash' => password_hash($d['password'], PASSWORD_BCRYPT),
            'student_no' => $d['student_no'] ?? null,
            'department' => $d['department'] ?? null,
            'last_login_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->session($id, $r, 201);
    }

    /** POST /api/auth/login  -> 200 { token, user }  |  401 wrong password  |  429 locked */
    public function login(Request $r): Response
    {
        $d = Validator::check($r->body(), [
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);
        $email = strtolower($d['email']);
        $ip = $r->ip();

        $failures = (int) Database::value(
            'SELECT COUNT(*) FROM login_attempts WHERE identifier = ? AND ip = ? AND attempted_at > NOW() - INTERVAL ' . self::LOCK_MINUTES . ' MINUTE',
            [$email, $ip]
        );
        if ($failures >= self::MAX_FAILED) {
            throw ApiException::tooMany('Too many wrong passwords. Please wait ' . self::LOCK_MINUTES . ' minutes and try again.');
        }

        $user = Database::one('SELECT id, password_hash FROM users WHERE email = ?', [$email]);
        if (!$user || !$user['password_hash'] || !password_verify($d['password'], $user['password_hash'])) {
            Database::insert('login_attempts', ['identifier' => $email, 'ip' => $ip]);
            $left = self::MAX_FAILED - $failures - 1;
            throw ApiException::unauthorized('Incorrect email or password.' . ($left > 0 && $left <= 2 ? " $left attempt(s) left." : ''));
        }

        Database::query('DELETE FROM login_attempts WHERE identifier = ? AND ip = ?', [$email, $ip]);
        Database::update('users', ['last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [$user['id']]);
        return $this->session((int) $user['id'], $r);
    }

    /** POST /api/auth/google  { credential }  -> 200 { token, user } */
    public function google(Request $r): Response
    {
        $d = Validator::check($r->body(), ['credential' => 'required|string']);
        $info = GoogleAuth::verify($d['credential']);
        $email = strtolower($info['email']);

        $user = Database::one('SELECT id FROM users WHERE google_sub = ? OR email = ? ORDER BY google_sub IS NULL LIMIT 1', [$info['sub'], $email]);
        if ($user) {
            Database::update('users', ['google_sub' => $info['sub'], 'last_login_at' => date('Y-m-d H:i:s')], 'id = ?', [$user['id']]);
            $id = (int) $user['id'];
        } else {
            // USC emails look like 21012345@usc.edu.ph: use the digits as the student number.
            $studentNo = preg_match('/^(\d{6,12})@usc\.edu\.ph$/', $email, $m) ? $m[1] : null;
            $id = Database::insert('users', [
                'role' => 'student',
                'name' => $info['name'] ?? explode('@', $email)[0],
                'email' => $email,
                'google_sub' => $info['sub'],
                'student_no' => $studentNo,
                'last_login_at' => date('Y-m-d H:i:s'),
            ]);
        }
        return $this->session($id, $r);
    }

    /** GET /api/auth/me */
    public function me(Request $r): array
    {
        $user = self::userById($r->userId());
        if (!$user) {
            throw ApiException::unauthorized('This account no longer exists.');
        }
        return ['user' => $user];
    }

    /** PATCH /api/auth/me — update profile fields */
    public function updateMe(Request $r): array
    {
        $d = Validator::check($r->body(), [
            'name'       => 'string|min:2|max:100',
            'student_no' => 'string|max:20',
            'department' => 'string|max:60',
        ]);
        if ($d) {
            Database::update('users', $d, 'id = ?', [$r->userId()]);
        }
        return ['user' => self::userById($r->userId())];
    }

    /** POST /api/auth/refresh — uses the httpOnly refresh cookie; returns a new access token and rotates the refresh token. */
    public function refresh(Request $r): Response
    {
        AuthMiddleware::checkOrigin($r);
        return Sessions::refresh($r);
    }

    /** POST /api/auth/logout — ends this session on the server and clears the cookies. */
    public function logout(Request $r): Response
    {
        $sid = null;
        $bearer = $r->bearerToken();
        $token = $bearer ?? $r->cookie(Sessions::ACCESS_COOKIE);
        if ($bearer === null) {
            AuthMiddleware::checkOrigin($r);
        }
        if ($token !== null) {
            try {
                $sid = (int) (Jwt::decode($token)['sid'] ?? 0) ?: null;
            } catch (ApiException) {
                // expired access token: use the refresh cookie below
            }
        }
        $refresh = $r->cookie(Sessions::REFRESH_COOKIE);
        if ($sid === null && $refresh !== null) {
            $hash = hash('sha256', $refresh);
            $sid = (int) Database::value('SELECT id FROM auth_sessions WHERE token_hash = ? OR prev_token_hash = ?', [$hash, $hash]) ?: null;
        }
        if ($sid !== null) {
            Sessions::revoke($sid, 'logout');
        }
        return Sessions::clearCookies(Response::noContent(), $r);
    }

    /** GET /api/auth/sessions — the devices this account is signed in on. */
    public function sessions(Request $r): array
    {
        return ['sessions' => Sessions::listFor($r->userId(), (int) ($r->user['sid'] ?? 0))];
    }

    /** DELETE /api/auth/sessions/{id} — sign out one device. */
    public function revokeSession(Request $r): Response
    {
        $id = (int) $r->params['id'];
        $owner = Database::value('SELECT user_id FROM auth_sessions WHERE id = ? AND revoked_at IS NULL', [$id]);
        if ((int) $owner !== $r->userId()) {
            throw ApiException::notFound('No active session with that id.');
        }
        Sessions::revoke($id, 'signed_out_remotely');
        return Response::noContent();
    }

    /** DELETE /api/auth/sessions — sign out every OTHER device. */
    public function revokeOtherSessions(Request $r): array
    {
        $n = Database::update(
            'auth_sessions',
            ['revoked_at' => date('Y-m-d H:i:s'), 'revoke_reason' => 'signed_out_remotely'],
            'user_id = ? AND id <> ? AND revoked_at IS NULL',
            [$r->userId(), (int) ($r->user['sid'] ?? 0)]
        );
        return ['signed_out' => $n];
    }

    /** Starts a session: httpOnly cookies for the browser, and the token in the body for API clients. */
    private function session(int $userId, Request $r, int $status = 200): Response
    {
        $user = self::userById($userId);
        if ($user['role'] !== 'student') {
            Audit::record('auth.login', 'user', $user['id'], "{$user['role']} {$user['email']} signed in", null, null, $user['id'], $user['role']);
        }
        return Sessions::start($user, $r, $status);
    }

    public static function userById(int $id): ?array
    {
        $u = Database::one(
            'SELECT u.id, u.role, u.name, u.email, u.student_no, u.department, u.station_id, u.created_at,
                    s.name AS station_name, (u.google_sub IS NOT NULL) AS google_linked
               FROM users u LEFT JOIN stations s ON s.id = u.station_id
              WHERE u.id = ?',
            [$id]
        );
        if (!$u) {
            return null;
        }
        $u['id'] = (int) $u['id'];
        $u['station_id'] = $u['station_id'] !== null ? (int) $u['station_id'] : null;
        $u['google_linked'] = (bool) $u['google_linked'];
        return $u;
    }
}
