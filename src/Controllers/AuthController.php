<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;
use UniPrint\Core\Jwt;
use UniPrint\Core\Request;
use UniPrint\Core\Response;
use UniPrint\Core\Validator;
use UniPrint\Services\GoogleAuth;

/** /api/auth/* — register, login (all roles), Google sign-in, current user. */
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

        return Response::created($this->session($id));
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
        return Response::json($this->session((int) $user['id']));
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
        return Response::json($this->session($id));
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

    private function session(int $userId): array
    {
        $user = self::userById($userId);
        $token = Jwt::encode([
            'sub' => $user['id'],
            'role' => $user['role'],
            'name' => $user['name'],
            'station_id' => $user['station_id'],
        ]);
        return ['token' => $token, 'token_type' => 'Bearer', 'user' => $user];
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
